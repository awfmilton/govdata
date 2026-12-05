#!/usr/bin/env python3
"""Build the schema catalog that govdata.ca's AI and plain-English search use to write queries
(grantconts.ai_schema_catalog, key 'catalog').

The catalog describes every table and view the read-only site account (pt_read) can SELECT: name, kind, approximate
row count, a description, each column (name, type, key), the indexes, and, for short category columns, their
distinct values (codes such as province or party names: metadata that lets a query use the right spelling). It
holds no data rows. The AI is given only this catalog and the question; it never sees query results.

Run on govdata-serving as root (unix socket); weekly, after the Saturday loads:
    python3 database/ai/build_catalog.py
"""

import datetime as dt
import json
import re
import sys
import time

import pymysql

DB = 'grantconts'
ENUM_MAX_VALUES = 25          # a text column with at most this many distinct values is listed as a category
ENUM_MAX_ROWS = 1_700_000     # only scan tables up to this size for categories
ENUM_MAX_LEN = 48

# What each family of tables holds. Specific names first; prefixes after. Plain words: the model reads these.
DESCRIPTIONS = {
    'agreements': 'Federal grants and contributions agreements (Government of Canada proactive disclosure), one row per agreement version. Prefer master_table for questions about agreements.',
    'master_table': 'Federal grants and contributions, cleaned: one row per agreement or amendment (amendment_number NULL = the current version). Value in agreement_value (CAD), dates, fiscal_year like "2024-2025", recipient names and city/province, program, owner_org_en (department), federal riding.',
    'recipients': 'Recipients of federal grants and contributions (organisations and people), de-duplicated.',
    'programs': 'Federal grant and contribution programs.',
    'amendments': 'Amendments to grant and contribution agreements.',
    'corrections': 'Field-level corrections history for the grants data (old and new values). Large: filter by record id.',
    'locations': 'Recipient locations (city, province, postal code, riding) for grants.',
    'naics': 'NAICS industry codes and names.',
    'mps': 'Current members of Parliament: name, party, riding (district_name), contact details. mp_persons_id joins mp_persons.',
    'mp_persons': 'Every MP person known to govdata (current and past): names, op_politician_id (joins openparliament op_* tables and Hansard speakers), ourcommons_id.',
    'op_hansards_statement': 'Hansard: every statement in the House of Commons (1994 on) and committees (2006 on), English and French. Text is content_en / content_fr. DO NOT search the text with LIKE here (3.9 million rows, 13 GB): use the hansard action instead. Use this table only for counts by politician_id, document_id, bill_debated_id or time.',
    'op_hansards_document': 'Hansard sittings (document_type D = House of Commons debates) and committee meetings (E = committee evidence), with date and session.',
    'op_core_politician': 'openparliament politicians (MPs since 1994 and earlier): id = politician id used by Hansard and votes, name.',
    'op_core_electedmember': 'Terms served by each politician: riding, party, start and end dates.',
    'op_core_party': 'Political parties (names in English and French).',
    'op_core_riding': 'Federal ridings (electoral districts), historical.',
    'op_core_session': 'Parliamentary sessions: id like "45-1", start and end dates.',
    'op_bills_bill': 'Bills from openparliament (session_id like "45-1", number like "C-5"), titles, sponsor, status.',
    'parl_bills': 'House of Commons bills from LEGISinfo (35th Parliament on): parliament, session, number_code like "C-5", titles, status, sponsor, stage dates, royal assent.',
    'parl_divisions': 'Recorded votes (divisions) in the House of Commons, 38th Parliament (2004) on: date, subject, result, yeas, nays, bill_number, legisinfo_id.',
    'parl_division_votes': 'How each MP voted in each division (Yea, Nay, Paired), with caucus and constituency. Join parl_divisions on parliament, session, division_no. person_id is the House of Commons person id.',
    'parl_person_birth': 'Birthplaces of MPs and senators (Wikidata and Library of Parliament).',
    'parl_person_parlinfo': 'Library of Parliament (Parlinfo) biographical facts about parliamentarians.',
    'lob_communication_primary': 'Registry of Lobbyists (Commissioner of Lobbying): monthly communication reports. One row per communication: client organisation, lobbyist (registrant), comm_date, registration type.',
    'lob_communication_dpoh': 'The designated public office holders (MPs, ministers, officials) each lobbying communication was with: name, title, institution.',
    'lob_dpoh_mp_match': 'Lobbying communications matched to MPs (mp_person_id joins mp_persons): confidence high or medium are reliable matches; none = not an MP.',
    'lob_communication_subjectmatters': 'Subject-matter codes of each lobbying communication (lob_codes_subjectmattertypes has the names).',
    'lob_communication_subjectmatterdetails': 'Free-text details of what each lobbying communication was about (often names a bill, e.g. "Bill C-39").',
    'imm_fact': ('Immigration figures (IRCC, Statistics Canada): one row per value; population (permanent_residents, study_permits, '
                 'work_permits_tfwp/imp/hc, *_holders_dec31, immigrants, emigrants...), grain (month, quarter, year), ref_period (first '
                 'day of the period), country_basis, country_id (joins imm_country), value. NATIONAL TOTAL rows have province, cma, '
                 'census_division, census_subdiv, cat_main, cat_group, cat_component, occupation, gender and age_group all NULL; '
                 'rows with any of these set are BREAKDOWNS of those totals: never add breakdowns to totals. '
                 'Permanent residents by country of citizenship, per calendar year: 1980-2014 from source_key '
                 "'ircc_pr_citz_1980_2015' (grain year, YEAR(ref_period) < 2015); 2015 onward from source_key 'ircc_pr_citz' "
                 '(grain month: SUM the 12 months of the year, and only for complete years, i.e. years with 12 distinct months); '
                 "1964-1979 from source_key 'mp22_1966_1979' (grain year). There is no grain=year data for permanent residents after "
                 '2015. Categories (cat_main: Economic, Sponsored Family, Resettled Refugee & Protected Person in Canada, All Other '
                 'Immigration) are breakdown rows. Study and work permits: grain month from 2015 (sum months for a year); '
                 'year-end holders (*_holders_dec31): grain year from 2000. Asylum claimants: source_key \'ircc_asylum_pt_office\', '
                 "population 'asylum_claimants', grain month from January 2015, by province (where the claim was made) and "
                 "cat_main = type of office (Airport, Border = land port of entry, Inland, Other Offices); every row is a breakdown, "
                 'so SUM all rows for a national total; values rounded to 5, counts 1-4 suppressed (value NULL).'),
    'imm_lfs': ('Labour Force Survey (Statistics Canada table 14-10-0471-01), Canada, monthly from March 2006: employment, population, '
                'labour force, unemployment and rates by immigrant status and age group. Columns: ref_month (DATE, the last month of a '
                'three-month moving average, not seasonally adjusted), geo (always Canada), status (Total population, Landed immigrants, '
                'Immigrants landed 5 or less / more than 5 to 10 / more than 10 years earlier, Born in Canada), characteristic (Population, '
                'Labour force, Employment, Unemployment, Employment rate, Unemployment rate, Participation rate), age (15 years and over, '
                '15 to 24 years, 25 to 54 years, 55 years and over), value (thousands of people, or percent for the rate characteristics). '
                'For "employment rate of people born in Canada" use status = \'Born in Canada\', characteristic = \'Employment rate\', '
                'age = \'15 years and over\'. The table has no row for non-permanent residents: that group is the total minus landed '
                'immigrants minus people born in Canada.'),
    'imm_country_iso': 'Countries: name, ISO codes, slug used by govdata country pages.',
    'aid_sria': ('Global Affairs Canada Statistical Report on International Assistance: CAD by country (country_id) and fiscal '
                 'year (fy_start), fiscal years 2000-2016 ONLY. For later years use cty_oda (USD) or aid_hpds (CAD).'),
    'imm_asylum': ('The asylum system, from official web tables and files (one row per published value). source_key: '
                   "'ircc_rcmp' (series 'interceptions': people intercepted by the RCMP between ports of entry, grain month from "
                   "January 2017, dim = province or 'Total'; page = '2017'..'2025' for IRCC's archived yearly pages, 'current' for its "
                   "current page; use page 'current' where it has the month, else the yearly page); 'irb_volume' (grain month, "
                   'series rpd_intake, rpd_finalized, rpd_pending, rad_filed, rad_finalized, rad_pending: Immigration and Refugee Board '
                   "monthly volumes, from October 2024); 'irb_rad' (grain year from 2013, Refugee Appeal Division: series filed, "
                   'dismissed_*, allowed_*, finalized, pending; dim \'\' = national, else Eastern/Central/Western; note = partial '
                   "period); 'irb_ibc' (grain quarter from 2017, refugee claims by irregular border crossers: series intake, accepted, "
                   "rejected, abandoned, withdrawn_other, finalized, pending); 'cbsa_removals' (enforced removals: series by_region "
                   "or by_inadmissibility, dim = region or type, e.g. 'Non compliance (s. 41) – refugee claimants', 'Grand total'; "
                   "grain year from 2020, grain month for the current year); 'pa_transfers' (Public Accounts transfer payments of "
                   'IRCC for asylum claimants: series = payment description, e.g. Grant for the Interim Housing Assistance Program, '
                   "grain fiscal_year, ref_period = 1 April of the first year, value in dollars); 'infobase_spending' (actual "
                   "program spending in dollars by fiscal year: series 'IRCC: Asylum', 'IRB: Refugee Protection Decisions', 'IRB: "
                   "Refugee Appeal Decisions', 'CBSA: Removals', and programs to 2017-18). value NULL with suppressed = 1 is a small "
                   'count the publisher shows as --.'),
    'imm_asylum_revisions': 'Every value in imm_asylum that a publisher later changed: old and new value, and when the change was seen.',
    'irb_rpd_claims': 'Refugee protection claims at the Immigration and Refugee Board, by country of alleged persecution and year (2013 on): referred, accepted, rejected, abandoned, withdrawn, pending.',
    'cty_oda': ("Canada's official development assistance to each recipient country (OECD DAC2a), 1960-2024, USD millions "
                '(usd_millions). measure: 240 = gross ODA, 206 = net ODA disbursements, 201 = ODA grants, 216 = humanitarian aid, '
                '106 = imputed multilateral ODA. price_base: V = current USD, Q = constant USD of base_year. For "aid to a country in '
                'year Y" use measure 240 with price_base V. Join country_id to imm_country.'),
    'cty_dac1': 'OECD DAC1: Canada total aid (all recipients together) by year and flow type; check unit (USD, XDC = CAD).',
    'cty_report': 'Precomputed JSON payloads behind the govdata country pages. Prefer the underlying tables.',
    'aid_hpds': ('Global Affairs Canada historical project data: aid disbursements by project, recipient country, sector, '
                 'organisation and fiscal year (fy_start = first calendar year of the fiscal year), in CAD (amount_cad), fiscal years '
                 '2005-06 to 2024-25. For aid by country in USD over a longer period use cty_oda.'),
    'mp_hansard_report': 'Precomputed JSON payloads behind the MP pages (votes beside statements, lobbying). Prefer the underlying tables.',
    'ai_schema_catalog': 'This catalog. Not data.',
}
PREFIXES = [
    ('op_committees_', 'openparliament committees: committees, meetings (evidence_id = Hansard document), activities, reports.'),
    ('op_bills_', 'openparliament bills: bill texts, how members and parties voted (votequestion, membervote, partyvote).'),
    ('op_hansards_', 'openparliament Hansard metadata.'),
    ('op_elections_', 'Federal election candidacies and results (openparliament).'),
    ('op_core_', 'openparliament core tables: politicians, members, parties, ridings, sessions.'),
    ('op_', 'openparliament.ca data.'),
    ('imm_', 'Immigration to Canada (IRCC, Statistics Canada): permanent residents by country of citizenship or birth since 1964, study and work permits, year-end permit holders. imm_fact holds the figures (population, country, period, value).'),
    ('lob_reg_', 'Registry of Lobbyists registrations: who is registered to lobby, for which client, on which subjects, which institutions, government funding received.'),
    ('lob_codes_', 'Registry of Lobbyists code tables (subject matter names).'),
    ('lob_', 'Registry of Lobbyists data.'),
    ('hoc_', 'House of Commons proactive disclosure: members\' expenditures (salaries, travel, hospitality, contracts) by member and quarter.'),
    ('mp_', 'Members of Parliament (govdata registry).'),
    ('parl_', 'Parliament of Canada (House of Commons votes, LEGISinfo bills, Justice Laws).'),
    ('law_', 'Justice Laws: federal acts and their amendment history.'),
    ('cty_', 'Countries: aid and precomputed country data.'),
    ('aid_', 'Canadian international aid (Global Affairs Canada) in CAD.'),
    ('irb_', 'Immigration and Refugee Board.'),
    ('pcbfr_', 'Postal codes by federal riding (Statistics Canada PCFRF 2023).'),
    ('grants_', 'Federal grants and contributions, supporting tables.'),
    ('audit_', 'Data-quality audit logs. Rarely useful for questions.'),
    ('staging', 'Staging data for loads. Not for questions.'),
    ('view_', 'Convenience view.'),
]


