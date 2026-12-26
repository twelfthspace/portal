<?php
/* Serves index.html, with cloud.js in place of the Supabase library. */
declare(strict_types=1);
require __DIR__ . '/private/lib.php';
headers_out();
header('Content-Type: text/html; charset=utf-8');
header("Content-Security-Policy: default-src 'none'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src 'self' data: blob:; media-src 'self' blob:; connect-src 'self' https://open.er-api.com; manifest-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
$page = file_get_contents(__DIR__ . '/index.html');
$lib = '/<script src="supabase-[\d.]+\.js"><\/script>/';
if (preg_match_all($lib, $page) !== 1 || !str_contains($page, '<head>')) { error_log('portal: the cloud library line in index.html has changed'); http_response_code(500); exit('The portal is being updated. Try again in a few minutes.'); }
$p = me(); if ($p && $p['status'] !== 'active') $p = null;
$us = json_encode(['me' => $p ? ['id' => $p['id'], 'email' => $p['email']] : null], JSON_HEX_TAG);
/* The page looks for this key to know, before anything is drawn, whether someone is signed in. */
$key = "try{localStorage." . ($p ? "setItem('sb-bflvfcvltkpyshnedgtf-auth-token','here')" : "removeItem('sb-bflvfcvltkpyshnedgtf-auth-token')") . '}catch(e){}';
$page = str_replace('<head>', "<head><script>window.PORTAL=$us;$key</script>", $page);
$page = preg_replace($lib, '<script src="cloud.js?' . filemtime(__DIR__ . '/cloud.js') . '"></script>', $page);
if (stage() === 'practice') $page = str_replace('</body></html>', '<div id="practice" role="note"><b>Practice copy.</b> The real portal is still partners.twelfthspace.com. Changes made here will be replaced.</div><style>#practice{position:fixed;z-index:900;left:50%;bottom:14px;transform:translateX(-50%);width:max-content;max-width:calc(100vw - 32px);padding:10px 18px;border-radius:18px;background:#443a67;color:#fff;font:400 14px/1.4 inherit;text-align:center;pointer-events:none}</style></body></html>', $page);
echo $page;
