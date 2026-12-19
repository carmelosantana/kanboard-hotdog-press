# Changelog

## 0.4.0 — 2026-12-19

- Agents can work on zines through the McpServer plugin (0.7.0 or later). `hotdogpress_zines` lists and reads zines and
  checks one for print: text that would be cut off, missing or deleted photos, empty pages, text in the printer's
  border, and which saved PDFs are current. `hotdogpress_edit` creates a zine, writes a page from a layout, edits one
  text item, moves a page and changes the title, paper, margin and look.
- Agents follow the same project roles as people. Hand-made and locked items are never removed by an agent, every
  edit needs the zine's current revision, and deleting a zine and making its PDF stay in the browser.
- Without McpServer nothing changes.

## 0.3.1 — 2026-12-18

- Fixed: the 0.3.0 release zip left out the editor's tools (`Assets/js/app/tools/`), so the zine editor did not
  load. The shared release build now leaves out only root-level dev folders.

## 0.3.0 — 2026-12-11

- List My zines in Harbor's app launcher.
- Styled the import file picker.

## 0.2.0 — 2026-11-30

- The editor and zine lists use Harbor 2.3.0 theme colours when available, with built-in fallbacks.

## 0.1.2 — 2026-11-26

- **Ink saver** for the print PDF: white paper with no page backgrounds and dark ink, even from a dark look, for
  printers without an ink-saving setting. Photos, shapes, stickers and ink keep their colours.

## 0.1.1 — 2026-11-25

### Security
- An image asset's `file_id` must be a positive integer and never sits beside `data`; the editor URL-encodes it and fetches only valid ids, so a saved zine can no longer steer viewers' browsers to other routes.
- A zine holds at most 500 assets, and the editor loads only the assets its pages use.
- The editor fetches and decodes each image source once, however many asset ids name it, so a zine cannot make viewers repeat one credentialed fetch hundreds of times.
- Importing a `.hotdog` file refuses more than 500 assets (or a non-object `assets`) before decoding, sniffing or keeping any inline image, so a file of thousands of tiny images cannot burn CPU and memory first.

## 0.1.0 — 2026-11-24

- Zines in a project: a **Zines** page (from the project menu) to make, rename, remove, download and import zines,
  and **My zines** on the dashboard. Viewers open and export; members make and edit; managers remove.
- The editor: eight pages by hand (text typed in place, photos, shapes, stickers, ink), move, resize, rotate, lock,
  undo and redo; nine page layouts and three looks; Pages, Sheet and Booklet views; phone-width friendly.
- **Write in Mustard**: the zine as markdown with front matter, applied in the browser (hand-made and locked items
  stay); warnings and errors by line. **Import Mustard file** and **Download Mustard** carry `.mustard.md` files.
- Autosave two seconds after the last change, a tab buffer that survives a reload, a beacon when the tab closes, and
  a choice when someone else saved meanwhile (**Reload** or **Keep mine**). Errors a retry cannot fix (an ended
  session, a zine too large or not valid) stop saving and keep the edits in the tab.
- `.hotdog` files: a portable zine with its photos inlined, downloaded and imported (up to 16 MB).
- Exports made in the browser: the 300 dpi print PDF on Letter or A4 with fold and cut guides, in colour or black
  and white, saved to the project files if you like; social files (carousel ZIP at 3:4 or 4:5, cover, pin, story,
  sheet picture, Bluesky set of four, LinkedIn PDF) with the share sheet on phones.
- Spanish (es_ES) translation of the pages and the editor.
- Private by design: fonts, stickers and scripts ship in the plugin; nothing is requested from another site.
