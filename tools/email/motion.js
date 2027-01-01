// Draws the moving picture on the panel of our big-moment emails: node motion.js <file.gif> <panel> <petals>
// It plays once. The first and last pictures are the finished one, for programs that do not move pictures.
const { chromium } = require('playwright'), { execFileSync } = require('child_process'), fs = require('fs'), os = require('os'), path = require('path'), [FILE, BG, C] = process.argv.slice(2);
const W = 218, H = 254;
const petal = (cx, cy, d, a, b, deg) => { const r = deg * Math.PI / 180, x = Math.sin(r), y = -Math.cos(r), p = [cx + x * (d - a), cy + y * (d - a)], q = [cx + x * (d + a), cy + y * (d + a)]; return `M${p}A${a} ${b} ${deg - 90} 1 1 ${q}A${a} ${b} ${deg - 90} 1 1 ${p}Z`; };
const clamp = (x) => Math.max(0, Math.min(1, x));
const spring = (x) => { x = clamp(x); return x === 1 ? 1 : 1 + 1.9 * (x - 1) ** 3 + .9 * (x - 1) ** 2; }; // a little past the end, then back
const grow = (cx, cy, len, b, deg, k) => k <= .01 ? '' : petal(cx, cy, 6 * k + len * k / 2, len * k / 2, b * k, deg); // from the heart outwards
// Petal after petal, until the circle is full. t goes from 0 (nothing yet) to 1 (finished).
const at = (t) => `<path fill="${C}" fill-rule="evenodd" d="${Array.from({ length: 12 }, (_, i) => grow(108, 132, 92, 22, i * 30, spring((t - i * .055) / .34))).join('')}"/>`;
(async () => {
  const b = await chromium.launch(), p = await b.newPage({ viewport: { width: W, height: H }, deviceScaleFactor: 2 }), tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'motion-'));
  const n = 38, steps = [[1, .5], [.72, .05], [.4, .05], [.14, .05], [0, .2], ...Array.from({ length: n }, (_, i) => [(i + 1) / n, .05])];
  let list = '';
  for (const [i, [t, sec]] of steps.entries()) { const f = path.join(tmp, `${i}.png`); await p.setContent(`<style>*{margin:0}svg{display:block}</style><svg width="${W}" height="${H}"><rect width="${W}" height="${H}" fill="${BG}"/>${at(t)}</svg>`); await p.screenshot({ path: f }); list += `file '${f}'\nduration ${sec}\n`; }
  fs.writeFileSync(path.join(tmp, 'list'), list);
  execFileSync('ffmpeg', ['-v', 'error', '-y', '-f', 'concat', '-safe', '0', '-i', path.join(tmp, 'list'), '-vf', 'split[a][b];[a]palettegen=max_colors=8[p];[b][p]paletteuse=dither=none:diff_mode=rectangle', '-fps_mode', 'vfr', '-loop', '-1', FILE]);
  fs.rmSync(tmp, { recursive: true }); await b.close();
})();
