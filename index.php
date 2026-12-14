<?php
/**
 * Storage label printer
 * Pulls totes from the "Storage Inventory" Notion database and lays them out
 * as 5" x 3" labels, 4 per landscape letter sheet, for 3x5 clear sleeves.
 *
 * Setup: put NOTION_TOKEN (and optionally NOTION_DATABASE_ID) in .env next to this file.
 * Put Maren's graphic next to this file as graphic.png (or .jpg / .svg).
 * Run: `herd link storage-labels` in this folder, or `php -S localhost:8080`.
 */

// ---------- config ----------
$env = [];
if (is_file(__DIR__ . '/.env')) {
    foreach (file(__DIR__ . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (str_starts_with(trim($line), '#') || !str_contains($line, '=')) continue;
        [$k, $v] = explode('=', $line, 2);
        $env[trim($k)] = trim(trim($v), "\"'");
    }
}
$TOKEN       = $env['NOTION_TOKEN'] ?? getenv('NOTION_TOKEN') ?: '';
$DATABASE_ID = $env['NOTION_DATABASE_ID'] ?? getenv('NOTION_DATABASE_ID') ?: '3a129ac6-1684-8079-9893-cb490c9c455c';

// Which Notion properties feed which part of the label (first one that has a value wins).
$NUMBER_PROP  = 'ID';                      // big number, top right (Notion unique ID)
$NUMBER_PAD   = 3;                         // zero-pad to this many digits (7 -> "007")
// Short title under the header: the database's title column, unless it's still
// just a number, in which case these properties are tried instead.
$TITLE_PROPS  = ['Description'];
// Contents come from the page body (bulleted list etc.). If the body is empty,
// these properties are used instead, split on commas.
$CONTENTS_FALLBACK_PROPS = [];

// ---------- Notion ----------
function notion(string $method, string $path, string $token, ?array $body = null): array {
    $ch = curl_init('https://api.notion.com/v1/' . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $token,
            'Notion-Version: 2022-06-28',
            'Content-Type: application/json',
        ],
        CURLOPT_TIMEOUT => 30,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $res  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $json = json_decode((string) $res, true) ?: [];
    if ($code >= 400) throw new RuntimeException('Notion ' . $code . ': ' . ($json['message'] ?? $res));
    return $json;
}

function plain(array $rich): string {
    return trim(implode('', array_map(fn($r) => $r['plain_text'] ?? '', $rich)));
}

function propText(array $props, string $name): string {
    $p = $props[$name] ?? null;
    if (!$p) return '';
    return match ($p['type']) {
        'title', 'rich_text' => plain($p[$p['type']]),
        'select'             => $p['select']['name'] ?? '',
        'formula'            => (string) ($p['formula'][$p['formula']['type']] ?? ''),
        'unique_id'          => (string) ($p['unique_id']['number'] ?? ''),
        'number'             => (string) ($p['number'] ?? ''),
        default              => '',
    };
}

function firstProp(array $props, array $names): string {
    foreach ($names as $n) if (($v = propText($props, $n)) !== '') return $v;
    return '';
}

function blockLines(array $res): array {
    $lines = [];
    foreach ($res['results'] ?? [] as $b) {
        $t = $b['type'];
        if (!isset($b[$t]['rich_text'])) continue;
        $text = plain($b[$t]['rich_text']);
        if ($text !== '') $lines[] = $text;
    }
    return $lines;
}

// Fetch the body of several pages at once (3 at a time, Notion's rate limit).
function pagesLines(array $pageIds, string $token): array {
    $out = [];
    foreach (array_chunk($pageIds, 3) as $chunk) {
        $mh = curl_multi_init();
        $handles = [];
        foreach ($chunk as $id) {
            $ch = curl_init('https://api.notion.com/v1/blocks/' . $id . '/children?page_size=100');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token, 'Notion-Version: 2022-06-28'],
                CURLOPT_TIMEOUT        => 30,
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$id] = $ch;
        }
        do { curl_multi_exec($mh, $running); curl_multi_select($mh); } while ($running);
        foreach ($handles as $id => $ch) {
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $res  = json_decode((string) curl_multi_getcontent($ch), true) ?: [];
            curl_multi_remove_handle($mh, $ch);
            if ($code >= 400) throw new RuntimeException('Notion ' . $code . ': ' . ($res['message'] ?? 'error'));
            $lines = blockLines($res);
            // Rare: more than 100 blocks on one page.
            $cursor = !empty($res['has_more']) ? $res['next_cursor'] : null;
            while ($cursor) {
                $more   = notion('GET', 'blocks/' . $id . '/children?page_size=100&start_cursor=' . urlencode($cursor), $token);
                $lines  = array_merge($lines, blockLines($more));
                $cursor = $more['has_more'] ? $more['next_cursor'] : null;
            }
            $out[$id] = $lines;
        }
        curl_multi_close($mh);
    }
    return $out;
}

