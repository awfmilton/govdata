"""List and download ESDC LMIA files from the open.canada.ca CKAN API. A file is downloaded only when it is new or
its last_modified changed."""
import hashlib
import json
import urllib.request
from pathlib import Path

from .config import DATASETS, Config


def _get(url: str, cfg: Config, timeout=120) -> bytes:
    req = urllib.request.Request(url, headers={'User-Agent': cfg.user_agent})
    with urllib.request.urlopen(req, timeout=timeout) as r:
        return r.read()


def resources(cfg: Config) -> list[dict]:
    """English employer-list files for both outcomes."""
    out = []
    for outcome, pkg in DATASETS.items():
        d = json.loads(_get(f'https://open.canada.ca/data/api/action/package_show?id={pkg}', cfg))['result']
        for r in d['resources']:
            if 'en' not in (r.get('language') or []):
                continue
            if (r.get('format') or '').upper() not in ('CSV', 'XLSX', 'XLS'):
                continue
            out.append({'outcome': outcome, 'id': r['id'], 'name': r.get('name') or '', 'url': r['url'],
                        'last_modified': (r.get('last_modified') or r.get('metadata_modified') or '')[:19]})
    return out


def download(res: dict, cfg: Config) -> tuple[Path, str]:
    cfg.raw_dir.mkdir(parents=True, exist_ok=True)
    name = res['url'].rsplit('/', 1)[-1] or (res['id'] + '.bin')
    path = cfg.raw_dir / f"{res['outcome']}-{res['id'][:8]}-{name}"
    data = _get(res['url'], cfg, timeout=300)
    tmp = path.with_suffix(path.suffix + '.tmp')
    tmp.write_bytes(data)
    tmp.replace(path)
    return path, hashlib.sha256(data).hexdigest()
