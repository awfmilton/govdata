-- LMIA tables in grantconts (govdata-serving). Loaded by database/lmia (run.sh). Source: ESDC Positive and Negative
-- LMIA Employers Lists, open.canada.ca, Open Government Licence - Canada.

CREATE TABLE IF NOT EXISTS lmia_files (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  outcome       ENUM('positive','negative') NOT NULL,
  period        VARCHAR(10) NOT NULL COMMENT '2018Q4, or 2015 for annual files',
  year          SMALLINT UNSIGNED NOT NULL,
  quarter       TINYINT UNSIGNED NOT NULL COMMENT '0 = annual file (2014-2016)',
  resource_id   CHAR(36) NOT NULL,
  url           VARCHAR(400) NOT NULL,
  last_modified DATETIME NULL,
  sha256        CHAR(64) NOT NULL,
  title         VARCHAR(400) NULL,
  span_quarters TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1 = a quarter, 2 = 2017 H1 file, 4 = annual file',
  status        ENUM('loaded','duplicate') NOT NULL DEFAULT 'loaded' COMMENT 'duplicate = byte-identical to another period: rows not loaded',
  note          VARCHAR(400) NULL,
  rows_loaded   INT UNSIGNED NOT NULL DEFAULT 0,
  loaded_at     DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_resource (resource_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS lmia_rows (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  file_id            INT UNSIGNED NOT NULL,
  row_no             INT UNSIGNED NOT NULL COMMENT 'row number in the source file (1-based), for provenance',
  outcome            ENUM('positive','negative') NOT NULL,
  year               SMALLINT UNSIGNED NOT NULL,
  quarter            TINYINT UNSIGNED NOT NULL COMMENT '0 = annual file (2014-2016); 1 with span_quarters 2 = 2017 January-June',
  span_quarters      TINYINT UNSIGNED NOT NULL DEFAULT 1,
  province           CHAR(2) NOT NULL,
  stream             VARCHAR(40) NULL COMMENT 'High Wage, Low Wage, Global Talent, Primary Agriculture, Permanent Resident only... NULL before 2017',
  employer_raw       VARCHAR(400) NOT NULL,
  address_raw        VARCHAR(400) NULL,
  city               VARCHAR(120) NULL,
  postal_code        CHAR(6) NULL COMMENT 'no space, upper case, when the address has all 6 characters',
  fsa                CHAR(3) NULL COMMENT 'first 3 characters of the postal code, also when ESDC cut the code short',
  foreign_address    TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = the employer address is outside Canada (ESDC lists these under the last province heading)',
  noc_version        SMALLINT NULL COMMENT '2011 or 2021',
  noc_code           VARCHAR(5) NULL,
  noc_title          VARCHAR(300) NULL,
  incorporate_status VARCHAR(60) NULL COMMENT 'from 2024 files',
  lmias              INT UNSIGNED NULL COMMENT 'approved (or refused) LMIAs; NULL in files that do not give it',
  positions          INT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_source (file_id, row_no),
  KEY idx_period (year, quarter, outcome),
  KEY idx_postal (postal_code),
  KEY idx_noc (noc_version, noc_code),
  FULLTEXT KEY ft_employer (employer_raw)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS lmia_employers (
  employer_id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name_key           VARCHAR(300) NOT NULL COMMENT 'normalised legal name: lower case, no accents, punctuation or legal suffix',
  name_display       VARCHAR(300) NOT NULL COMMENT 'most common cleaned spelling',
  operating_names    VARCHAR(1000) NULL COMMENT 'names after o/a, dba or a bilingual slash, separated by " | "',
  is_numbered        TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'numbered company, e.g. 1234567 Ontario Inc.',
  person_name        TINYINT(1) NULL COMMENT '1 = the business name is a person''s name (sole proprietor): location shown by postal area only',
  provinces          VARCHAR(60) NOT NULL,
  first_period       VARCHAR(10) NOT NULL,
  last_period        VARCHAR(10) NOT NULL,
  approved_positions INT UNSIGNED NOT NULL DEFAULT 0,
  approved_lmias     INT UNSIGNED NULL,
  refused_positions  INT UNSIGNED NOT NULL DEFAULT 0,
  source_rows        INT UNSIGNED NOT NULL DEFAULT 0,
  updated_at         DATETIME NOT NULL,
  PRIMARY KEY (employer_id),
  UNIQUE KEY uq_key (name_key),
  KEY idx_positions (approved_positions),
  FULLTEXT KEY ft_names (name_display, operating_names)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS lmia_locations (
  employer_id        INT UNSIGNED NOT NULL,
  province           CHAR(2) NOT NULL,
  city               VARCHAR(120) NOT NULL DEFAULT '',
  postal_code        CHAR(6) NOT NULL DEFAULT '',
  approved_positions INT UNSIGNED NOT NULL DEFAULT 0,
  refused_positions  INT UNSIGNED NOT NULL DEFAULT 0,
  first_period       VARCHAR(10) NOT NULL,
  last_period        VARCHAR(10) NOT NULL,
  PRIMARY KEY (employer_id, province, city, postal_code),
  KEY idx_postal (postal_code),
  KEY idx_city (province, city)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- One row per postal code that appears in the LMIA lists. Built by database/lmia/geo (see README there):
-- coordinates and community from GeoNames postal codes (CC BY 4.0), riding from Statistics Canada's postal code to
-- 2023 federal riding file (pcbfr), or point-in-polygon on the 2023 boundaries when the code is not in it.
CREATE TABLE IF NOT EXISTS lmia_postal_geo (
  postal_code    CHAR(6) NOT NULL,
  province       CHAR(2) NOT NULL,
  lat            DECIMAL(8,5) NULL,
  lng            DECIMAL(8,5) NULL,
  place          VARCHAR(120) NULL COMMENT 'community name (GeoNames)',
  geo_precision  ENUM('postal','fsa','none') NOT NULL COMMENT 'postal = postal code point; fsa = centre of the first 3 characters only',
  riding_number  CHAR(5) NULL COMMENT '2023 representation order',
  riding_shares  VARCHAR(400) NULL COMMENT 'JSON [[riding, population weight]...] when the code spans ridings',
  riding_method  ENUM('pcbfr','point','') NOT NULL DEFAULT '',
  fsa_lat        DECIMAL(8,5) NULL COMMENT 'centre of the postal area (first 3 characters): used for sole proprietors',
  fsa_lng        DECIMAL(8,5) NULL,
  PRIMARY KEY (postal_code),
  KEY idx_riding (riding_number),
  KEY idx_place (province, place)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Postal areas (first 3 characters of a postal code): centre and main riding, from GeoNames postal code points and
-- the 2023 riding boundaries. Used when a row has only the first 3 characters (ESDC cut the code short) and to place
-- sole proprietors at their neighbourhood rather than their own postal code.
CREATE TABLE IF NOT EXISTS lmia_fsa_geo (
  fsa CHAR(3) NOT NULL, lat DECIMAL(8,5) NOT NULL, lng DECIMAL(8,5) NOT NULL, place VARCHAR(120) NULL,
  riding_number CHAR(5) NULL COMMENT 'riding holding most of the area''s postal code points (2023 order)',
  riding_share DECIMAL(4,3) NULL COMMENT 'share of the area''s postal code points in that riding',
  PRIMARY KEY (fsa), KEY idx_riding (riding_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ---------------------------------------------------------------------------------------------------------------
-- Public pages (run.py aggregate, after `employers`). Built from lmia_rows of files with status 'loaded' only.
-- Created by root (the loader user has no CREATE); then:
--   GRANT SELECT, INSERT, UPDATE, DELETE ON grantconts.lmia_ridings / lmia_agg_riding / lmia_agg_area / lmia_agg_noc /
--     lmia_employer_report / lmia_report TO lmia_load@localhost;

-- 2023 federal ridings with their 2021 census population (from the 2023 Representation Order; ridings_2023.csv).
CREATE TABLE IF NOT EXISTS lmia_ridings (
  fed_num         CHAR(5) NOT NULL,
  province        CHAR(2) NOT NULL,
  name_en         VARCHAR(200) NOT NULL,
  population_2021 INT UNSIGNED NOT NULL,
  slug            VARCHAR(100) NOT NULL,
  PRIMARY KEY (fed_num), KEY idx_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Riding x year x stream. year 0 = all years; stream 'all' = every stream. Employer counts are distinct employers.
-- Stream codes: hw high wage, lw low wage, ag primary agriculture, gt Global Talent, pr permanent residence only,
-- na not given (2014 to 2016 files), ot other.
CREATE TABLE IF NOT EXISTS lmia_agg_riding (
  fed_num            CHAR(5) NOT NULL,
  year               SMALLINT UNSIGNED NOT NULL,
  stream             VARCHAR(4) NOT NULL,
  approved_positions INT UNSIGNED NOT NULL,
  refused_positions  INT UNSIGNED NOT NULL,
  approved_employers INT UNSIGNED NOT NULL,
  refused_employers  INT UNSIGNED NOT NULL,
  approved_lmias     INT UNSIGNED NOT NULL COMMENT 'only files from 2017 on give LMIAs; 0 otherwise',
  PRIMARY KEY (fed_num, year, stream)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- area: CA (every row, including employers outside Canada, as in ESDC totals), a province code, or XX (outside Canada).
-- period: 2023Q4, 2017H1, a year (2015, 2023), or 'all' (year 0).
CREATE TABLE IF NOT EXISTS lmia_agg_area (
  area               CHAR(2) NOT NULL,
  period             VARCHAR(7) NOT NULL,
  year               SMALLINT UNSIGNED NOT NULL,
  stream             VARCHAR(4) NOT NULL,
  approved_positions INT UNSIGNED NOT NULL,
  refused_positions  INT UNSIGNED NOT NULL,
  approved_employers INT UNSIGNED NOT NULL,
  refused_employers  INT UNSIGNED NOT NULL,
  approved_lmias     INT UNSIGNED NOT NULL,
  PRIMARY KEY (area, period, stream)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Occupation x year (year 0 = all years). NOC 2011 codes (to 2022) and NOC 2021 codes (from 2023) are kept apart.
CREATE TABLE IF NOT EXISTS lmia_agg_noc (
  noc_version        SMALLINT NOT NULL,
  noc_code           VARCHAR(5) NOT NULL,
  noc_title          VARCHAR(300) NOT NULL DEFAULT '' COMMENT 'title in the most recent file',
  year               SMALLINT UNSIGNED NOT NULL,
  approved_positions INT UNSIGNED NOT NULL,
  refused_positions  INT UNSIGNED NOT NULL,
  approved_employers INT UNSIGNED NOT NULL,
  refused_employers  INT UNSIGNED NOT NULL,
  PRIMARY KEY (noc_version, noc_code, year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- One JSON payload per employer for /foreign-workers/employer/{id}-{slug}/ (see aggregate.py for the shape).
CREATE TABLE IF NOT EXISTS lmia_employer_report (
  employer_id        INT UNSIGNED NOT NULL,
  slug               VARCHAR(80) NOT NULL,
  name_display       VARCHAR(300) NOT NULL,
  is_person          TINYINT(1) NOT NULL DEFAULT 0,
  approved_positions INT UNSIGNED NOT NULL,
  refused_positions  INT UNSIGNED NOT NULL,
  first_year         SMALLINT UNSIGNED NULL,
  last_year          SMALLINT UNSIGNED NULL,
  payload            MEDIUMTEXT NOT NULL,
  built_at           DATETIME NOT NULL,
  PRIMARY KEY (employer_id), KEY idx_built (built_at), KEY idx_approved (approved_positions)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Page payloads: 'summary' (map page), 'ridings' (map shading by year and stream), 'riding:<fed_num>' (snapshots).
CREATE TABLE IF NOT EXISTS lmia_report (
  report_key VARCHAR(40) NOT NULL,
  payload    MEDIUMTEXT NOT NULL,
  built_at   DATETIME NOT NULL,
  PRIMARY KEY (report_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 'Also appears in' on employer pages (links.py): the same name in federal grants (master_table) or the Registry of
-- Lobbyists (lob_reg_registration_primary). match_type: exact (same name ignoring case and spacing) or normalised
-- (same after removing accents, punctuation and legal endings). Needs SELECT on master_table and
-- lob_reg_registration_primary for lmia_load.
CREATE TABLE IF NOT EXISTS lmia_employer_links (
  employer_id  INT UNSIGNED NOT NULL,
  source       ENUM('grants','lobbying') NOT NULL,
  match_type   ENUM('exact','normalised') NOT NULL,
  matched_name VARCHAR(300) NOT NULL COMMENT 'most common spelling on the other side',
  records      INT UNSIGNED NOT NULL COMMENT 'grant agreements, or distinct lobbying registrations',
  total_value  DECIMAL(16,2) NULL COMMENT 'grants: sum of agreement values as published (amendments included)',
  first_year   SMALLINT UNSIGNED NULL,
  last_year    SMALLINT UNSIGNED NULL,
  built_at     DATETIME NOT NULL,
  PRIMARY KEY (employer_id, source)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Map points for the employer tiles (aggregate.py): one row per employer and place, the same features as
-- out/tiles/employers.geojsonl. The web host exports them (wp govdata-lmia export-tiles) and builds its tiles.
-- props: the tile properties (e employer, n name, q p|f precision, a/r totals by year and stream, see lmia.js).
CREATE TABLE IF NOT EXISTS lmia_map_points (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  employer_id INT UNSIGNED NOT NULL,
  lng         DECIMAL(9,5) NOT NULL,
  lat         DECIMAL(8,5) NOT NULL,
  q           CHAR(1) NOT NULL COMMENT 'p = postal code point, f = centre of the postal area',
  props       TEXT NOT NULL,
  built_at    DATETIME NOT NULL,
  PRIMARY KEY (id), KEY idx_employer (employer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Employers found non-compliant (noncompliant.py): IRCC's public list, every row ever seen. Not open data: canada.ca
-- terms (non-commercial reproduction with the title, author and source URL), so the pages showing it stay free.
CREATE TABLE IF NOT EXISTS lmia_noncompliant (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  row_key         CHAR(40) NOT NULL COMMENT 'sha1 of legal name, operating name, address and decision date',
  operating_name  VARCHAR(400) NOT NULL,
  legal_name      VARCHAR(400) NOT NULL,
  address         VARCHAR(500) NOT NULL,
  city            VARCHAR(120) NOT NULL DEFAULT '',
  province        CHAR(2) NOT NULL DEFAULT '' COMMENT 'empty: outside Canada or not readable',
  reason_codes    VARCHAR(100) NOT NULL COMMENT 'numbers of the reasons on the IRCC page, comma-separated; * = before December 1, 2015',
  decision_date   DATE NULL COMMENT 'date of final decision; NULL when the published date is not a real date',
  decision_text   VARCHAR(20) NOT NULL DEFAULT '' COMMENT 'the date exactly as published (one row says 2/29/2019)',
  penalty         VARCHAR(300) NOT NULL COMMENT 'as published, e.g. "$20,000 and a 1-year ban"',
  penalty_amount  DECIMAL(12,2) NULL,
  ban_years       TINYINT UNSIGNED NULL COMMENT '99 = permanent',
  status          VARCHAR(200) NOT NULL COMMENT 'as published, e.g. "Ineligible - unpaid monetary penalty"',
  status_history  TEXT NULL COMMENT 'JSON [[date, old status, new status]...]',
  employer_id     INT UNSIGNED NULL,
  match_method    VARCHAR(60) NULL COMMENT 'e.g. exact legal name + city, normalised operating name + city (see noncompliant.py)',
  first_seen      DATETIME NOT NULL,
  last_seen       DATETIME NOT NULL,
  removed_at      DATETIME NULL COMMENT 'first fetch that no longer had the row',
  PRIMARY KEY (id), UNIQUE KEY uq_row (row_key), KEY idx_employer (employer_id), KEY idx_date (decision_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS lmia_noncompliant_reasons (
  code      VARCHAR(4) NOT NULL,
  reason    VARCHAR(2000) NOT NULL COMMENT 'as IRCC states it',
  provision VARCHAR(300) NOT NULL DEFAULT '' COMMENT 'Immigration and Refugee Protection Regulations',
  seen_at   DATETIME NOT NULL,
  PRIMARY KEY (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Names as ESDC lists them (registry.py): one row per employer and distinct listed name, split into its legal and
-- operating parts as written ("X o/a Y"), with the cleaned key of each part.
CREATE TABLE IF NOT EXISTS lmia_names (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  employer_id    INT UNSIGNED NOT NULL,
  listed_name    VARCHAR(300) NOT NULL COMMENT 'the name as ESDC wrote it (junk characters and capitals cleaned)',
  legal_part     VARCHAR(300) NOT NULL,
  operating_part VARCHAR(300) NOT NULL DEFAULT '',
  legal_key      VARCHAR(300) NOT NULL,
  operating_key  VARCHAR(300) NOT NULL DEFAULT '',
  source_rows    INT UNSIGNED NOT NULL,
  provinces      VARCHAR(60) NOT NULL,
  first_year     SMALLINT UNSIGNED NOT NULL,
  last_year      SMALLINT UNSIGNED NOT NULL,
  PRIMARY KEY (id), KEY idx_employer (employer_id), KEY idx_legal (legal_key(100)), KEY idx_op (operating_key(100))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Open registry records with the same cleaned name as a listed name (registry.py). Never matched for sole
-- proprietors. Several records can share a name: the pages list them all and never pick one.
CREATE TABLE IF NOT EXISTS lmia_registry (
  name_key        VARCHAR(300) NOT NULL,
  source          ENUM('corpcan','orgbook') NOT NULL COMMENT 'Corporations Canada (OGL - Canada), OrgBook BC (OGL - British Columbia)',
  record_id       VARCHAR(40) NOT NULL COMMENT 'corporation number, or OrgBook registration id',
  name            VARCHAR(300) NOT NULL,
  status          VARCHAR(60) NOT NULL DEFAULT '',
  status_detail   VARCHAR(120) NOT NULL DEFAULT '',
  registered_date DATE NULL COMMENT 'corpcan: anniversary date (incorporation or amalgamation); orgbook: registration date',
  office_city     VARCHAR(120) NOT NULL DEFAULT '',
  office_province VARCHAR(10) NOT NULL DEFAULT '' COMMENT 'corpcan: registered office; orgbook: home jurisdiction',
  office_postal   VARCHAR(10) NOT NULL DEFAULT '',
  business_number VARCHAR(9) NOT NULL DEFAULT '',
  entity_type     VARCHAR(120) NOT NULL DEFAULT '' COMMENT 'corpcan: governing act; orgbook: entity type code (BC, SP, GP, ...)',
  match_type      ENUM('exact','normalised') NOT NULL,
  url             VARCHAR(300) NOT NULL,
  fetched_at      DATETIME NOT NULL,
  PRIMARY KEY (source, record_id, name_key(150)), KEY idx_key (name_key(100))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS lmia_registry_lookups (
  name_key     VARCHAR(300) NOT NULL,
  source       VARCHAR(10) NOT NULL,
  looked_up_at DATETIME NOT NULL,
  hits         INT UNSIGNED NOT NULL,
  PRIMARY KEY (name_key(150), source)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