function titleColumn(array $props): string {
    foreach ($props as $p) if ($p['type'] === 'title') return plain($p['title']);
    return '';
}

// $cache maps page id => previous tote. A page's body is only re-fetched when
// its last_edited_time changed, so a refresh is usually a single API call.
function loadTotes(string $token, string $dbId, string $numberProp, int $pad, array $titleProps, array $fallbackProps, array $cache = [], ?string $savedAt = null): array {
    $pages  = [];
    $cursor = null;
    do {
        $body = ['page_size' => 100, 'sorts' => [['timestamp' => 'created_time', 'direction' => 'ascending']]];
        if ($cursor) $body['start_cursor'] = $cursor;
        $res = notion('POST', 'databases/' . $dbId . '/query', $token, $body);
        array_push($pages, ...$res['results']);
        $cursor = $res['has_more'] ? $res['next_cursor'] : null;
    } while ($cursor);

    $stale = [];
    foreach ($pages as $page) {
        $old = $cache[$page['id']] ?? null;
        // Notion's edit times are rounded to the minute, so anything edited close
        // to the last save is re-fetched to be safe.
        $recent = $savedAt && strtotime($page['last_edited_time']) >= strtotime($savedAt) - 120;
        if (!$old || $recent || ($old['edited'] ?? '') !== $page['last_edited_time']) $stale[] = $page['id'];
    }
    $fresh = pagesLines($stale, $token);

    $totes = [];
    foreach ($pages as $page) {
        $props    = $page['properties'];
        $contents = $fresh[$page['id']] ?? $cache[$page['id']]['contents'] ?? [];
            if (!$contents && $fallbackProps) {
                $contents = array_values(array_filter(array_map('trim', explode(',', firstProp($props, $fallbackProps)))));
            }
            $title = titleColumn($props);
            if ($title === '' || ctype_digit($title)) $title = firstProp($props, $titleProps);
            $totes[] = [
                'id'       => $page['id'],
                'number'   => str_pad(propText($props, $numberProp), $pad, '0', STR_PAD_LEFT),
                'title'    => $title,
                'contents' => $contents,
                'url'      => 'https://www.notion.so/' . str_replace('-', '', $page['id']),
                'edited'   => $page['last_edited_time'],
            ];
    }
    usort($totes, fn($a, $b) => strnatcmp($a['number'], $b['number']));
    return $totes;
}

// The page shows the last saved copy (cache.json) instantly, then asks
// ?data=1 for fresh data from Notion in the background.
// CACHE_DIR lets a container keep the cache on a mounted volume.
$CACHE_FILE = rtrim(getenv('CACHE_DIR') ?: __DIR__, '/') . '/cache.json';
$demo   = $TOKEN === '';
$cached = is_file($CACHE_FILE) ? (json_decode(file_get_contents($CACHE_FILE), true) ?: []) : [];

