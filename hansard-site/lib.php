<?php
/**
 * hansard.govdata.ca search library: shared by search.php (JSON, for govdata.ca) and index.php (the search page).
 *
 * Reads the SQLite FTS5 indexes built by database/hansard/build_site.py and uploaded to ~/hansard-deploy/index/:
 * hansard-<lang>-archive.sqlite (before the current Parliament) and hansard-<lang>-current.sqlite (rebuilt weekly).
 * Both are queried together (ATTACH) and the results merged. Nothing here ever touches the govdata database.
 *
 * Hansard text is free for personal use, always (owner rule).
 */

declare(strict_types=1);

const HS_LANGS    = ['en', 'fr'];
const HS_PER_PAGE = 20;
const HS_MAX_PAGE = 50;           // deeper than 1,000 results: refine the query
const HS_COUNT_CAP = 10000;       // counts above this are shown as "10,000+"
const HS_RATE_PER_MIN = 60;

function hs_index_dir(): string
{
    $env = getenv('HANSARD_INDEX_DIR');
    return $env ?: dirname(__DIR__) . '/hansard-deploy/index';
}

function hs_lang(?string $l): string
{
    return in_array($l, HS_LANGS, true) ? $l : 'en';
}

/** One read-only connection with the archive as main and the current Parliament attached as "cur". */
function hs_db(string $lang): SQLite3
{
    static $cache = [];
    if (isset($cache[$lang])) {
        return $cache[$lang];
    }
    $dir = hs_index_dir();
    $parts = [];
    foreach (['archive', 'current'] as $p) {
        $f = "$dir/hansard-$lang-$p.sqlite";
        if (is_file($f)) {
            $parts[$p] = $f;
        }
    }
    if (!$parts) {
        throw new RuntimeException('index unavailable');
    }
    $first = array_key_first($parts);
    $db = new SQLite3($parts[$first], SQLITE3_OPEN_READONLY);
    $db->busyTimeout(2000);
    $db->exec('PRAGMA query_only = 1');
    $db->exec('PRAGMA temp_store = MEMORY');
    $schemas = ['main'];
    if ($first === 'archive' && isset($parts['current'])) {
        $stmt = $db->prepare("ATTACH DATABASE :f AS cur");
        $stmt->bindValue(':f', 'file:' . $parts['current'] . '?mode=ro', SQLITE3_TEXT);
        // URI filenames need SQLITE_USE_URI; fall back to a plain path when it is not enabled.
        if (!@$stmt->execute()) {
            $stmt = $db->prepare("ATTACH DATABASE :f AS cur");
            $stmt->bindValue(':f', $parts['current'], SQLITE3_TEXT);
            $stmt->execute();
        }
        $schemas[] = 'cur';
    }
    $cache[$lang] = $db;
    $GLOBALS['hs_schemas'][$lang] = $schemas;
    return $db;
}

function hs_schemas(string $lang): array
{
    hs_db($lang);
    return $GLOBALS['hs_schemas'][$lang];
}

/**
 * Turn what a person types into a safe FTS5 query.
 * Supports: words (all must match), "exact phrases", prefix*, OR between terms, -excluded words.
 * Every term is quoted, so FTS5 operators and punctuation in the input cannot cause a syntax error.
 */
function hs_match(string $q): ?string
{
    $q = trim(preg_replace('/\s+/u', ' ', $q) ?? '');
    if ($q === '' || mb_strlen($q) > 300) {
        return null;
    }
    preg_match_all('/(-?)"([^"]*)"|(\S+)/u', $q, $m, PREG_SET_ORDER);
    $pos = [];
    $neg = [];
    $pendingOr = false;
    foreach ($m as $t) {
        if (isset($t[3]) && $t[3] !== '') {
            $w = $t[3];
            if ($w === 'OR' || $w === 'OU') {
                $pendingOr = (bool) $pos;
                continue;
            }
            $not = false;
            if ($w[0] === '-' && strlen($w) > 1) {
                $not = true;
                $w = substr($w, 1);
            }
            $prefix = substr($w, -1) === '*';
            $w = preg_replace('/[^\p{L}\p{N}\'’\-]+/u', ' ', rtrim($w, '*')) ?? '';
            $w = trim($w);
            if ($w === '') {
                continue;
            }
            $term = '"' . str_replace('"', '', $w) . '"' . ($prefix && mb_strlen($w) >= 2 ? '*' : '');
        } else {
            $not = $t[1] === '-';
            $w = trim(preg_replace('/[^\p{L}\p{N}\'’\- ]+/u', ' ', $t[2]) ?? '');
            if ($w === '') {
                continue;
            }
            $term = '"' . $w . '"';
        }
        if ($not) {
            $neg[] = $term;
        } elseif ($pendingOr && $pos) {
            $pos[count($pos) - 1] = '(' . $pos[count($pos) - 1] . ' OR ' . $term . ')';
            $pendingOr = false;
        } else {
            $pos[] = $term;
        }
    }
    if (!$pos) {
        return null;
    }
    $expr = implode(' AND ', $pos);
    foreach ($neg as $n) {
        $expr = "($expr) NOT $n";
    }
    return $expr;
}

