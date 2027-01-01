<?php
/* How the portal's emails look. Tables and inline styles, because that is what email programs keep.
   The petals are a background picture (tools/email/art.js); without pictures the email still reads in full. */
declare(strict_types=1);

/* false: chat emails say who wrote, but not what they wrote. */
const MAIL_WORDS = true;
const MAIL_SANS = "'Inter Tight',Inter,'Helvetica Neue',Helvetica,Arial,sans-serif";
const MAIL_SERIF = "'Libre Caslon Condensed',Georgia,'Times New Roman',serif";

function mail_cut(string $s, int $max): string { $s = trim($s); return mb_strlen($s) > $max ? rtrim(mb_substr($s, 0, $max - 1)) . '…' : $s; }
function mail_money(int $pesewas): string { return 'GHS ' . number_format($pesewas / 100, 2); }
function mail_day(string $d): string { return (new DateTimeImmutable($d))->format('j F Y'); }
/* What someone wrote, or what they sent when there are no words. */
function mail_words(string $body, array $files): string {
  if (!MAIL_WORDS) return '';
  $body = preg_replace(['/`([^`\n]+)`/', '/\*\*([^*\n]+)\*\*/', '/(^|[\s(])_([^_\n]+)_(?=$|[\s).,!?])/'], ['$1', '$1', '$1$2'], trim($body)) ?? $body;
  if ($body !== '') return mail_cut($body, 400);
  $n = count($files); $type = (string)($files[0]['type'] ?? '');
  if ($n > 1) return "Sent $n files";
  return str_starts_with($type, 'audio/') ? 'Sent a voice note' : (str_starts_with($type, 'image/') ? 'Sent a photo' : 'Sent a file');
}

/* $m: dark (dark panel, for money), label, title, em (end of the title, in italics), text, from and quote
   (what someone wrote), facts (name => value), button, link, foot, off (link to turn these emails off). */
