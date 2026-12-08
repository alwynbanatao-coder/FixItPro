# FixItPro — Workspace Engineering & UI/UX Guide

This repository implements **FixItPro**, a Bacolod City home-service booking platform with three roles (Customer, Worker, Administrator) built on PHP, MySQL, Leaflet, and SweetAlert2.

## Authoritative Design & Safety Rules
Follow `DESIGN.md`, `assets/css/stitch_foundation.css`, and `.agent/rules/fixitpro-ui.md` on every change:

1. **Brand & Solid Surfaces:**
   - FixItPro orange (`--color-primary: #EA580C`, `--action-primary: #C2410C`, `--color-primary-text: #C2410C` light / `#FB923C` dark) and slate neutrals (`--bg-primary`, `--bg-secondary`, `--bg-card`, `--bg-card-hover`).
   - Solid surfaces only: **zero gradients**, **zero glass/backdrop-blur**, **zero decorative glow**, crisp `1px solid var(--border)` outlines.
   - Radius: `10px` inputs/selects (`44px` min-height), `16px` cards/dropdowns/alerts/modals/drawers, `9999px` full pill on primary actions, status chips, segmented filters, and active nav items.
   - Typography: `Wix Madefor Display` for headings, `Instrument Sans` for UI/body, `Source Code Pro` for codes/coordinates, and `font-variant-numeric: tabular-nums` on all peso amounts, counts, and timestamps.
   - Keep `assets/css/stitch_foundation.css` loaded last without overwriting its tokens.

2. **Visual Craft, Forms & Controls:**
   - Uppercase tracked eyebrows (`11px`), `36px x 36px` soft-orange icon badges on section headers, tonal layering (`--bg-primary` -> `--bg-secondary` -> `--bg-card`), `.form-grid-2` 2-column field grids, `rows="3"` textareas, label-above-input alignment, and bottom-right desktop / solid `--bg-card` sticky-mobile form action bars.
   - Custom SVG chevron `.form-select` with explicit dark-mode `<option>` parity; progressive searchable `16px`-radius combobox panels for long `<select>` lists (synced to underlying `<select name="...">`); segmented pills for 2–5 option filters; `16px`-radius solid `--bg-card` popover menus.

3. **Alerts, Toasts & Dialogs:**
   - Global SweetAlert2 (`Swal.fire`) dialogs use solid `16px` `--bg-card`, `1px solid var(--border)`, `Wix Madefor Display` titles, and full-pill action buttons.
   - Non-blocking toast notifications and inline `.alert` banners use a `4px` semantic accent bar (`--color-success`, `--color-warning`, `--color-danger`, `--color-info`) and explicit inline validation hints.

4. **Pricing, Qualification & Map Contracts:**
   - Three-stage quotation booking is authoritative: show fixed or itemized quotations (`tabular-nums`) and live quotation estimators—never introduce hourly billing into new UI. Keep qualification and regulatory notices visible and accurate.
   - Mobile Leaflet maps cap at `clamp(210px, 32vh, 280px)` with `Expand Map` toggle, cooperative touch scroll protection, and `map.invalidateSize()` on transitions. Worker markers use profile photos or worker-icon fallbacks (never numbers), active customer pin is `#EA580C`, comparison pins are `#0284C7`, and map pins sync two-way with worker cards.

5. **Preservation & Verification:**
   - Never alter PHP `$_POST` field `name` attributes, DOM `id`s, `data-*` JS hooks, or release-filter assertions.
   - After edits, run `php -l` on modified `.php` files, `node --check` on modified `.js` files, and `php tests/test_release_filter.php` (all 506 checks must pass).
