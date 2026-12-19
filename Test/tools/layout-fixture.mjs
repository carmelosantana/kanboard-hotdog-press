// Writes Test/fixtures/layouts.json: the editor's page geometry and text fitting (impose.js, layouts.js, textfit.js) as
// numbers. Model/PageLayouts.php mirrors those files; PHPUnit checks it against this fixture, and
// Test/js/layout-fixture.test.mjs fails when the fixture is out of date. Run it after changing one of the three, then
// bring the PHP up to date: `node Test/tools/layout-fixture.mjs`.
import { writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { LAYOUT_NAMES, MAX_TEXT_CHARS } from '../../Assets/js/core/dog.js';
import { SAFE_MM, safeArea } from '../../Assets/js/core/impose.js';
import { BULLET, LAYOUTS, budget, place } from '../../Assets/js/core/layouts.js';
import { LOOKS } from '../../Assets/js/core/looks.js';
import { PAPERS, panelSize } from '../../Assets/js/core/paper.js';
import { FONT_METRICS, FONT_SOURCES, LINE_HEIGHT, linesThatFit, wrapText } from '../../Assets/js/core/textfit.js';

export const FILE = fileURLToPath(new URL('../fixtures/layouts.json', import.meta.url));

/** [paper, margin_mm, page] for the boxes: a corner page, a middle page and an upside-down page. */
const BOX_CASES = [['letter', 6, 1], ['a4', 10, 4], ['letter', 0, 7]];
const TEXTS = [
  '', ' ', 'one', 'one two three four five\nsix', 'abcdefghijklmnopqrstuvwxyz ok', 'a\n\nb', '\n', 'tail \n', '  lead  and   gaps ',
  'ñandú café 🌭🌭🌭 über', 'no\u00a0break\u2003space\u3000wide\ufeffmark', 'long word then supercalifragilisticexpialidocious end',
];

export function build() {
  const areas = [];
  for (const paper of Object.keys(PAPERS)) {
    for (const margin of [0, 3.5, 6, 10]) {
      for (let page = 1; page <= 8; page++) areas.push({ paper, margin, page, area: safeArea(paper, margin, page) });
    }
  }
  const boxes = [];
  for (const [paper, margin, page] of BOX_CASES) {
    for (const layout of LAYOUT_NAMES) {
      for (const s of LAYOUTS[layout].slots) {
        const fill = s.kind === 'image' ? { asset: 'a1' } : s.kind === 'list' ? { items: ['one', 'two'] } : { text: 'one' };
        const opts = { margin_mm: margin, page };
        const { id, ...item } = place(layout, { [s.name]: { ...fill, by: 'ai' } }, paper, opts)[0];
        boxes.push({ paper, margin, page, layout, slot: s.name, kind: s.kind, item, chars: budget(layout, s.name, paper, opts) });
      }
    }
  }
  const lines = [];
  for (const role of [...Object.keys(FONT_METRICS), 'nope']) {
    for (const box of [0, 10, 15.47, 15.48, 27.48, 60.3]) for (const size of [0, 4, 10]) lines.push({ box, size, role, fit: linesThatFit(box, size, role) });
  }
  const wraps = TEXTS.flatMap((text) => [1, 7, 13, 40].map((chars) => (
    { text, chars, lines: wrapText(text, (s) => [...s].length <= chars).length })));
  return {
    bullet: BULLET,
    safe_mm: SAFE_MM,
    line_height: LINE_HEIGHT,
    max_text_chars: MAX_TEXT_CHARS,
    looks: Object.keys(LOOKS),
    panels: Object.fromEntries(Object.keys(PAPERS).map((p) => [p, panelSize(p)])),
    metrics: Object.fromEntries(Object.entries(FONT_METRICS).map(([role, m]) => [role, { ...m, file: FONT_SOURCES[role].file }])),
    slots: Object.fromEntries(LAYOUT_NAMES.map((l) => [l, LAYOUTS[l].slots.map((s) => s.name)])),
    areas, boxes, lines, wraps,
  };
}

/** One entry a line, so a changed number shows up as one changed line. */
export const text = () => `{\n${Object.entries(build()).map(([k, v]) => `"${k}": ${
  Array.isArray(v) && typeof v[0] === 'object' ? `[\n${v.map((e) => JSON.stringify(e)).join(',\n')}\n]` : JSON.stringify(v)}`).join(',\n')}\n}\n`;

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  writeFileSync(FILE, text());
  console.log(FILE);
}