/** Normalised, validated search parameters from a request array. */
function hs_params(array $in): array
{
    $date = static fn($v) => is_string($v) && preg_match('/^\d{4}(-\d{2}(-\d{2})?)?$/', $v) ? $v : null;
    $p = [
        'lang'    => hs_lang($in['lang'] ?? null),
        'q'       => is_string($in['q'] ?? null) ? trim($in['q']) : '',
        'speaker' => isset($in['speaker']) && ctype_digit((string) $in['speaker']) ? (int) $in['speaker'] : null,
        'party'   => is_string($in['party'] ?? null) && $in['party'] !== '' ? mb_substr($in['party'], 0, 60) : null,
        'bill'    => null,
        'from'    => $date($in['from'] ?? null),
        'to'      => $date($in['to'] ?? null),
        'kind'    => in_array($in['kind'] ?? null, ['house', 'committee'], true) ? $in['kind'] : null,
        'sort'    => in_array($in['sort'] ?? null, ['relevance', 'newest', 'oldest'], true) ? $in['sort'] : null,
        'page'    => max(1, min(HS_MAX_PAGE, (int) ($in['page'] ?? 1))),
    ];
    // bill: the openparliament bill id, or "<session>/<number>" such as 45-1/C-5
    $b = (string) ($in['bill'] ?? '');
    if (ctype_digit($b)) {
        $p['bill'] = (int) $b;
    } elseif (preg_match('#^(\d{2}-\d)/([CS]-\d{1,4}[A-Z]?)$#i', $b, $bm)) {
        $p['bill'] = [$bm[1], strtoupper($bm[2])];
    }
    if ($p['to'] && strlen($p['to']) < 10) {   // "2024" or "2024-03" as an upper bound covers the whole period
        $p['to'] .= strlen($p['to']) === 4 ? '-12-31' : '-31';
    }
    if ($p['from'] && strlen($p['from']) < 10) {
        $p['from'] .= strlen($p['from']) === 4 ? '-01-01' : '-01';
    }
    return $p;
}

/** Resolve "<session>/<number>" to bill ids in each schema. */
function hs_bill_ids(SQLite3 $db, array $schemas, $bill): array
{
    if (is_int($bill)) {
        return [$bill];
    }
    $ids = [];
    foreach ($schemas as $s) {
        $st = $db->prepare("SELECT id FROM $s.bill WHERE session = :s AND upper(number) = :n");
        $st->bindValue(':s', $bill[0]);
        $st->bindValue(':n', $bill[1]);
        $r = $st->execute();
        while ($row = $r->fetchArray(SQLITE3_NUM)) {
            $ids[] = (int) $row[0];
        }
    }
    return array_values(array_unique($ids)) ?: [-1];
}

/** Chronological key shared with build_site.py: rid = days since 1994-01-01 * 1,000,000 + order within the day. */
const HS_RID_DAY = 1000000;
const HS_RANK_CAP = 50000;        // rank by relevance only up to this many matches; beyond it, newest first

function hs_rid(string $date, bool $endOfDay): int
{
    $epoch = gmmktime(0, 0, 0, 1, 1, 1994);
    [$y, $m, $d] = array_map('intval', explode('-', $date));
    $days = intdiv(gmmktime(0, 0, 0, $m, $d, $y) - $epoch, 86400);
    return max(0, $days) * HS_RID_DAY + ($endOfDay ? HS_RID_DAY - 1 : 0);
}

