<?php
/**
 * The search page: /en/ and /fr/ (rewritten here by .htaccess). Rendered on the server, so it works without
 * JavaScript; results link to the static transcript pages (#s<id> anchors).
 */

declare(strict_types=1);
require __DIR__ . '/lib.php';

$p = hs_params($_GET);
$lang = $p['lang'];
$fr = $lang === 'fr';
$other = $fr ? 'en' : 'fr';
$e = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$L = $fr ? [
    'title' => 'Chercher dans le hansard', 'free' => 'Le hansard sur govdata.ca est <strong>toujours gratuit</strong>, quel que soit le forfait, et jamais derrière un mur payant. Aucun compte ni abonnement n\'est nécessaire, et cela ne changera pas. Le hansard provient de la <a href="https://www.noscommunes.ca/fr/avis-importants">Chambre des communes</a>, dont les conditions n\'autorisent que l\'usage non commercial.',
    'intro' => 'Débats de la Chambre des communes et témoignages en comité, de 1994 à aujourd\'hui.',
    'q' => 'Mots ou « expression exacte »', 'go' => 'Chercher', 'speaker' => 'Intervenant', 'party' => 'Parti', 'any' => 'Tous',
    'from' => 'Du', 'to' => 'Au', 'kind' => 'Source', 'house' => 'Chambre', 'committee' => 'Comités',
    'sort' => 'Tri', 'relevance' => 'Pertinence', 'newest' => 'Plus récents', 'oldest' => 'Plus anciens',
    'results' => 'résultats', 'none' => 'Aucun résultat.', 'more' => 'Plus de 10 000 résultats : affichés du plus récent au plus ancien. Précisez la recherche pour un tri par pertinence.',
    'prev' => '← Précédents', 'next' => 'Suivants →', 'tips' => 'Astuces : « expression exacte », immigra* pour les mots qui commencent ainsi, OU entre deux mots, -mot pour l\'exclure.',
    'other' => 'English', 'by' => 'Interventions de', 'clear' => 'retirer', 'down' => 'La recherche est momentanément indisponible.',
    'source' => 'Source : Chambre des communes du Canada (noscommunes.ca), par openparliament.ca. Reproduit à des fins non commerciales, avec mention de la source. govdata.ca est un produit de tbay.tk LLC, établie à Helena, au Montana.',
] : [
    'title' => 'Search Hansard', 'free' => 'Hansard on govdata.ca is <strong>always free</strong>, on every plan, and never behind a paywall. No account or subscription is needed, and that will not change. Hansard comes from the <a href="https://www.ourcommons.ca/en/important-notices">House of Commons</a>, whose terms allow non-commercial use only.',
    'intro' => 'House of Commons debates and committee evidence, 1994 to today.',
    'q' => 'Words or "exact phrase"', 'go' => 'Search', 'speaker' => 'Speaker', 'party' => 'Party', 'any' => 'Any',
    'from' => 'From', 'to' => 'To', 'kind' => 'Source', 'house' => 'House', 'committee' => 'Committees',
    'sort' => 'Sort', 'relevance' => 'Relevance', 'newest' => 'Newest', 'oldest' => 'Oldest',
    'results' => 'results', 'none' => 'No results.', 'more' => 'More than 10,000 results, shown newest first. Narrow the search to sort by relevance.',
    'prev' => '← Previous', 'next' => 'Next →', 'tips' => 'Tips: "exact phrase", immigra* for words starting that way, OR between two words, -word to leave it out.',
    'other' => 'Français', 'by' => 'Statements by', 'clear' => 'clear', 'down' => 'Search is temporarily unavailable.',
    'source' => 'Source: House of Commons of Canada (ourcommons.ca), via openparliament.ca. Reproduced for non-commercial use with attribution. govdata.ca is a product made by tbay.tk LLC, based in Helena, Montana.',
];

$res = null;
$meta = null;
$down = false;
try {
    $meta = hs_meta($lang);
    if ($p['q'] !== '' || $p['speaker'] || $p['bill']) {
        $res = hs_search($p);
    }
} catch (Throwable $ex) {
    error_log('hansard page: ' . $ex->getMessage());
    $down = true;
}
$speakerName = ($p['speaker'] && !$down) ? hs_speaker_name($lang, $p['speaker']) : null;