function email_html(string $hi, array $m): string {
  $h = fn(string $v): string => htmlspecialchars($v, ENT_QUOTES);
  $sans = $h(MAIL_SANS); $serif = $h(MAIL_SERIF); $url = $h(portal_url());
  $dark = !empty($m['dark']); [$bg, $ink, $soft] = $dark ? ['#443968', '#ffffff', '#d2b8ff'] : ['#d2b8ff', '#443968', '#443968'];
  $p = fn(string $style, string $html): string => "<p style=\"margin:0;font-family:$sans;$style\">$html</p>";
  $long = mb_strlen($m['title'] . ($m['em'] ?? '')) > 60;
  /* A short ending stays on one line. */
  $end = $m['em'] ?? ''; if (mb_strlen($end) <= 16) $end = str_replace(' ', "\u{A0}", $end);
  $title = $h($m['title']) . (($m['em'] ?? '') !== '' ? ' <em style="font-family:' . $serif . ';font-style:italic;font-weight:400;letter-spacing:-.01em">' . $h($end) . '</em>' : '');

  $in = $p('font-size:16px;line-height:1.55;color:#443968', ($hi !== '' ? 'Hi ' . $h(explode(' ', trim($hi))[0]) . ',' : '') . (($m['text'] ?? '') !== '' ? ($hi !== '' ? '<br>' : '') . nl2br($h($m['text']), false) : ''));
  if (($m['quote'] ?? '') !== '') {
    $from = $m['from'] ?? ''; $two = '';
    foreach (array_slice(preg_split('/\s+/', trim($from)) ?: [], 0, 2) as $w) $two .= mb_strtoupper(mb_substr($w, 0, 1));
    $in .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:20px"><tr>'
      . "<td width=\"52\" valign=\"bottom\" style=\"padding-right:12px\">" . ($from === 'Twelfthspace' ? "<img src=\"{$url}email-logo.png\" width=\"40\" height=\"40\" alt=\"\" style=\"display:block;border:0\">"
        : "<table role=\"presentation\" cellpadding=\"0\" cellspacing=\"0\"><tr><td width=\"40\" height=\"40\" align=\"center\" valign=\"middle\" bgcolor=\"#d6d5f5\" style=\"border-radius:20px;font:700 14px/40px $sans;color:#443968\">" . $h($two) . '</td></tr></table>') . '</td>'
      . '<td valign="bottom" bgcolor="#f4f3fa" style="border-radius:24px 24px 24px 6px;padding:18px 22px">'
      . $p('font-size:14px;line-height:1.4;font-weight:700;color:#443968', $h($from))
      . $p('margin-top:4px;font-size:16px;line-height:1.55;color:#443968;word-break:break-word', nl2br($h($m['quote']), false)) . '</td></tr></table>';
  }
  if ($m['facts'] ?? []) {
    $in .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:18px">'; $first = true;
    foreach ($m['facts'] as $k => $v) {
      $line = $first ? '' : 'border-top:1px solid #e6e3f1;'; $first = false;
      $in .= "<tr><td valign=\"top\" style=\"{$line}padding:13px 16px 13px 0;font:400 15px/1.45 $sans;color:#635989\">" . $h((string)$k) . "</td><td align=\"right\" valign=\"top\" style=\"{$line}padding:13px 0;font:700 15px/1.45 $sans;color:#443968;word-break:break-word\">" . $h((string)$v) . '</td></tr>';
    }
    $in .= '</table>';
  }
  $in .= '<table role="presentation" cellpadding="0" cellspacing="0" style="margin-top:26px"><tr><td bgcolor="#443968" style="border-radius:26px"><a href="' . $h($m['link']) . "\" style=\"display:inline-block;padding:16px 28px;font:700 16px/20px $sans;color:#ffffff;text-decoration:none;border-radius:26px\">" . $h($m['button']) . '</a></td></tr></table>';
  if (($m['foot'] ?? '') !== '') $in .= $p('margin-top:22px;font-size:14px;line-height:1.55;color:#635989', $h($m['foot']));

  $peek = $h(mail_cut(($m['quote'] ?? '') ?: (($m['text'] ?? '') ?: ($m['foot'] ?? '')), 140));
  return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light only"><meta name="supported-color-schemes" content="light only"><title>' . $h(trim($m['title'] . ' ' . ($m['em'] ?? ''))) . '</title>'
    . '<style>:root{color-scheme:light only}@media (max-width:560px){.out{padding:24px 10px 32px!important}.pan{height:auto!important;padding:28px 24px 192px!important;background-size:155px 181px!important}.big{font-size:' . ($long ? 27 : 33) . 'px!important;max-width:none!important}.in{padding:26px 16px 28px!important}.ft{padding:26px 0 26px 24px!important}.fp{width:96px!important;padding:24px 22px 24px 0!important}.fp img{width:78px!important}}</style></head>'
    . '<body style="margin:0;padding:0;background:#f5f4ec">'
    . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:#f5f4ec">' . $peek . str_repeat('&#847;&zwnj;&nbsp;', 60) . '</div>'
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#f5f4ec"><tr><td class="out" align="center" style="padding:36px 16px 44px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;text-align:left">'
    . '<tr><td style="padding:0 0 20px 10px"><table role="presentation" cellpadding="0" cellspacing="0"><tr><td width="44"><img src="' . $url . 'email-logo.png" width="44" height="44" alt="" style="display:block;border:0"></td><td style="padding-left:12px;font:700 19px/1.2 ' . $sans . ';letter-spacing:-.02em;color:#443968">Twelfthspace Partners</td></tr></table></td></tr>'
    . '<tr><td bgcolor="#ffffff" style="background:#ffffff;border-radius:34px;padding:10px">'
    . "<table role=\"presentation\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\"><tr><td class=\"pan\" height=\"208\" valign=\"middle\" bgcolor=\"$bg\" style=\"background-color:$bg;background-image:url({$url}email-" . ($dark ? 'moving.gif?v=2' : 'petals.png') . ");background-repeat:no-repeat;background-position:right bottom;background-size:218px 254px;border-radius:26px;padding:36px 34px\">"
    . $p("font-size:15px;line-height:1.3;font-weight:700;color:$soft", $h($m['label']))
    . "<h1 class=\"big\" style=\"margin:12px 0 0;max-width:310px;font-family:$sans;font-size:" . ($long ? 29 : 38) . "px;line-height:1.12;font-weight:700;letter-spacing:-.03em;color:$ink;word-break:break-word\">$title</h1></td></tr></table>"
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td class="in" style="padding:32px 34px 34px">' . $in . '</td></tr></table></td></tr>'
    . '<tr><td align="center" style="padding:12px 0 0">' . email_foot([['Open the portal', portal_url()], [MAIL_FROM, 'mailto:' . MAIL_FROM], ['twelfthspace.com', 'https://twelfthspace.com']], '#443968', '#d2b8ff', "{$url}email-petals-dark.png")
    . (($m['off'] ?? '') !== '' ? $p('margin:18px 20px 0;font-size:13px;line-height:1.6;color:#635989', 'You get these emails because notifications are on.<br><a href="' . $h($m['off']) . '" style="color:#635989;text-decoration:underline">Turn them off</a>') : '')
    . '</td></tr></table></td></tr></table></body></html>';
}
/* The end of every email: our petals, who we are, and links ([words, address]). */
function email_foot(array $links, string $deep, string $soft, string $img): string {
  $p = fn(string $style, string $html): string => '<p style="margin:0;font-family:' . htmlspecialchars(MAIL_SANS, ENT_QUOTES) . ";$style\">$html</p>";
  return "<table role=\"presentation\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" bgcolor=\"$deep\" style=\"background:$deep;border-radius:34px\"><tr><td class=\"ft\" valign=\"middle\" style=\"padding:32px 0 32px 34px;text-align:left\">"
    . $p('font-size:22px;line-height:1.2;font-weight:700;letter-spacing:-.02em;color:#ffffff', 'Twelfthspace')
    . $p('margin-top:4px;font-size:14px;line-height:1.5;color:#ffffff', '<span style="white-space:nowrap">Startup creative team,</span> <span style="white-space:nowrap">Accra, Ghana</span>')
    . $p("margin-top:16px;font-size:14px;line-height:1.75;font-weight:700;color:$soft", implode('<br>', array_map(fn($l) => '<a href="' . htmlspecialchars($l[1], ENT_QUOTES) . "\" style=\"color:$soft;text-decoration:none;white-space:nowrap\">" . htmlspecialchars($l[0], ENT_QUOTES) . '</a>', $links)))
    . "</td><td class=\"fp\" width=\"150\" align=\"right\" valign=\"middle\" style=\"padding:26px 34px 26px 0;font-size:0;line-height:0\"><img src=\"$img\" width=\"112\" alt=\"\" style=\"display:block;border:0;width:112px;height:auto;margin-left:auto\"></td></tr></table>";
}
/* The same email in plain words, for programs that show no design. */
function email_text(string $hi, array $m): string {
  $facts = ''; foreach ($m['facts'] ?? [] as $k => $v) $facts .= "$k: $v\r\n";
  return implode("\r\n\r\n", array_filter([$hi !== '' ? 'Hi ' . explode(' ', trim($hi))[0] . ',' : '', trim($m['title'] . ' ' . ($m['em'] ?? '')), $m['text'] ?? '', ($m['quote'] ?? '') !== '' ? ($m['from'] ?? '') . ': ' . $m['quote'] : '', trim($facts), "{$m['button']}:\r\n{$m['link']}", $m['foot'] ?? '', ($m['off'] ?? '') !== '' ? "Turn these emails off:\r\n{$m['off']}" : ''])) . "\r\n";
}
