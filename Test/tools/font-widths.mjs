// Writes Test/fixtures/font-widths.json: the width, in em, that headless Chromium's canvas gives sample strings in each
// bundled font. PHPUnit checks Model/FontWidths.php, which reads the same font files, against it. Run it when a font
// changes. Run from the harness root: node HotDogPress/Test/tools/font-widths.mjs
import { createRequire } from 'node:module';
import { readFileSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { FONT_SOURCES } from '../../Assets/js/core/textfit.js';

const { chromium } = createRequire(import.meta.url)(process.env.PLAYWRIGHT || 'playwright');
const SAMPLES = [
  'The quick brown fox jumps over the lazy dog', 'SPHINX OF BLACK QUARTZ, JUDGE MY VOW', 'AVATAR WAVE To Ty Ye P. LT fi ffl',
  '0123456789 £$€% #1 & (more)', 'Árbol, ñandú, über, ¿qué?', '“Quotes” — dash – it’s…', '• one bullet', 'mmmmmmmmmm', 'iiiiiiiiii',
];
const browser = await chromium.launch();
try {
  const page = await browser.newPage();
  const out = {};
  for (const [role, { family, file, sha256 }] of Object.entries(FONT_SOURCES)) {
    const bytes = [...readFileSync(new URL(`../../Assets/fonts/${file}`, import.meta.url))];
    const widths = await page.evaluate(async ({ family, bytes, SAMPLES }) => {
      const face = new FontFace(family, new Uint8Array(bytes));
      await face.load();
      document.fonts.add(face);
      const g = new OffscreenCanvas(10, 10).getContext('2d');
      g.font = `1000px "${family}"`;
      return SAMPLES.map((s) => [s, g.measureText(s).width / 1000]);
    }, { family, bytes, SAMPLES });
    out[role] = { sha256, widths: Object.fromEntries(widths) };
  }
  const file = fileURLToPath(new URL('../fixtures/font-widths.json', import.meta.url));
  writeFileSync(file, `${JSON.stringify(out, null, 2)}\n`);
  console.log(file);
} finally {
  await browser.close();
}
