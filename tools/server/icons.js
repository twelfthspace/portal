// The places where icons were wrong, drawn by the real page. sh tools/server/run.sh icons.js <folder>
const { chromium } = require('playwright'), path = require('path');
const [URL_, , OUT] = process.argv.slice(2), AMA = '00000000-0000-4000-8000-0000000000a2';
(async () => {
  const b = await chromium.launch(); let bad = 0; const ok = (n, y, g) => { if (!y) bad++; console.log((y ? 'ok   ' : 'FAIL ') + n + (y ? '' : ' :: ' + JSON.stringify(g))); };
  const p = await b.newPage({ viewport: { width: 1440, height: 900 }, deviceScaleFactor: 2 }), errs = []; p.on('pageerror', e => errs.push(e.message));
  await p.goto(URL_); await p.fill('#f-email', 'owner@studio.test'); await p.fill('#f-cur', 'Owner-pass1'); await p.click('#signinform button[type=submit]'); await p.waitForFunction(() => /admin-dashboard/.test(location.hash)); await p.waitForTimeout(800);
  // the partner fills in their own phone number, so that the WhatsApp and Call buttons show
  const call = (who, cookie, what, body) => fetch(URL_ + '/api.php?do=' + what, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Portal': who, cookie }, body: JSON.stringify(body) }), jar = r => r.headers.getSetCookie().map(x => x.split(';')[0]).pop();
  const mine = (await p.context().cookies()).map(c => c.name + '=' + c.value).join('; '), way = (await (await call('00000000-0000-4000-8000-0000000000a1', mine, 'people', { action: 'password_link', user_id: AMA })).json()).link;
  const ama = jar(await call('-', '', 'recover', { token: /=([a-f0-9]{64})/.exec(way)[1] })); await call(AMA, ama, 'write', { op: 'update', table: 'profiles', set: { phone: '0240000000' }, where: [['id', 'eq', AMA]] });
  await p.reload(); await p.waitForTimeout(1200);
  for (const h of ['partners', 'clients', 'projects', 'payments', 'commissions', 'payouts', 'referrals', 'messages', 'announcements', 'reports', 'audit', 'settings', 'partner-' + AMA]) {
    await p.evaluate(x => location.hash = 'admin-' + x, h); await p.waitForTimeout(350);
    const empty = await p.evaluate(() => [...document.querySelectorAll('svg path')].filter(x => /undefined|NaN/.test(x.getAttribute('d') || 'undefined')).length); ok(h + ' has no missing icon', !empty, empty);
  }
  ok('WhatsApp has its own mark', await p.evaluate(() => [...document.querySelectorAll('a[href*="wa.me"] svg')].filter(s => s.getAttribute('fill') === 'currentColor').length) >= 1);
  if (OUT) await p.screenshot({ path: path.join(OUT, 'partner.png') });
  await p.click('[data-act=pmenu]'); await p.waitForTimeout(400); if (OUT) await p.screenshot({ path: path.join(OUT, 'partner-menu.png') }); await p.keyboard.press('Escape');
  await p.setViewportSize({ width: 390, height: 844 }); await p.reload(); await p.waitForTimeout(1300); if (OUT) await p.screenshot({ path: path.join(OUT, 'partner-phone.png') });
  ok('no script errors', !errs.length, errs); await b.close(); process.exit(bad ? 1 : 0);
})();
