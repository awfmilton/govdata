"""Runtime configuration from the environment (/etc/govdata-lmia/env on govdata-serving)."""
import os
from dataclasses import dataclass
from pathlib import Path

DATASETS = {
    'positive': '90fed587-1364-4f33-a9ee-208181dc0b97',
    'negative': 'f82f66f2-a22b-4511-bccf-e1d74db39ae5',
}
STATS_DATASET = 'e8745429-21e7-4a73-b3f5-90a779b78d1e'


@dataclass(frozen=True)
class Config:
    db_user: str
    db_pass: str
    db_name: str
    db_socket: str
    raw_dir: Path
    out_dir: Path
    user_agent: str


def load_config() -> Config:
    missing = [k for k in ('LMIA_DB_USER', 'LMIA_DB_PASS') if not os.environ.get(k)]
    if missing:
        raise SystemExit(f"missing environment: {', '.join(missing)} (see /etc/govdata-lmia/env)")
    return Config(
        db_user=os.environ['LMIA_DB_USER'],
        db_pass=os.environ['LMIA_DB_PASS'],
        db_name=os.environ.get('LMIA_DB_NAME', 'grantconts'),
        db_socket=os.environ.get('LMIA_DB_SOCKET', '/var/run/mysqld/mysqld.sock'),
        raw_dir=Path(os.environ.get('LMIA_RAW_DIR', '/var/lib/govdata-lmia/raw')),
        out_dir=Path(os.environ.get('LMIA_OUT_DIR', '/var/lib/govdata-lmia/out')),
        user_agent=os.environ.get('LMIA_USER_AGENT', 'govdata.ca-lmia-loader/1.0 (+https://www.govdata.ca)'),
    )
