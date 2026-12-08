# FixItPro Brand & UI Standardization Contract

This contract aligns with `DESIGN.md` and `assets/css/stitch_foundation.css`. Always keep `assets/css/stitch_foundation.css` loaded last without overwriting its `:root` or `[data-theme]` tokens. Never alter PHP `$_POST` field `name` attributes, DOM `id`s, `data-*` JS hooks, fixed/itemized quotation logic, qualification notices, or release-filter assertions.

## 1. Brand & Solid Surface Tokens
- **Brand Orange & Actions:** `--color-primary: #EA580C`, `--action-primary: #C2410C` (hover `--action-primary-hover: #9A3412`), `--color-primary-text: #C2410C` (light) / `#FB923C` (dark). Never replace brand orange with blue, purple, or generic colors.
- **Solid Slate Surfaces Only:** Page canvas `--bg-primary` (`#F8FAFC` light / `#0A0D14` dark), recessed wells `--bg-secondary` (`#FFFFFF` light / `#121622` dark), cards/shell `--bg-card` (`#FFFFFF` light / `#171E2E` dark), hover surface `--bg-card-hover` (`#F8FAFC` light / `#1E273B` dark).
- **Zero Gradients, Blur, or Glow:** Never add `linear-gradient`, `radial-gradient`, `backdrop-filter`, glassmorphism, or decorative glow. Use crisp `1px solid var(--border)` outlines and subtle tonal elevation.
- **Geometry & Typography:**
  - `10px` radius (`--radius-md`) on all inputs, selects, and textareas (`min-height: 44px`).
  - `16px` radius (`--radius-lg`) on cards, dropdown panels, alerts, modals, and drawers.
  - Full pill radius (`9999px`) on primary actions, status chips, segmented filters, and active navigation items.
  - Fonts: `Wix Madefor Display` for headings/brand, `Instrument Sans` for UI/body/controls, `Source Code Pro` (`--font-mono`) for codes/coordinates. Always apply `font-variant-numeric: tabular-nums` on peso amounts, counts, and timestamps.

## 2. Visual Craft, Forms & Deterministic Button Placement
- **Section Hierarchy:** Uppercase tracked eyebrows (`11px`, `0.06em` tracking), `36px x 36px` soft-orange (`--color-primary-subtle`) icon badges on section headers, and tonal layering (`--bg-primary` canvas -> `--bg-secondary` recessed wells -> `--bg-card` elevated cards).
- **Form Layout:** Label-above-input alignment (`13px–14px`, `600` weight), intrinsic 2-column `.form-grid-2` (`repeat(auto-fit, minmax(min(100%, 240px), 1fr)); gap: 16px;`), default `rows="3"` textareas (`min-height: 84px`), `@container` `.card-container` wrappers, and `:has(input:checked)` selection cards.
- **Button Placement:**
  - **Page Header Actions:** Top-right of the title row (`.page-header-actions`).
  - **Form Submit & Step Navigation:** Bottom-right on desktop (`justify-content: flex-end; gap: 8px;`) and pinned inside a solid `--bg-card` sticky bottom bar (`border-top: 1px solid var(--border)`) on `<= 768px` mobile (`.form-actions-bar.is-sticky-mobile`).
  - **Card / Row Actions:** Right-aligned on desktop (`margin-left: auto`) or clean footer strip on mobile. Max 1 primary CTA per screen/card.

