"""Labour Force Survey by immigrant status: Statistics Canada table 14-10-0471-01 ("Labour force characteristics of
immigrants, three-month moving average, unadjusted for seasonality"), monthly from 2006.

Only the series the site uses are fetched, through the Web Data Service (the full table has about 80,000 series):
Canada, every immigrant status, all countries of birth, both genders together, four age groups, and seven
characteristics. Values are thousands of people, or percent for the rates. Each value is the three-month moving
average ending in that month (for example "November 2026" = September to November 2026), not seasonally adjusted.

The table has no category for non-permanent residents. The site shows them as a derived remainder:
total population minus landed immigrants minus people born in Canada (see imm_pages.jobs_payload).

    run.py lfs      load or refresh (replaces every row; about 170 series x 250 months)
"""
import json
import time
import urllib.request

PRODUCT_ID = 14100471
TABLE = '14-10-0471-01'
TITLE = 'Labour force characteristics of immigrants, three-month moving average, unadjusted for seasonality'
URL = 'https://www150.statcan.gc.ca/t1/tbl1/en/tv.action?pid=1410047101'
WDS = 'https://www150.statcan.gc.ca/t1/wds/rest/'

STATUSES = ['Total population', 'Landed immigrants', 'Immigrants, landed 5 or less years earlier',
            'Immigrants, landed more than 5 to 10 years earlier', 'Immigrants, landed more than 10 years earlier',
            'Born in Canada']
CHARACTERISTICS = ['Population', 'Labour force', 'Employment', 'Unemployment', 'Employment rate', 'Unemployment rate',
                   'Participation rate']
AGES = ['15 years and over', '15 to 24 years', '25 to 54 years', '55 years and over']

SCHEMA = """
CREATE TABLE IF NOT EXISTS imm_lfs (
  ref_month       DATE         NOT NULL COMMENT 'last month of the three-month moving average',
  geo             VARCHAR(40)  NOT NULL,
  status          VARCHAR(80)  NOT NULL,
  characteristic  VARCHAR(40)  NOT NULL,
  age             VARCHAR(30)  NOT NULL,
  value           DECIMAL(12,1) NULL COMMENT 'thousands of people, or percent for rates',
  PRIMARY KEY (geo, status, characteristic, age, ref_month)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
"""


def _post(path: str, body, ua: str):
    req = urllib.request.Request(WDS + path, data=json.dumps(body).encode(),
                                 headers={'Content-Type': 'application/json', 'User-Agent': ua})
    with urllib.request.urlopen(req, timeout=120) as r:
        return json.load(r)


def fetch(ua: str) -> tuple[list[tuple], dict]:
    meta = _post('getCubeMetadata', [{'productId': PRODUCT_ID}], ua)[0]
    if meta.get('status') != 'SUCCESS':
        raise RuntimeError(f'14-10-0471 metadata: {meta}')
    o = meta['object']
    ids = {d['dimensionNameEn']: {m['memberNameEn']: m['memberId'] for m in d['member']} for d in o['dimension']}
    months = 12 * (int(o['cubeEndDate'][:4]) - 2006) + int(o['cubeEndDate'][5:7]) + 2
    want, label = [], {}
    for st in STATUSES:
        for ch in CHARACTERISTICS:
            for age in AGES:
                c = [ids['Geography']['Canada'], ids['Immigrant status'][st], ids['Country of birth']['Total - Country of birth'],
                     ids['Labour force characteristics'][ch], ids['Gender']['Total - Gender'], ids['Age group'][age],
                     ids['Statistics']['Estimate'], 0, 0, 0]
                coord = '.'.join(map(str, c))
                want.append({'productId': PRODUCT_ID, 'coordinate': coord, 'latestN': months})
                label[coord] = (st, ch, age)
    rows = []
    for i in range(0, len(want), 100):
        res = _post('getDataFromCubePidCoordAndLatestNPeriods', want[i:i + 100], ua)
        for r in res:
            if r.get('status') != 'SUCCESS':
                raise RuntimeError(f'14-10-0471 series failed: {r}')
            ob = r['object']
            # Answers are not in request order: match them by the coordinate they report.
            st, ch, age = label['.'.join(str(int(x)) for x in ob['coordinate'].split('.'))]
            for p in ob['vectorDataPoint']:
                rows.append((p['refPer'][:10], 'Canada', st, ch, age, p['value']))
        time.sleep(0.5)
    return rows, {'release': o.get('releaseTime'), 'end': o['cubeEndDate'], 'series': len(want)}


def load(conn, ua: str) -> dict:
    rows, info = fetch(ua)
    with conn.cursor() as cur:
        cur.execute("SHOW TABLES LIKE 'imm_lfs'")
        if not cur.fetchone():
            cur.execute(SCHEMA)        # needs CREATE; on the loader host the table is made by root (see schema)
        cur.execute("DELETE FROM imm_lfs WHERE geo = 'Canada'")
        for i in range(0, len(rows), 2000):
            cur.executemany('INSERT INTO imm_lfs (ref_month, geo, status, characteristic, age, value) VALUES (%s,%s,%s,%s,%s,%s)',
                            rows[i:i + 2000])
    conn.commit()
    info['rows'] = len(rows)
    return info