if (isset($_GET['data'])) {
    header('Content-Type: application/json');
    try {
        if ($demo) {
            $totes = json_decode(file_get_contents(__DIR__ . '/sample.json'), true);
        } else {
            $byId  = array_column($cached['totes'] ?? [], null, 'id');
            $totes = loadTotes($TOKEN, $DATABASE_ID, $NUMBER_PROP, $NUMBER_PAD, $TITLE_PROPS, $CONTENTS_FALLBACK_PROPS, $byId, $cached['saved'] ?? null);
            file_put_contents($CACHE_FILE, json_encode(['saved' => date('c'), 'totes' => $totes], JSON_UNESCAPED_UNICODE));
        }
        echo json_encode(['totes' => $totes], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $ex) {
        http_response_code(502);
        echo json_encode(['error' => $ex->getMessage()]);
    }
    exit;
}

$totes = $demo ? [] : ($cached['totes'] ?? []);

$graphic = null;
foreach (['graphic.png', 'graphic.jpg', 'graphic.jpeg', 'graphic.svg', 'graphic.webp'] as $g) {
    if (is_file(__DIR__ . '/' . $g)) { $graphic = $g . '?v=' . filemtime(__DIR__ . '/' . $g); break; }
}

$e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Storage labels</title>
<link rel="icon" href="favicon.ico?v=<?= @filemtime(__DIR__ . '/favicon.ico') ?>" sizes="16x16 32x32 48x48">
<style>
  :root {
    --label-w: 5in;
    --label-h: 3in;
    --pad: 0.18in;
    --ink: #1d1d1f;
  }
  @page { size: letter landscape; margin: 0; }
  * { box-sizing: border-box; }
  body { margin: 0; font-family: -apple-system, "Helvetica Neue", Arial, sans-serif; color: var(--ink); background: #e9e9ec; }

  /* ---- screen controls ---- */
  .controls { max-width: 11in; margin: 24px auto; background: #fff; border-radius: 12px; padding: 18px 22px; box-shadow: 0 1px 3px rgba(0,0,0,.1); }
  .controls h1 { margin: 0 0 4px; font-size: 20px; }
  .controls p { margin: 4px 0 12px; color: #555; font-size: 14px; }
  .bar { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; margin-bottom: 12px; }
  button { font: inherit; font-size: 14px; padding: 8px 14px; border-radius: 8px; border: 1px solid #ccc; background: #fff; cursor: pointer; }
  button.primary { background: #1d1d1f; color: #fff; border-color: #1d1d1f; }
  .search { font: inherit; font-size: 15px; padding: 8px 12px; border: 1px solid #ccc; border-radius: 8px; width: 100%; margin-bottom: 10px; }
  .picks { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 6px 16px; font-size: 14px; max-height: 190px; overflow-y: auto; padding: 2px; }
  .picks .empty { color: #777; }
  #status { color: #777; font-size: 13px; margin-left: auto; }
  .picks label { display: flex; gap: 8px; align-items: baseline; cursor: pointer; }
  .picks .n { font-weight: 700; min-width: 2.2em; }
  .note { font-size: 13px; padding: 8px 12px; border-radius: 8px; margin-bottom: 12px; }
  .note.warn { background: #fff4d6; }
  .note.err { background: #ffe0e0; }

  /* ---- sheets ---- */
  .sheet {
    width: 11in; height: 8.5in; margin: 0 auto 24px; background: #fff;
    display: grid; grid-template-columns: repeat(2, var(--label-w)); grid-template-rows: repeat(2, var(--label-h));
    align-content: center; justify-content: center; position: relative;
    box-shadow: 0 1px 4px rgba(0,0,0,.15);
  }
  .label {
    width: var(--label-w); height: var(--label-h); padding: var(--pad);
    outline: 0.5pt dashed #9a9a9a; outline-offset: -0.25pt;
    display: flex; flex-direction: column; overflow: hidden;
  }
  .label.blank { outline-color: #e2e2e2; }
  .head { display: flex; align-items: center; gap: 0.12in; height: 1in; flex: none; }
  .graphic { height: 100%; max-width: 1.5in; flex: none; display: flex; align-items: center; }
  .graphic img { max-height: 100%; max-width: 100%; object-fit: contain; }
  .graphic.placeholder { width: 1.6in; border: 1pt dashed #ccc; border-radius: 6px; color: #aaa; font-size: 9pt; align-items: center; justify-content: center; }
  .num { flex: 1; text-align: center; white-space: nowrap; font-size: 80pt; font-weight: 800; line-height: 0.82; letter-spacing: -0.03em; font-variant-numeric: tabular-nums; }
  .title { font-size: 18pt; font-weight: 700; line-height: 1.15; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; margin: 0.08in 0 0.05in; border-bottom: 1pt solid var(--ink); padding-bottom: 0.04in; }
    .contents { flex: 1; min-height: 0; overflow: hidden; }
  .qr { flex: none; width: 1in; height: 1in; margin-right: -0.06in; }
  .qr svg { width: 100%; height: 100%; display: block; shape-rendering: crispEdges; }
  .contents ul { margin: 0; padding: 0 0 0 1.1em; font-size: 10pt; line-height: 1.25; column-gap: 0.25in; }
  .contents li { break-inside: avoid; }
  .contents li.more { list-style: none; font-style: italic; color: #555; }

  @media print {
    body { background: #fff; }
    .controls { display: none; }
    .sheet { margin: 0; box-shadow: none; break-after: page; }
    .sheet:last-child { break-after: auto; }
  }
</style>
</head>
<body>
<div class="controls">
  <h1>Storage labels</h1>
  <p>Search, tick the totes to print, then Print. Type numbers or ranges like <code>12, 15-18</code> to jump straight to them. Use <b>landscape</b>, <b>Letter</b>, scale <b>100%</b> (not "fit to page"), and turn headers/footers off. Cut on the dashed lines.</p>
  <?php if ($demo): ?><div class="note warn">Demo data: add your Notion token to <code>.env</code> to load the live database.</div><?php endif; ?>
  <div class="note err" id="error" hidden></div>
  <div class="bar">
    <button class="primary" onclick="window.print()">Print</button>
    <button onclick="selectShown()">Select shown</button>
    <button onclick="clearSelection()">Clear selection</button>
    <span id="count" style="color:#555;font-size:14px"></span>
    <span id="status"></span>
  </div>
  <input class="search" id="search" type="search" placeholder="Search totes, contents, or numbers like 12, 15-18" autocomplete="off" autofocus>
  <div class="picks" id="picks"></div>
</div>

<div id="sheets"></div>

<template id="label-tpl">
  <div class="label">
    <div class="head">
      <?php if ($graphic): ?>
        <div class="graphic"><img src="<?= $e($graphic) ?>" alt=""></div>
      <?php else: ?>
        <div class="graphic placeholder">graphic.png</div>
      <?php endif; ?>
      <div class="num"></div>
      <div class="qr"></div>
    </div>
    <div class="title"></div>
    <div class="contents"><ul></ul></div>
  </div>
</template>

<script src="qrcode.js"></script>
<script>
let TOTES = <?= json_encode($totes, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
const PER_SHEET = 4;
const selected = new Set();   // page ids, kept in the order they were ticked
const searchBox = document.getElementById('search');

// "12, 15-18" -> Set of numbers; null when the query isn't a number list.
function parseNumbers(q) {
  if (!/^[\d\s,\-]+$/.test(q) || !/\d/.test(q)) return null;
  const nums = new Set();
  for (const part of q.split(',')) {
    const m = part.trim().match(/^(\d+)(?:\s*-\s*(\d+))?$/);
    if (!m) continue;
    const a = +m[1], b = m[2] ? +m[2] : a;
    for (let n = Math.min(a, b); n <= Math.max(a, b) && nums.size < 1000; n++) nums.add(n);
  }
  return nums;
}

function shown() {
  const q = searchBox.value.trim().toLowerCase();
  if (!q) return TOTES;
  const nums = parseNumbers(q);
  if (nums) return TOTES.filter(t => nums.has(+t.number));
  const words = q.split(/\s+/);
  return TOTES.filter(t => {
    const hay = (t.number + ' ' + t.title + ' ' + t.contents.join(' ')).toLowerCase();
    return words.every(w => hay.includes(w));
  });
}

function renderPicks() {
  const list = shown();
  const host = document.getElementById('picks');
  host.innerHTML = '';
  if (!list.length) host.innerHTML = '<span class="empty">No totes match.</span>';
  for (const t of list) {
    const label = document.createElement('label');
    const box = document.createElement('input');
    box.type = 'checkbox';
    box.checked = selected.has(t.id);
    box.onchange = () => { box.checked ? selected.add(t.id) : selected.delete(t.id); render(); };
    const n = document.createElement('span'); n.className = 'n'; n.textContent = t.number;
    const title = document.createElement('span'); title.textContent = t.title;
    label.append(box, n, title);
    host.appendChild(label);
  }
}

function selectShown() { shown().forEach(t => selected.add(t.id)); renderPicks(); render(); }
function clearSelection() { selected.clear(); renderPicks(); render(); }
searchBox.addEventListener('input', renderPicks);
searchBox.addEventListener('keydown', e => { if (e.key === 'Enter') selectShown(); });

function fit(label) {
  // Start the contents list large and shrink until it fits. Below 12pt,
  // try two columns before going smaller. Nothing goes under 7pt.
  const box = label.querySelector('.contents'), ul = box.querySelector('ul');
  const fits = () => ul.scrollHeight <= box.clientHeight + 1 && ul.scrollWidth <= box.clientWidth + 1;
  for (let size = 16; size >= 8; size -= 0.5) {
    ul.style.fontSize = size + 'pt';
    for (let cols = 1; cols <= (size <= 12 ? 2 : 1); cols++) {
      ul.style.columnCount = cols;
      if (fits()) return;
    }
  }
  // Still too long: drop items from the end and say how many are left out.
  ul.style.fontSize = '8pt';
  ul.style.columnCount = 2;
  const items = [...ul.children];
  const more = document.createElement('li');
  more.className = 'more';
  ul.appendChild(more);
  let hidden = 0;
  while (!fits() && hidden < items.length) {
    items[items.length - 1 - hidden].remove();
    hidden++;
    more.textContent = '+' + hidden + ' more (scan QR)';
  }
}

function render() {
  const byId = new Map(TOTES.map(t => [t.id, t]));
  const picked = [...selected].map(id => byId.get(id)).filter(Boolean)
    .sort((a, b) => a.number.localeCompare(b.number, undefined, { numeric: true }));
  document.getElementById('count').textContent =
    picked.length + ' label' + (picked.length === 1 ? '' : 's') + ', ' +
    Math.ceil(picked.length / PER_SHEET) + ' sheet' + (Math.ceil(picked.length / PER_SHEET) === 1 ? '' : 's');
  const host = document.getElementById('sheets');
  host.innerHTML = '';
  const tpl = document.getElementById('label-tpl');
  for (let s = 0; s < picked.length; s += PER_SHEET) {
    const sheet = document.createElement('div');
    sheet.className = 'sheet';
    for (let k = 0; k < PER_SHEET; k++) {
      const t = picked[s + k];
      const node = tpl.content.firstElementChild.cloneNode(true);
      if (!t) { node.className = 'label blank'; node.innerHTML = ''; sheet.appendChild(node); continue; }
      node.querySelector('.num').textContent = t.number;
      node.querySelector('.title').textContent = t.title;
      const ul = node.querySelector('ul');
      t.contents.forEach(line => { const li = document.createElement('li'); li.textContent = line; ul.appendChild(li); });
      if (t.url) {
        const qr = qrcode(0, 'L');
        qr.addData(t.url);
        qr.make();
        node.querySelector('.qr').innerHTML = qr.createSvgTag({ cellSize: 4, margin: 8, scalable: true });
      }
      sheet.appendChild(node);
    }
    host.appendChild(sheet);
  }
  host.querySelectorAll('.label:not(.blank)').forEach(fit);
}

function setStatus(text) { document.getElementById('status').textContent = text; }

async function refresh() {
  setStatus(TOTES.length ? 'Checking Notion for changes…' : 'Loading from Notion…');
  try {
    const res = await fetch('?data=1', { cache: 'no-store' });
    const data = await res.json();
    if (data.error) throw new Error(data.error);
    TOTES = data.totes;
    const ids = new Set(TOTES.map(t => t.id));
    [...selected].forEach(id => ids.has(id) || selected.delete(id));
    document.getElementById('error').hidden = true;
    setStatus('Up to date with Notion');
    renderPicks();
    render();
  } catch (err) {
    const box = document.getElementById('error');
    box.textContent = "Couldn't reach Notion" + (TOTES.length ? ', showing the last saved copy' : '') + ': ' + err.message;
    box.hidden = false;
    setStatus('');
  }
}

renderPicks();
render();
window.addEventListener('load', () => document.querySelectorAll('.label:not(.blank)').forEach(fit));
refresh();
</script>
</body>
</html>