## 3. Dropdowns, Searchable Comboboxes & Popover Menus
- **Native Selects:** Strip default browser arrows (`appearance: none`) on `.form-select` / `select.form-control`, apply a custom SVG chevron (`right: 14px`) with light/dark stroke parity, and explicitly style `<option>` with `background-color: var(--bg-card); color: var(--text-primary);` so dark mode never flashes white.
- **Searchable Comboboxes:** Progressively enhance long `<select>` pickers (Bacolod Barangays, service categories, specific tasks) into `16px`-radius floating dropdown panels on solid `--bg-card` (`1px solid var(--border)`) with live search filtering, `44px` option rows, `#EA580C` active checkmark, and full keyboard navigation (`ArrowUp`/`ArrowDown`/`Enter`/`Escape`), always keeping the underlying `<select name="...">` synced.
- **Short Filters & Popovers:** Use segmented pill switchers or `:has(input:checked)` pill radio cards for 2–5 option filters, and `16px`-radius solid `--bg-card` popover menus for `⋯` row actions and topbar menus.

## 4. Unified Alerts, Toasts & SweetAlert2 Dialogs
- **SweetAlert2 (`Swal.fire`):** Solid `16px`-radius `--bg-card` surface, `1px solid var(--border)`, `Wix Madefor Display` title, and full-pill (`9999px`, `44px` min-height) `--action-primary`, `--color-danger`, and secondary outline buttons in both light and dark modes.
- **Toasts:** Non-blocking top-right (desktop) / top (mobile) toast notifications on solid `--bg-card` with `16px` radius, `1px solid var(--border)`, and a `4px` semantic accent bar (`--color-success`, `--color-warning`, `--color-danger`, `--color-info`).
- **Inline Banners & Field Validation:** Standardized `.alert` banners with icon, explicit message, and `4px` semantic left bar; inline `:user-invalid` / `.is-invalid` field validation borders and crisp `.form-error` hints.

## 5. Smart UX, Fixed/Itemized Pricing & Map Rules
- **Quotation Estimator:** Show fixed or itemized floor-to-ceiling pricing (`tabular-nums`) and live regulatory/qualification notices in a sticky/inset quotation summary bar that updates in real time as the customer selects a category, service, slot, or worker. Never introduce hourly billing into new UI.
- **Leaflet Maps:** Cap mobile map height at `clamp(210px, 32vh, 280px)` with an `Expand Map` / `Collapse Map` toggle, cooperative touch scroll protection (`dragging: false` on coarse pointers until expanded), and `map.invalidateSize()` on layout transitions.
- **Map Markers & Sync:** Worker markers use profile photos or worker-icon fallbacks (never numbers), active customer destination pin uses `#EA580C` (with subtle pulse ring), comparison pins use `#0284C7`, and floating worker preview cards stay synced two-way with the worker list.


## 6. Motion, Live Tracking Map & Mobile Ergonomics
- **GPU-Composited Motion Tokens:** `--motion-ease-out: cubic-bezier(0.22, 1, 0.36, 1)`, `160ms` press/popover, `200ms` fine-pointer card lift (`translateY(-2px)` + `--color-primary` border), `240ms` fade-and-rise with `40ms` stagger (`--stagger-index`, capped at 8 items), and crisp `2px` expanding pulse rings (`#059669` online/arrived, `#EA580C` en route/customer pin). All entrance, stagger, pulse, and route-dash animations must be disabled under `@media (prefers-reduced-motion: reduce)`.
- **Live Tracking Map (`customer/tracking.php`, `assets/js/map_controller.js`):** Interpolate worker GPS updates over `750ms` via `FixItMap.animateMarkerTo(...)` (`requestAnimationFrame`), render an animated `#EA580C` marching-dash route polyline (`.fx-route-line`), show real worker photo/initials pins (never numbers) + `#EA580C` pulsing customer pin, provide a pill `Recenter` button, and cap mobile map height at `clamp(230px, 36vh, 300px)` collapsed / `62vh` expanded with cooperative touch scroll.
- **Mobile Clearance (`375px–768px`):** Always preserve `padding-bottom: calc(92px + env(safe-area-inset-bottom, 0px))` on `body.has-mobile-nav .dashboard-main`, collapse `.form-grid-2` to `1fr` below `640px`, keep all mobile actions at `44px` min-height, and enforce zero horizontal overflow (`scrollWidth <= innerWidth`).