def describe(name):
    if name in DESCRIPTIONS:
        return DESCRIPTIONS[name]
    for p, d in PREFIXES:
        if name.startswith(p):
            return d
    return ''


def main():
    t0 = time.time()
    db = pymysql.connect(unix_socket='/var/run/mysqld/mysqld.sock', user='root', database=DB, charset='utf8mb4')
    cur = db.cursor()
    cur.execute('SET SESSION sql_log_bin = 0')
    cur.execute('SET SESSION MAX_EXECUTION_TIME = 20000')
    cur.execute("SELECT table_name, table_type, table_rows FROM information_schema.tables WHERE table_schema = %s "
                "ORDER BY table_name", (DB,))
    tables = cur.fetchall()
    cur.execute("SELECT table_name, column_name, column_type, column_key, column_comment, data_type, character_maximum_length "
                "FROM information_schema.columns WHERE table_schema = %s ORDER BY table_name, ordinal_position", (DB,))
    cols = {}
    for t, c, ctype, key, comment, dtype, maxlen in cur.fetchall():
        cols.setdefault(t, []).append({'name': c, 'type': ctype, 'key': key or None, 'comment': comment or None,
                                       '_dtype': dtype, '_len': maxlen})
    cur.execute("SELECT table_name, index_name, GROUP_CONCAT(column_name ORDER BY seq_in_index) FROM information_schema.statistics "
                "WHERE table_schema = %s GROUP BY table_name, index_name", (DB,))
    idx = {}
    for t, i, c in cur.fetchall():
        idx.setdefault(t, []).append(c)
    out = []
    for name, ttype, rows in tables:
        if name == 'ai_schema_catalog':
            continue
        entry = {'name': name, 'kind': 'view' if ttype == 'VIEW' else 'table', 'rows': int(rows or 0),
                 'description': describe(name), 'indexes': idx.get(name, []), 'columns': []}
        for c in cols.get(name, []):
            col = {k: c[k] for k in ('name', 'type', 'key', 'comment') if c[k]}
            if (ttype != 'VIEW' and entry['rows'] <= ENUM_MAX_ROWS and c['_dtype'] in ('varchar', 'char', 'enum')
                    and (c['_len'] or 0) <= ENUM_MAX_LEN and not re.search(r'(name|nm|title|email|phone|fax|address|street|url|postal|city|id)$', c['name'], re.I)):
                try:
                    cur.execute(f'SELECT `{c["name"]}` FROM `{name}` WHERE `{c["name"]}` IS NOT NULL '
                                f'GROUP BY `{c["name"]}` LIMIT {ENUM_MAX_VALUES + 1}')
                    vals = [r[0] for r in cur.fetchall()]
                    if 0 < len(vals) <= ENUM_MAX_VALUES:
                        col['values'] = vals
                except pymysql.MySQLError:
                    pass
            entry['columns'].append(col)
        out.append(entry)
    payload = {'built': dt.datetime.now(dt.timezone.utc).isoformat(timespec='seconds'), 'database': DB,
               'tables': out}
    cur.execute('CREATE TABLE IF NOT EXISTS ai_schema_catalog (k VARCHAR(32) PRIMARY KEY, payload LONGTEXT NOT NULL, '
                'built_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')
    cur.execute('REPLACE INTO ai_schema_catalog (k, payload, built_at) VALUES (%s, %s, UTC_TIMESTAMP())',
                ('catalog', json.dumps(payload, ensure_ascii=False, separators=(',', ':'), default=str)))
    db.commit()
    n_cols = sum(len(t['columns']) for t in out)
    n_enum = sum(1 for t in out for c in t['columns'] if 'values' in c)
    print(f'catalog: {len(out)} tables, {n_cols} columns ({n_enum} with category values), '
          f'{len(json.dumps(payload)) / 1e3:.0f} KB, {time.time() - t0:.0f}s', flush=True)
    return 0


if __name__ == '__main__':
    sys.exit(main())
