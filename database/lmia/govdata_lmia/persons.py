"""Sole-proprietor flag (lmia_employers.person_name) for employers that have not been checked yet (NULL).

  rules    run.py persons            NULL -> 0 when the name cannot be a person's name: numbered companies,
                                     institutions (university, school, church, association, municipality...),
                                     one-word names. A legal ending (Inc., Ltd., S.E.N.C.) does not rule a name out:
                                     "Jacques Lauzon et Fils S.E.N.C." is still named after a person, as in the
                                     first full check (December 2026). The rest stay NULL and are written to
                                     out_dir/person/person-in.jsonl ({"id", "name"}) for the name check.
  apply    run.py persons --apply F  F is the name check's answer (JSONL {"id", "person"}): sets 1 or 0. Ids that
                                     are not NULL any more, or not in the input, are ignored.

The name check is Gemini on the web host (`wp govdata-gemini batch`, where the API key lives), with
database/lmia/person/prompt.txt and schema.json; tiles/relay.sh carries the files. Gemini sees only employer names as
ESDC publishes them (lmia_employers.name_display), never any other query result. Until an employer is checked it stays
NULL, and the pages treat NULL like a sole proprietor: postal area only, no search-engine indexing, no name matching.
"""
import json
import re
from pathlib import Path

from .employers import clean_display, split_operating

INSTITUTION = re.compile(r"\b(universit[eéy]|college|coll[eè]ge|school|[ée]cole|church|[ée]glise|association|society|soci[ée]t[ée]|"
                         r"foundation|fondation|hospital|h[oô]pital|government|gouvernement|ministry|minist[eè]re|city of|ville de|"
                         r"municipalit[yé]|county|township|band|first nation|council|conseil|cooperative|coop[ée]rative|co-op|"
                         r"institute|institut|authority|board|commission|league|ligue)\b", re.I)
def rule(name: str, numbered: bool) -> int | None:
    """0 when the name cannot be one person's own name; None when only the name check can tell."""
    if numbered:
        return 0
    legal, _ = split_operating(clean_display(name))
    if INSTITUTION.search(legal):
        return 0
    words = [w for w in re.split(r'\s+', legal.strip()) if re.search(r'[A-Za-zÀ-ÿ]', w)]
    if len(words) < 2:
        return 0
    return None


def rules(con, out_dir: Path) -> dict:
    cur = con.cursor()
    cur.execute('SELECT employer_id, name_display, is_numbered FROM lmia_employers WHERE person_name IS NULL')
    rows = cur.fetchall()
    zero, ask = [], []
    for eid, name, numbered in rows:
        (zero if rule(name, bool(numbered)) == 0 else ask).append((eid, name))
    for i in range(0, len(zero), 2000):
        chunk = [z[0] for z in zero[i:i + 2000]]
        cur.execute(f"UPDATE lmia_employers SET person_name = 0 WHERE person_name IS NULL AND employer_id IN ({','.join(['%s'] * len(chunk))})", chunk)
    con.commit()
    d = Path(out_dir) / 'person'
    d.mkdir(parents=True, exist_ok=True)
    tmp = d / 'person-in.jsonl.tmp'
    with open(tmp, 'w', encoding='utf-8') as f:
        for eid, name in ask:
            f.write(json.dumps({'id': str(eid), 'name': name}, ensure_ascii=False) + '\n')
    tmp.replace(d / 'person-in.jsonl')
    return {'unchecked': len(rows), 'set_0_by_rule': len(zero), 'for_name_check': len(ask)}


def apply(con, path: str) -> dict:
    ask = set()
    p_in = Path(path).with_name('person-in.jsonl')
    if p_in.exists():
        ask = {json.loads(l)['id'] for l in p_in.read_text(encoding='utf-8').splitlines() if l.strip()}
    yes, no = [], []
    for line in Path(path).read_text(encoding='utf-8').splitlines():
        if not line.strip():
            continue
        r = json.loads(line)
        if ask and str(r.get('id')) not in ask:
            continue
        if isinstance(r.get('person'), bool) and str(r.get('id', '')).isdigit():
            (yes if r['person'] else no).append(int(r['id']))
    cur = con.cursor()
    n = 0
    for val, ids in ((1, yes), (0, no)):
        for i in range(0, len(ids), 2000):
            chunk = ids[i:i + 2000]
            cur.execute(f"UPDATE lmia_employers SET person_name = %s WHERE person_name IS NULL AND employer_id IN ({','.join(['%s'] * len(chunk))})", [val] + chunk)
            n += cur.rowcount
    con.commit()
    return {'person': len(yes), 'not_person': len(no), 'updated': n}
