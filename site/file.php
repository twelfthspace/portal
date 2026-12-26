<?php
/* Photos and chat files, only for people allowed to see them. */
declare(strict_types=1);
require __DIR__ . '/private/lib.php';
require __DIR__ . '/private/rules.php';
headers_out();
$b = $_GET['b'] ?? ''; $p = $_GET['p'] ?? '';
if (!me() || !is_string($b) || !is_string($p) || !isset(TYPES[$b]) || !file_may($b, $p, 'read')) { http_response_code(403); exit; }
$f = row('SELECT * FROM files WHERE bucket = ? AND path = ?', [$b, $p]);
$at = $f ? data_dir() . '/files/' . $f['disk'] : '';
if (!$f || !is_file($at)) { http_response_code(404); exit; }
$name = is_string($_GET['download'] ?? null) ? mb_substr(preg_replace('/[\x00-\x1f\/\\\\]/u', '', $_GET['download']) ?? '', 0, 200) : null;
$show = preg_match('#^(image|audio|video)/#', $f['type']) || $f['type'] === 'application/pdf';
header('Content-Type: ' . $f['type'] . ($f['type'] === 'text/plain' || $f['type'] === 'text/csv' ? '; charset=utf-8' : ''));
header('Content-Disposition: ' . ($name !== null || !$show ? 'attachment' : 'inline') . "; filename*=UTF-8''" . rawurlencode($name ?: basename($p)));
header('Cache-Control: private, max-age=3600');
if ($f['type'] !== 'application/pdf') header("Content-Security-Policy: default-src 'none'; sandbox");
$size = filesize($at); $from = 0; $to = $size - 1;
header('Accept-Ranges: bytes');
/* Phones play sound and video in pieces. */
if (preg_match('/^bytes=(\d*)-(\d*)$/', $_SERVER['HTTP_RANGE'] ?? '', $r) && ($r[1] !== '' || $r[2] !== '')) {
  if ($r[1] === '') $from = max(0, $size - (int)$r[2]); else { $from = (int)$r[1]; if ($r[2] !== '') $to = min($to, (int)$r[2]); }
  if ($from > $to) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
  http_response_code(206); header("Content-Range: bytes $from-$to/$size");
}
header('Content-Length: ' . ($to - $from + 1));
if ($_SERVER['REQUEST_METHOD'] === 'HEAD') exit;
while (ob_get_level()) ob_end_clean();
$h = fopen($at, 'rb'); fseek($h, $from);
for ($left = $to - $from + 1; $left > 0 && !feof($h) && !connection_aborted(); $left -= strlen($x)) { $x = fread($h, min(262144, $left)); if ($x === false || $x === '') break; echo $x; flush(); }