$qs = static function (array $over) use ($p): string {
    $keep = ['q' => $p['q'], 'speaker' => $p['speaker'], 'party' => $p['party'], 'from' => $_GET['from'] ?? null,
             'to' => $_GET['to'] ?? null, 'kind' => $p['kind'], 'sort' => $p['sort'], 'bill' => $_GET['bill'] ?? null];
    return '?' . http_build_query(array_filter(array_merge($keep, $over), fn($v) => $v !== null && $v !== ''));
};

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: public, max-age=300');
?><!doctype html>
<html lang="<?= $lang ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $e(($p['q'] !== '' ? $p['q'] . ' · ' : '') . $L['title']) ?> · govdata.ca</title>
<link rel="alternate" hreflang="<?= $other ?>" href="/<?= $other ?>/<?= $e($qs([])) ?>">
<meta property="og:type" content="website"><meta property="og:site_name" content="govdata.ca"><meta property="og:title" content="<?= $e($L['title']) ?> · govdata.ca"><meta property="og:image" content="https://www.govdata.ca/wp-content/themes/govdata/publictech-terminal/assets/img/share-default.png"><meta name="twitter:card" content="summary_large_image"><meta name="twitter:image" content="https://www.govdata.ca/wp-content/themes/govdata/publictech-terminal/assets/img/share-default.png">
<link rel="stylesheet" href="/hansard-share.css?v=2"><script defer src="/hansard-share.js?v=2"></script>
<?php if ($res) : ?><meta name="robots" content="noindex,follow"><?php endif; ?>
<style>
:root{--bg:#fff;--fg:#1b1f24;--mut:#5b6470;--line:#e3e6ea;--acc:#0b5cad;--note:#eef6ee;--noteb:#9cc79c;--mark:#fff1a8;--field:#fff}
@media (prefers-color-scheme:dark){:root{--bg:#111418;--fg:#e6e9ed;--mut:#9aa4af;--line:#2a3038;--acc:#6aa9ec;--note:#16261a;--noteb:#36603e;--mark:#5a4b00;--field:#1a1f25}}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--fg);font:17px/1.55 system-ui,-apple-system,"Segoe UI",sans-serif}
.w{max-width:46rem;margin:0 auto;padding:0 16px 4rem}a{color:var(--acc)}
.free{background:var(--note);border-bottom:1px solid var(--noteb);padding:.6rem 16px;font-size:.95rem;text-align:center}
nav{display:flex;gap:1rem;padding:.8rem 0;border-bottom:1px solid var(--line);font-size:.95rem}nav .sp{flex:1}
h1{font-size:1.6rem;margin:1.2rem 0 .2rem}.mut{color:var(--mut)}
form{margin:1rem 0 1.5rem}.row{display:flex;gap:.5rem;flex-wrap:wrap;margin-top:.5rem}
input,select,button{font:inherit;color:var(--fg);background:var(--field);border:1px solid var(--line);border-radius:6px;padding:.45rem .6rem;min-width:0}
input[type=search]{flex:1 1 16rem}button{background:var(--acc);color:#fff;border-color:var(--acc);cursor:pointer}
label{font-size:.85rem;color:var(--mut);display:flex;flex-direction:column;gap:.15rem;flex:1 1 9rem}
.chip{display:inline-block;background:var(--note);border:1px solid var(--noteb);border-radius:99px;padding:.1rem .7rem;font-size:.9rem;margin:.3rem 0}
.r{padding:1rem 0;border-top:1px solid var(--line)}.r h2{font-size:1rem;margin:0}.r .m{color:var(--mut);font-size:.88rem}
.r p{margin:.35rem 0 0}mark{background:var(--mark);color:inherit;padding:0 .1em;border-radius:2px}
.pg{display:flex;justify-content:space-between;margin-top:1.5rem}footer{margin-top:3rem;color:var(--mut);font-size:.85rem;border-top:1px solid var(--line);padding-top:1rem}
</style></head><body>
<div class="free" role="note"><?= $L['free'] ?></div>
<div class="w">
<nav><a href="https://www.govdata.ca/">govdata.ca</a><span class="sp"></span><a href="/<?= $other ?>/<?= $e($qs([])) ?>" hreflang="<?= $other ?>" lang="<?= $other ?>"><?= $L['other'] ?></a></nav>
<h1><?= $L['title'] ?></h1>
<p class="mut"><?= $L['intro'] ?><?php if ($meta) : ?> <?= number_format($meta['statements'], 0, '', $fr ? ' ' : ',') ?> <?= $fr ? 'interventions' : 'statements' ?>, <?= $e($meta['first_date']) ?> → <?= $e($meta['last_date']) ?>.<?php endif; ?></p>
<?php if ($down) : ?><p><strong><?= $L['down'] ?></strong></p><?php endif; ?>
<form method="get" action="/<?= $lang ?>/" role="search">
  <div class="row"><input type="search" name="q" value="<?= $e($p['q']) ?>" placeholder="<?= $e($L['q']) ?>" aria-label="<?= $e($L['q']) ?>" autofocus><button type="submit"><?= $L['go'] ?></button></div>
  <?php if ($p['speaker']) : ?><input type="hidden" name="speaker" value="<?= (int) $p['speaker'] ?>"><?php endif; ?>
  <?php if (!empty($_GET['bill'])) : ?><input type="hidden" name="bill" value="<?= $e($_GET['bill']) ?>"><?php endif; ?>
  <div class="row">
    <label><?= $L['party'] ?><select name="party"><option value=""><?= $L['any'] ?></option>
      <?php foreach (($meta['parties'] ?? []) as $pt) : ?><option<?= $pt === $p['party'] ? ' selected' : '' ?>><?= $e($pt) ?></option><?php endforeach; ?>
    </select></label>
    <label><?= $L['from'] ?><input type="date" name="from" value="<?= $e($p['from']) ?>" min="1994-01-01"></label>
    <label><?= $L['to'] ?><input type="date" name="to" value="<?= $e($p['to']) ?>" min="1994-01-01"></label>
    <label><?= $L['kind'] ?><select name="kind"><option value=""><?= $L['any'] ?></option>
      <option value="house"<?= $p['kind'] === 'house' ? ' selected' : '' ?>><?= $L['house'] ?></option>
      <option value="committee"<?= $p['kind'] === 'committee' ? ' selected' : '' ?>><?= $L['committee'] ?></option></select></label>
    <label><?= $L['sort'] ?><select name="sort"><option value=""><?= $L['relevance'] ?></option>
      <option value="newest"<?= $p['sort'] === 'newest' ? ' selected' : '' ?>><?= $L['newest'] ?></option>
      <option value="oldest"<?= $p['sort'] === 'oldest' ? ' selected' : '' ?>><?= $L['oldest'] ?></option></select></label>
  </div>
  <p class="mut" style="font-size:.85rem"><?= $e($L['tips']) ?></p>
</form>
<?php if ($speakerName) : ?><p><span class="chip"><?= $L['by'] ?> <?= $e($speakerName) ?> · <a href="<?= $e($qs(['speaker' => null, 'page' => null])) ?>"><?= $L['clear'] ?></a></span></p><?php endif; ?>
<?php if ($res && isset($res['error'])) : ?>
  <p><?= $e($res['message']) ?></p>
<?php elseif ($res) : ?>
  <p class="mut"><?= number_format($res['total'], 0, '', $fr ? ' ' : ',') ?><?= $res['total_capped'] ? '+' : '' ?> <?= $L['results'] ?></p>
  <?php if ($res['sort_note']) : ?><p class="mut"><?= $L['more'] ?></p><?php endif; ?>
  <?php if (!$res['results']) : ?><p><?= $L['none'] ?></p><?php endif; ?>
  <?php foreach ($res['results'] as $r) : ?>
    <div class="r">
      <h2><a href="<?= $e(preg_replace('#^https://hansard\.govdata\.ca#', '', $r['url'])) ?>"><?= $e($r['speaker'] ?: ($r['topic'] ?: $r['title'])) ?></a></h2>
      <div class="m"><?= $e($r['date']) ?> · <?= $e($r['title']) ?><?= $r['party'] ? ' · ' . $e($r['party']) : '' ?><?= $r['topic'] ? ' · ' . $e($r['topic']) : '' ?></div>
      <p><?= $r['snippet'] ?></p>
    </div>
  <?php endforeach; ?>
  <div class="pg">
    <span><?php if ($p['page'] > 1) : ?><a href="<?= $e($qs(['page' => $p['page'] - 1])) ?>"><?= $L['prev'] ?></a><?php endif; ?></span>
    <span><?php if ($p['page'] * HS_PER_PAGE < $res['total'] && $p['page'] < HS_MAX_PAGE) : ?><a href="<?= $e($qs(['page' => $p['page'] + 1])) ?>"><?= $L['next'] ?></a><?php endif; ?></span>
  </div>
<?php endif; ?>
<footer><?= $e($L['source']) ?></footer>
</div></body></html>
