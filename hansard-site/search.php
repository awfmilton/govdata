<?php
/**
 * GET /search.php — JSON search over the Hansard index, for govdata.ca's /hansard/ page and anyone else.
 *
 *   q        words, "exact phrase", prefix*, OR, -exclude
 *   lang     en | fr (default en)
 *   speaker  speaker id (openparliament politician id)
 *   party    party short name as stored for that language (see ?meta=1)
 *   bill     bill id, or <session>/<number> such as 45-1/C-5
 *   from,to  YYYY, YYYY-MM or YYYY-MM-DD
 *   kind     house | committee
 *   sort     relevance | newest | oldest
 *   page     1..50
 *
 *   ?meta=1                 parties, date range, statement count, build time
 *   ?speakers=<name part>   speaker lookup for the filter
 *
 * Free for personal use, always. No key and no account.
 */

declare(strict_types=1);
require __DIR__ . '/lib.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (preg_match('#^https://(www\.)?govdata\.ca$#', $origin)) {
    header("Access-Control-Allow-Origin: $origin");
    header('Vary: Origin');
} else {
    header('Access-Control-Allow-Origin: *');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    header('Access-Control-Allow-Methods: GET');
    header('Access-Control-Max-Age: 86400');
    http_response_code(204);
    exit;
}

$wait = hs_rate_limit();
if ($wait > 0) {
    http_response_code(429);
    header("Retry-After: $wait");
    echo json_encode(['error' => 'rate_limited', 'retry_after' => $wait]);
    exit;
}

$t0 = microtime(true);
try {
    $lang = hs_lang($_GET['lang'] ?? null);
    if (isset($_GET['meta'])) {
        $out = hs_meta($lang);
    } elseif (isset($_GET['speakers'])) {
        $q = trim((string) $_GET['speakers']);
        $out = ['speakers' => mb_strlen($q) >= 2 ? hs_speakers($lang, mb_substr($q, 0, 60)) : []];
    } else {
        $out = hs_search(hs_params($_GET));
        if (isset($out['error'])) {
            http_response_code(400);
        }
    }
    $out['ms'] = (int) round((microtime(true) - $t0) * 1000);
    header('Cache-Control: public, max-age=300');
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    error_log('hansard search: ' . $e->getMessage());
    http_response_code(503);
    header('Cache-Control: no-store');
    echo json_encode(['error' => 'unavailable', 'message' => 'Search is temporarily unavailable.']);
}