/** Filter token in the fts 'tags' column; must match tag() in database/hansard/build_site.py. */
function hs_tag(string $prefix, $value): string
{
    return 'x' . $prefix . str_replace('_', '', preg_replace('/[^\p{L}\p{N}_]+/u', '', mb_strtolower((string) $value)) ?? '');
}

/** Prepare, bind and fetch every row. */
function hs_rows(SQLite3 $db, string $sql, array $bind = []): array
{
    $st = $db->prepare($sql);
    if (!$st) {
        throw new RuntimeException('prepare failed: ' . $db->lastErrorMsg());
    }
    foreach ($bind as $k => $v) {
        $st->bindValue($k, $v, is_int($v) ? SQLITE3_INTEGER : SQLITE3_TEXT);
    }
    $r = $st->execute();
    $out = [];
    while ($row = $r->fetchArray(SQLITE3_ASSOC)) {
        $out[] = $row;
    }
    return $out;
}

/**
 * Run a search. Returns ['total' => int, 'total_capped' => bool, 'results' => [...], 'sort' => string, ...].
 * With no text query but a speaker or bill, lists that speaker's (or bill's) statements, newest first.
 *
 * Cost model: the FTS index is read in rowid (= time) order and stops after one page; st (speaker, party, bill,
 * kind) is joined only when one of those filters is set; snippets and titles are fetched for the 20 rows shown.
 */
