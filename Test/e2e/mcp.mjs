// Launched by mcp.sh against a new loopback fixture. Never print a token.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { chromium } from 'playwright';
import { BASE, CSP_PROBE, cspCheck, login, problems, state, untilSaved, watch } from './lib.mjs';

const { project, other, tokens } = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const SHOTS = process.argv[3];
let id = 0;

async function rpc(who, method, params) {
  const response = await fetch(`${BASE}/mcp`, {
    method: 'POST', redirect: 'manual',
    headers: { Authorization: `Bearer ${tokens[who]}`, 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream' },
    body: JSON.stringify({ jsonrpc: '2.0', id: ++id, method, params }),
  });
  assert.equal(response.status, 200, `${who} ${method}`);
  return response.json();
}
const call = (who, name, args) => rpc(who, 'tools/call', { name, arguments: args });
async function ok(who, name, args) {
  const reply = await call(who, name, args);
  assert.ok(reply.result && !reply.result.isError, `${who} ${name} ${args.action}: ${JSON.stringify(reply.error ?? reply.result)}`);
  return JSON.parse(reply.result.content[0].text);
}
async function refused(who, name, args, pattern) {
  const reply = await call(who, name, args);
  assert.ok(reply.error || reply.result.isError, `${who} ${name} ${args.action} was not refused`);
  assert.match(reply.error?.message ?? reply.result.content[0].text, pattern);
}
const ZINES = 'hotdogpress_zines';
const EDIT = 'hotdogpress_edit';
const zines = (who, action, args = {}) => ok(who, ZINES, { action, ...args });

// ---------------------------------------------------------------- tools/list
for (const [who, names] of [['member', [EDIT, ZINES]], ['viewer', [EDIT, ZINES]], ['reader', [ZINES]]]) {
  const tools = (await rpc(who, 'tools/list', {})).result.tools.filter((t) => t.name.startsWith('hotdogpress_'));
  assert.deepEqual(tools.map((t) => t.name).sort(), names, who);
  for (const tool of tools) {
    const bytes = Buffer.byteLength(JSON.stringify(tool.inputSchema));
    assert.ok(bytes < 5000, `${tool.name} schema is ${bytes} bytes`);
    assert.match(tool.title ?? tool.annotations.title, /^Hot Dog Press zine/);
    assert.equal(tool.annotations.readOnlyHint, tool.name === ZINES);
    if (who === 'member') console.log(`  ${tool.name}: schema ${bytes} bytes, description ${Buffer.byteLength(tool.description)} bytes`);
  }
}
console.log('PASS tools/list: both tools for a write token, only hotdogpress_zines for a read-only one');

// ---------------------------------------------------------------- a zine made entirely over MCP
const { zine_id, editor_url, ...created } = await ok('member', EDIT, { action: 'create', project_id: project, zine_title: 'Garden news', paper: 'letter' });
assert.equal(created.revision, 1);
assert.equal(new URL(editor_url).origin, BASE);
const blob = readFileSync(new URL('../fixtures/pdf/two-tone.jpg', import.meta.url)).toString('base64');
const photo = Number(await ok('member', 'file_write', { action: 'project_upload', project_id: project, filename: 'garden.jpg', blob }));
assert.ok(photo > 0);

let revision = 1;
const edit = async (action, args) => {
  const out = await ok('member', EDIT, { action, zine_id, revision, ...args });
  assert.equal(out.revision, ++revision);
  return out;
};
const LOWER = 'the garden market opens early, when neighbors bring warm bread, summer mint and wild honey; we mend tools, swap seeds and draw maps of every community plot';
const SPANISH = 'Mañana habrá pan, café y más: ¿quién trae jamón? Árboles, niños, pingüinos, corazón, camión y sueños llenan el jardín común según llegó el otoño';
const STYLES = [LOWER, LOWER.toUpperCase(), SPANISH, SPANISH.toUpperCase(), 'WWW. MMM @ WAGON — 100% “WOW” Wm', 'ill fill till lilt, jilt it; i.i.i. ttt fff'];
const words = (style, count) => Array.from({ length: count }, (_, i) => STYLES[style].split(' ')[i % STYLES[style].split(' ').length]);
const LAYOUTS = {
  cover: ['title', 'subtitle'], 'headline-body': ['title', 'body'], 'photo-full': ['caption'], 'photo-caption': ['title', 'body'],
  list: ['title', 'list'], quote: ['quote', 'attribution'], 'two-up': ['title', 'body'], 'back-cover': ['body', 'note'],
};
const PHOTOS = { cover: { photo }, 'photo-full': { photo }, 'photo-caption': { photo }, 'two-up': { photo, photo2: photo } };
/** Content for a slot: a text, or a list of eight-word bullets. */
const content = (slot, w) => (slot === 'list' ? Array.from({ length: Math.ceil(w.length / 8) }, (_, i) => w.slice(8 * i, 8 * i + 8).join(' ')) : w.join(' '));

/** The longest run of words per slot of every page that the tool still says fits, found by halving over write_page. */
async function fillToTheLimit(round) {
  const limits = [];
  for (const [p, [layout, slots]] of Object.entries(LAYOUTS).entries()) {
    const lo = Object.fromEntries(slots.map((s) => [s, 1]));
    const hi = Object.fromEntries(slots.map((s) => [s, s === 'list' ? 160 : 200]));
    const style = (slot) => (round + p + slots.indexOf(slot)) % STYLES.length;
    const write = (counts) => edit('write_page', {
      page: p + 1, layout, ...PHOTOS[layout], ...Object.fromEntries(slots.map((s) => [s, content(s, words(style(s), counts[s]))])),
    });
    while (slots.some((s) => hi[s] - lo[s] > 1)) {
      const mid = Object.fromEntries(slots.map((s) => [s, Math.floor((lo[s] + hi[s]) / 2)]));
      const cut = new Set((await write(mid)).warnings.map((w) => { assert.equal(w.issue, 'text_cut'); return w.slot; }));
      for (const s of slots) (cut.has(s) ? hi : lo)[s] = mid[s];
    }
    const out = await write(lo);
    assert.deepEqual(out.warnings, [], `${layout} at its limit`);
    assert.deepEqual(out.kept, []);
    assert.deepEqual(out.page.items.map((i) => i.by), out.page.items.map(() => 'ai'));
    for (const s of slots) limits.push({ layout, slot: s, words: lo[s], more: content(s, words(style(s), lo[s] + 1)) });
  }
  return limits;
}

const browser = await chromium.launch();
try {
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 1400 }, acceptDownloads: true });
  await ctx.addInitScript(CSP_PROBE);
  const page = await login(ctx, 'member', 'fixture-member');
  watch(page, 'editor');
  const open = async () => {
    await page.goto(editor_url);
    await page.waitForSelector('#hotdogpress-app[data-ready="true"]');
  };
  /** Every text item laid out by the editor's renderer at the sizes it reads at: this page view, a phone's, social frames, print. */
  const layouts = (more) => page.evaluate(async (more) => {
    const base = new URL(document.querySelector('script[data-main*="HotDogPress/Assets/js/app/main.js"]').dataset.main, document.baseURI).href;
    const m = await import(base);
    const { layoutText } = await import(new URL(`../core/render.js${new URL(base).search}`, base).href);
    const { panelSize } = await import(new URL(`../core/paper.js${new URL(base).search}`, base).href);
    const doc = m.editor.store.doc;
    const { w, h } = panelSize(doc.paper);
    const fonts = ['Anton', 'Atkinson Hyperlegible', 'Courier Prime'].map((f) => [...document.fonts].some((x) => x.family.includes(f) && x.status === 'loaded'));
    const g = document.createElement('canvas').getContext('2d');
    const shown = document.querySelector('.hdp-overlay').getBoundingClientRect().height;
    const heights = [shown, 525, 550, 637, 700, 800, 1000, 1200, 1440, Math.round((h * 300) / 25.4)];
    const cut = [];
    let checked = 0;
    let overflowsWithMore = 0;
    doc.pages.forEach((p, i) => p.items.filter((it) => it.type === 'text').forEach((it) => {
      for (const px of heights) {
        checked++;
        const l = layoutText(g, it, (px * w) / h, px, doc.look);
        if (l.overflow) cut.push({ page: i + 1, slot: it.slot, px, lines: l.lines.length, visible: l.visible });
      }
      const next = more.find((x) => x.layout === p.layout && x.slot === it.slot);
      if (next) {
        const runs = Array.isArray(next.more) ? next.more.map((t) => ({ text: `• ${t}` })) : [{ text: next.more }];
        if (layoutText(g, { ...it, runs }, (heights.at(-1) * w) / h, heights.at(-1), doc.look).overflow) overflowsWithMore++;
      }
    }));
    return { shown, fonts, checked, cut, overflowsWithMore };
  }, more);

  // Each round fills all fifteen text slots with other words until the tool says one more word is cut.
  for (let round = 0; round < STYLES.length; round++) {
    if (round === 3) {
      await edit('update', { paper: 'a4', margin_mm: 10, look: 'copy-shop' });
    }
    const limits = await fillToTheLimit(round);
    await open();
    const seen = await layouts(limits);
    assert.deepEqual(seen.fonts, [true, true, true], 'the bundled fonts are loaded');
    assert.ok(seen.shown >= 525, `the page view is ${seen.shown} px high`);
    assert.equal(seen.checked, 150, '15 text slots at 10 sizes');
    assert.deepEqual(seen.cut, [], `round ${round}: text cut where the tool said it fits`);
    console.log(`  round ${round}: ${seen.checked} layouts, none cut; with one more word ${seen.overflowsWithMore} of 15 are cut in print`);
    for (let n = 1; n <= 8 && (round === 0 || round === 3); n++) {
      await page.evaluate(async (i) => {
        const m = await import(new URL(document.querySelector('script[data-main*="HotDogPress/Assets/js/app/main.js"]').dataset.main, document.baseURI).href);
        m.editor.store.setPage(i);
      }, n - 1);
      await page.waitForTimeout(100);
      await page.locator('.hdp-overlay').locator('..').screenshot({ path: join(SHOTS, `mcp-round${round}-page${n}.png`) });
    }
  }
  console.log('PASS the editor cuts no text where write_page gave no warning, from the page view on a phone to 300 dpi print');

  // ---------------------------------------------------------------- the other edits
  await edit('update', { paper: 'letter', margin_mm: 6, zine_title: 'Garden news 2' });
  for (const [p, [layout, slots]] of Object.entries(LAYOUTS).entries()) {
    await edit('write_page', { page: p + 1, layout, ...PHOTOS[layout], ...Object.fromEntries(slots.map((s) => [s, s === 'list' ? ['Bread', 'Mint'] : `The ${s}`])) });
  }
  const moved = await edit('move_page', { page: 2, to_page: 4 });
  assert.deepEqual(moved.pages.map((p) => p.layout).slice(0, 4), ['cover', 'photo-full', 'photo-caption', 'headline-body']);
  const title = (await zines('member', 'read', { zine_id, page: 4 })).pages[0].items.find((i) => i.slot === 'title');
  assert.equal(title.text, 'The title');
  await edit('edit_text', { item_id: title.id, text: 'Warm bread' });
  await edit('update', { look: 'night' });
  const check = await zines('member', 'check_print', { zine_id });
  assert.equal(check.ready, true);
  assert.deepEqual([...new Set(check.issues.map((i) => i.issue))], ['outside_safe_area'], 'the moved pages, as move_page warned');
  assert.ok(moved.warnings.length > 0);
  const listed = await zines('member', 'list', { project_id: project });
  assert.deepEqual(listed.zines.map((z) => [z.id, z.title, z.revision]), [[zine_id, 'Garden news 2', revision]]);
  console.log('PASS create, update, write_page, move_page, edit_text, list, read, check_print');

  // ---------------------------------------------------------------- who may do what
  const write = { action: 'write_page', zine_id, revision, page: 1, layout: 'cover', title: 'No' };
  assert.equal((await zines('viewer', 'read', { zine_id })).can_edit, false);
  assert.equal((await zines('reader', 'read', { zine_id })).title, 'Garden news 2');
  assert.equal((await zines('reader', 'check_print', { zine_id })).ready, true);
  assert.equal((await zines('reader', 'list')).zines.length, 1);
  assert.deepEqual((await zines('outsider', 'list')).zines, []);
  await refused('viewer', EDIT, write, /Access denied/);
  await refused('viewer', EDIT, { action: 'create', project_id: project, zine_title: 'No' }, /Access denied/);
  await refused('outsider', ZINES, { action: 'read', zine_id }, /Access denied/);
  await refused('outsider', ZINES, { action: 'read', zine_id: 9999 }, /Access denied/);
  await refused('outsider', EDIT, write, /Access denied/);
  await refused('member', EDIT, { action: 'create', project_id: other, zine_title: 'No' }, /Access denied/);
  await refused('reader', EDIT, write, /not found|unknown|scope|read/i);
  await refused('member', EDIT, { ...write, revision: 1 }, new RegExp(`The zine is now at revision ${revision}\\. Read it again\\.`));
  await refused('member', EDIT, { ...write, body: 'x' }, /The cover layout has no body slot/);
  await refused('member', EDIT, { ...write, photo: 9999 }, /file 9999 is not a JPEG/);
  await refused('member', EDIT, { ...write, page: 9 }, /page/);
  await refused('member', EDIT, { ...write, layout: 'freeform' }, /layout/);
  assert.equal((await zines('member', 'read', { zine_id })).revision, revision, 'no refused call changed the zine');
  console.log('PASS viewer and read-only token read only, outsider sees nothing, stale and wrong edits refused');

  // ---------------------------------------------------------------- a person prints it, then changes it by hand
  await open();
  const s = await state(page);
  assert.equal(s.revision, revision);
  assert.equal(s.doc.pages[3].items.find((i) => i.slot === 'title').runs[0].text, 'Warm bread');
  await page.click('.hdp-export summary');
  await page.click('[data-export="save-pdf"]');
  await page.waitForFunction(() => /Saved to the project files as/.test(document.querySelector('.hdp-status').textContent), null, { timeout: 120000 });
  const saved = (await zines('member', 'check_print', { zine_id })).saved_pdfs;
  assert.deepEqual(saved.map((f) => [f.name, f.up_to_date]), [[`hotdogpress-${zine_id}-garden-news-2-letter.pdf`, true]]);
  await page.waitForTimeout(1100); // the times compared are whole seconds
  await page.evaluate(async () => {
    const m = await import(new URL(document.querySelector('script[data-main*="HotDogPress/Assets/js/app/main.js"]').dataset.main, document.baseURI).href);
    m.editor.store.update((d) => ({ ...d, pages: d.pages.map((p, i) => (i !== 0 ? p : { ...p, items: p.items.map((it) => (it.slot === 'title' ? { ...it, by: 'hand', runs: [{ text: 'By hand' }] } : it)) })) }));
  });
  await untilSaved(page, 'the edit by hand');
  ({ revision } = await zines('member', 'read', { zine_id }));
  assert.equal((await zines('member', 'check_print', { zine_id })).saved_pdfs[0].up_to_date, false);
  const kept = await edit('write_page', { page: 1, layout: 'cover', title: 'Agent', subtitle: 'New' });
  assert.deepEqual(kept.kept.map((k) => [k.slot, k.by, k.your_content_unused]), [['title', 'hand', true]]);
  assert.equal(kept.page.items.find((i) => i.slot === 'title').text, 'By hand');
  await cspCheck(page, 'editor');
  assert.deepEqual(problems, [], 'no console, page, HTTP or CSP problem in the editor');
  console.log('PASS the saved PDF is listed as current, then out of date; a title typed by hand survives write_page');
} finally {
  await browser.close();
}
