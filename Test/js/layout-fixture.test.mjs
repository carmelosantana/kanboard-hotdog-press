// The numbers PHP's copy of the page geometry and text fitting is checked against (Test/PageLayoutsTest.php).
import { test } from 'node:test';
import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';
import { FILE, text } from '../tools/layout-fixture.mjs';
import { FONT_SOURCES } from '../../Assets/js/core/textfit.js';

test('Test/fixtures/layouts.json holds the current geometry (run Test/tools/layout-fixture.mjs, then fix PageLayouts.php)', () => {
  assert.equal(readFileSync(FILE, 'utf8'), text());
});

test('Test/fixtures/font-widths.json was measured from the bundled fonts (run Test/tools/font-widths.mjs)', () => {
  const widths = JSON.parse(readFileSync(new URL('../fixtures/font-widths.json', import.meta.url), 'utf8'));
  for (const [role, { sha256 }] of Object.entries(FONT_SOURCES)) assert.equal(widths[role].sha256, sha256, role);
});