function hs_search(array $p): array
{
    $lang = $p['lang'];
    $db = hs_db($lang);
    $schemas = hs_schemas($lang);
    $match = $p['q'] !== '' ? hs_match($p['q']) : null;
    if ($p['q'] !== '' && $match === null) {
        return ['error' => 'query', 'message' => $lang === 'fr' ? 'Requête non valide.' : 'That search could not be read.'];
    }
    if ($match === null && !$p['speaker'] && !$p['bill']) {
        return ['error' => 'empty', 'message' => $lang === 'fr' ? 'Entrez un mot ou une expression.' : 'Enter a word or phrase.'];
    }
    $billIds = $p['bill'] !== null ? hs_bill_ids($db, $schemas, $p['bill']) : null;

    $key = $match ? 'fts.rowid' : 's.rid';
    $cond = [];
    $bind = [];
    $needSt = !$match;
    if ($match) {
        // Filters are tag tokens inside the same FTS query: one index intersection, no join over every match.
        $tags = [];
        if ($p['speaker']) {
            $tags[] = 'tags:"' . hs_tag('pol', $p['speaker']) . '"';
        }
        if ($p['party']) {
            $tags[] = 'tags:"' . hs_tag('party', $p['party']) . '"';
        }
        if ($billIds) {
            $tags[] = 'tags:(' . implode(' OR ', array_map(fn($b) => '"' . hs_tag('bill', (int) $b) . '"', $billIds)) . ')';
        }
        if ($p['kind']) {
            $tags[] = 'tags:"' . hs_tag('kind', $p['kind']) . '"';
        }
        $cond[] = 'fts MATCH :m';
        $bind[':m'] = 'body:(' . $match . ')' . ($tags ? ' AND ' . implode(' AND ', $tags) : '');
        $match = $bind[':m'];
    } else {
        if ($p['speaker']) {
            $cond[] = 's.pol = :pol';
            $bind[':pol'] = $p['speaker'];
        }
        if ($p['party']) {
            $cond[] = 's.party = :party';
            $bind[':party'] = $p['party'];
        }
        if ($billIds) {
            $cond[] = 's.bill IN (' . implode(',', array_map('intval', $billIds)) . ')';
        }
        if ($p['kind']) {
            $cond[] = 's.kind = :kind';
            $bind[':kind'] = $p['kind'];
        }
    }
    if ($p['from']) {
        $cond[] = "$key >= :lo";
        $bind[':lo'] = hs_rid($p['from'], false);
    }
    if ($p['to']) {
        $cond[] = "$key <= :hi";
        $bind[':hi'] = hs_rid($p['to'], true);
    }
    $from = static function (string $s) use ($match, $needSt): string {
        if (!$match) {
            return "$s.st AS s";
        }
        return "$s.fts AS fts" . ($needSt ? " JOIN $s.st AS s ON s.rid = fts.rowid" : '');
    };
    $where = 'WHERE ' . implode(' AND ', $cond);

    // Total, capped at HS_RANK_CAP + 1 per part (cheap: a rowid stream that stops at the cap).
    $total = 0;
    foreach ($schemas as $s) {
        $total += (int) hs_scalar($db, "SELECT count(*) FROM (SELECT 1 FROM {$from($s)} $where LIMIT " . (HS_RANK_CAP + 1) . ')', $bind);
    }
    $sort = $p['sort'] ?? ($match ? 'relevance' : 'newest');
    $sortNote = null;
    if ($sort === 'relevance' && (!$match || $total > HS_RANK_CAP)) {
        $sortNote = $match ? 'too_many_to_rank' : null;
        $sort = 'newest';
    }

    // One page: the top (offset + page) of each part, merged.
    $offset = ($p['page'] - 1) * HS_PER_PAGE;
    $k = $offset + HS_PER_PAGE;
    $cand = [];
    foreach ($schemas as $s) {
        $sql = $sort === 'relevance'
            ? "SELECT fts.rowid AS rid, bm25(fts, 1.0, 0.0) AS r FROM {$from($s)} $where ORDER BY r LIMIT $k"
            : "SELECT $key AS rid, 0 AS r FROM {$from($s)} $where ORDER BY $key " . ($sort === 'oldest' ? 'ASC' : 'DESC') . " LIMIT $k";
        foreach (hs_rows($db, $sql, $bind) as $row) {
            $cand[] = ['s' => $s, 'rid' => (int) $row['rid'], 'r' => (float) $row['r']];
        }
    }
    usort($cand, static function ($a, $b) use ($sort) {
        if ($sort === 'relevance') {
            return $a['r'] <=> $b['r'];
        }
        return $sort === 'oldest' ? $a['rid'] <=> $b['rid'] : $b['rid'] <=> $a['rid'];
    });
    $page = array_slice($cand, $offset, HS_PER_PAGE);

    // Details and snippets for the rows shown only.
    $out = [];
    foreach ($page as $c) {
        $s = $c['s'];
        $info = hs_rows($db, "SELECT s.id, s.date, s.pol, s.party, s.who, s.topic, s.kind, d.path, d.title
            FROM $s.st AS s JOIN $s.doc AS d ON d.id = s.doc WHERE s.rid = :rid", [':rid' => $c['rid']])[0] ?? null;
        if (!$info) {
            continue;
        }
        if ($match) {
            $snip = (string) hs_scalar($db, "SELECT snippet(fts, 0, '<mark>', '</mark>', '…', 28) FROM $s.fts AS fts
                WHERE fts MATCH :m AND fts.rowid = :rid", [':m' => $match, ':rid' => $c['rid']]);
        } else {
            $snip = (string) hs_scalar($db, "SELECT substr(body, 1, 220) FROM $s.fts WHERE rowid = :rid", [':rid' => $c['rid']]);
            if (mb_strlen($snip) >= 220) {
                $snip .= '…';
            }
        }
        $out[] = [
            'id'         => (int) $info['id'],
            'date'       => $info['date'],
            'kind'       => $info['kind'],
            'title'      => $info['title'],
            'topic'      => $info['topic'],
            'speaker'    => $info['who'],
            'speaker_id' => $info['pol'] !== null ? (int) $info['pol'] : null,
            'party'      => $info['party'],
            'url'        => hs_public_url() . "/$lang/{$info['path']}#s{$info['id']}",
            // snippet(): the text is escaped here and only the <mark> tags restored
            'snippet'    => hs_snippet_html($snip),
        ];
    }
    $capped = $total > HS_COUNT_CAP;
    return [
        'lang' => $lang, 'query' => $p['q'], 'sort' => $sort, 'sort_note' => $sortNote,
        'page' => $p['page'], 'per_page' => HS_PER_PAGE,
        'total' => min($total, HS_COUNT_CAP), 'total_capped' => $capped, 'results' => $out,
    ];
}

function hs_snippet_html(string $s): string
{
    $e = htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return str_replace(['&lt;mark&gt;', '&lt;/mark&gt;'], ['<mark>', '</mark>'], $e);
}

function hs_scalar(SQLite3 $db, string $sql, array $bind = [])
{
    $st = $db->prepare($sql);
    foreach ($bind as $k => $v) {
        $st->bindValue($k, $v);
    }
    $r = $st->execute()->fetchArray(SQLITE3_NUM);
    return $r ? $r[0] : null;
}

/** Speakers whose name contains $q (for the speaker filter), most statements first. */
function hs_speakers(string $lang, string $q, int $limit = 15): array
{
    $db = hs_db($lang);
    $parts = [];
    foreach (hs_schemas($lang) as $s) {
        $parts[] = "SELECT pol, name, slug, n FROM $s.speaker WHERE name LIKE :q ESCAPE '\\'";
    }
    $sql = 'SELECT pol, name, slug, sum(n) AS n FROM (' . implode(' UNION ALL ', $parts) . ')
            GROUP BY pol ORDER BY n DESC LIMIT ' . (int) $limit;
    $st = $db->prepare($sql);
    $st->bindValue(':q', '%' . addcslashes($q, '%_\\') . '%');
    $r = $st->execute();
    $out = [];
    while ($row = $r->fetchArray(SQLITE3_ASSOC)) {
        $out[] = ['id' => (int) $row['pol'], 'name' => $row['name'], 'slug' => $row['slug'], 'statements' => (int) $row['n']];
    }
    return $out;
}

function hs_speaker_name(string $lang, int $pol): ?string
{
    $db = hs_db($lang);
    foreach (array_reverse(hs_schemas($lang)) as $s) {
        $n = hs_scalar($db, "SELECT name FROM $s.speaker WHERE pol = :p", [':p' => $pol]);
        if ($n) {
            return $n;
        }
    }
    return null;
}

/** Index facts: parties for the filter, date range, statement count, when it was built. */
function hs_meta(string $lang): array
{
    $db = hs_db($lang);
    $schemas = hs_schemas($lang);
    $parties = [];
    $meta = ['statements' => 0, 'first_date' => null, 'last_date' => null, 'built' => null];
    foreach ($schemas as $s) {
        $r = $db->query("SELECT k, v FROM $s.meta");
        while ($row = $r->fetchArray(SQLITE3_ASSOC)) {
            if ($row['k'] === 'statements') {
                $meta['statements'] += (int) $row['v'];
            } elseif ($row['k'] === 'first_date') {
                $meta['first_date'] = min(array_filter([$meta['first_date'], $row['v']])) ?: $row['v'];
            } elseif ($row['k'] === 'last_date') {
                $meta['last_date'] = max($meta['last_date'] ?? '', $row['v']);
            } elseif ($row['k'] === 'built') {
                $meta['built'] = max($meta['built'] ?? '', $row['v']);
            } elseif ($row['k'] === 'parties') {
                foreach ((array) json_decode((string) $row['v'], true) as $pt => $n) {
                    $parties[$pt] = ($parties[$pt] ?? 0) + (int) $n;
                }
            }
        }
    }
    arsort($parties);
    $meta['parties'] = array_keys($parties);
    $meta['lang'] = $lang;
    return $meta;
}

function hs_public_url(): string
{
    return 'https://hansard.govdata.ca';
}

/**
 * Per-IP rate limit (HS_RATE_PER_MIN per minute), kept in a small SQLite file outside the web root.
 * Returns seconds to wait (0 when allowed). Fails open: a broken limiter must not take search down.
 */
function hs_rate_limit(): int
{
    try {
        $dir = dirname(__DIR__) . '/hansard-data';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $db = new SQLite3("$dir/ratelimit.sqlite");
        $db->busyTimeout(500);
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec('CREATE TABLE IF NOT EXISTS hits (ip TEXT NOT NULL, minute INTEGER NOT NULL, n INTEGER NOT NULL, PRIMARY KEY (ip, minute))');
        $ip = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|hansard');
        $minute = intdiv(time(), 60);
        $st = $db->prepare('INSERT INTO hits (ip, minute, n) VALUES (:ip, :m, 1) ON CONFLICT (ip, minute) DO UPDATE SET n = n + 1 RETURNING n');
        $st->bindValue(':ip', $ip);
        $st->bindValue(':m', $minute, SQLITE3_INTEGER);
        $row = $st->execute()->fetchArray(SQLITE3_NUM);
        if (random_int(1, 200) === 1) {
            $db->exec('DELETE FROM hits WHERE minute < ' . ($minute - 5));
        }
        return ($row && $row[0] > HS_RATE_PER_MIN) ? 60 - (time() % 60) : 0;
    } catch (Throwable $e) {
        return 0;
    }
}
