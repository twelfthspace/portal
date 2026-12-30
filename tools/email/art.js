// Draws the pictures used in the portal's emails: node tools/email/art.js <folder of lucide icons (npm lucide-static, icons/)>
// Email programs do not show SVG, so they are PNG files in site/. The words in an email are never in a picture.
const fs = require('fs'), path = require('path'), { chromium } = require('playwright');
const icons = process.argv[2], site = path.join(__dirname, '../../site');
const A = 'M455.8,382.75c3.27,9.96,2.76,20.57-.89,31.13,15.6-24.04,19.39-63.66,7.36-104.46-17.34-58.82-60.95-97.8-97.4-87.05-36.45,10.75-51.95,67.14-34.61,125.96.29,1,.61,1.97.92,2.96,57.43-18.01,112.92-4.16,124.62,31.46Z';
const B = 'M427.66,435.39c-35.84,10.56-78.57-26.94-96.48-84.09-.78.25-1.56.47-2.35.73-58.26,19.14-95.88,63.92-84.02,100.02,11.86,36.11,68.7,49.86,126.97,30.73,42.2-13.86,73.54-41.17,83.13-68.89-6.89,10.62-16.08,18.21-27.25,21.5Z';
// name: [icon, upper petal, lower petal, icon colour]
const L = ['#8e65e5', '#443968', '#ffffff'], D = ['#d2b8ff', '#8e65e5', '#443968'];
const all = { chat: ['message-circle', L], mention: ['at-sign', L], reply: ['reply', L], news: ['megaphone', L], referral: ['user-plus', L], approved: ['check', L], declined: ['undo-2', L], details: ['credit-card', L], invite: ['mail-open', L], key: ['key-round', L], money: ['hand-coins', D], payout: ['wallet', D] };
(async () => {
  const b = await chromium.launch();
  const draw = async (name, svg, w, h) => { const p = await b.newPage({ viewport: { width: w, height: h }, deviceScaleFactor: 2 }); await p.setContent(`<style>*{margin:0}svg{display:block}</style>${svg}`); await p.screenshot({ path: path.join(site, `email-${name}.png`), omitBackground: true }); await p.close(); };
  for (const [name, [icon, [up, low, ink]]] of Object.entries(all)) {
    const inner = fs.readFileSync(path.join(icons, icon + '.svg'), 'utf8').replace(/<!--[^]*?-->/g, '').replace(/^[^]*?<svg[^>]*>|<\/svg>\s*$/g, '');
    await draw(name, `<svg width="218" height="254" viewBox="238 214 262 305"><path fill="${low}" d="${B}"/><path fill="${up}" d="${A}"/><g transform="translate(366 272) scale(2.7)" fill="none" stroke="${ink}" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">${inner}</g></svg>`, 218, 254);
  }
  await draw('logo', fs.readFileSync(path.join(site, 'favicon.svg'), 'utf8').replace(/^<\?xml.*?\?>/, '').replace('<svg ', '<svg width="44" height="44" '), 44, 44);
  await b.close();
})();
