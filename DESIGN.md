# FixItPro Design System — Original Brand, Stitch Foundation

The original FixItPro logo and orange/slate palette are the brand authority. `Stitch_Design_References/fixitpro_design_system.md` and its HTML exports guide layout, composition, spacing, component styling and typography. Their warm brown palette, replacement logo, hardcoded people, counts, rates and booking examples are not application requirements. Phase 1 establishes the shared foundation. Individual customer, worker, administrator and public page compositions require separate approval.

## Visual identity

Trustworthy and task-focused, with FixItPro orange on slate neutrals. Use solid colors, white or slate cards, low-contrast outlines, rounded actions and comfortable spacing. Do not add gradients, glass effects or decorative glow. The original logo asset is `assets/uploads/FixitProLogo-removebg-preview.png`; show this same asset in public and role navigation, footers and authentication. Preserve the existing role navigation, Chat, notification center, booking stages, map controls and all application behaviors.

| Role | Light | Dark | Token |
| --- | --- | --- | --- |
| Page canvas | `#F8FAFC` | `#0A0D14` | `--bg-primary` |
| Recessed surface | `#FFFFFF` | `#121622` | `--bg-secondary` |
| Card and shell | `#FFFFFF` | `#171E2E` | `--bg-card` |
| Raised/hover surface | `#F8FAFC` | `#1E273B` | `--bg-card-hover` |
| Main text | `#0F172A` | `#F1F5F9` | `--text-primary` |
| Supporting text | `#334155` | `#CBD5E1` | `--text-secondary` |
| Outline | `#E2E8F0` | `rgba(255,255,255,.08)` | `--border` |
| Primary action | `#C2410C` | `#C2410C` | `--action-primary` |
| Brand orange | `#EA580C` | `#EA580C` | `--color-primary` |
| Primary text/link | `#C2410C` | `#FB923C` | `--color-primary-text` |
| Success | `#059669` | `#10B981` | `--color-success` |
| Warning | `#B45309` | `#F59E0B` | `--color-warning` |
| Error | `#DC2626` | `#EF4444` | `--color-danger` |
| Information/map comparison | `#0284C7` | `#0284C7` | `--color-info` |

The remaining surface tokens and semantic containers live in `assets/css/stitch_foundation.css`. Never infer a booking status from color alone: labels and next actions remain visible.

## Typography and spacing

- **Wix Madefor Display** for headings and brand, weight 600–700. **Instrument Sans** for body, navigation, labels and controls, weight 400–700. **Source Code Pro** only for codes, coordinates and aligned technical values. All three variable fonts and OFL licenses are self-hosted under `assets/vendor/fonts/`.
- Page heading 32–36px desktop and approximately 28–32px mobile; section heading 24px; content title 16–20px; body 15–17px; labels 12–14px. Use line height around 1.45–1.6. Use tabular numerals for pesos, counts and timestamps.
- Use a 4px/8px spacing rhythm: 8px for close controls, 16px inside compact groups, 24px inside cards and between related blocks, 32px between major desktop sections. Keep content within approximately 1240px plus shell navigation.
- Radius: 10px controls and inputs, 16px content cards, full pill radius for primary actions, status chips and active navigation. Static cards use a subtle border and minimal shadow.

## Shared components

- The role sidebar is 256px on desktop, a drawer below 992px. Preserve role-specific items and Chat unread badges. The 64px topbar carries Bacolod City context, notifications, theme control and account identity. The mobile bottom bar remains available at 768px and below.
- `.btn`, `.btn-primary`, `.btn-outline`, `.btn-ghost`, `.btn-secondary`, `.btn-danger`, `.card`, `.badge`, `[data-status]`, `.form-control`, `.form-select`, tables and SweetAlert dialogs use the shared palette and shape rules. Keep controls at least 44px on touch surfaces, clear focus rings, loading and disabled states, and labels for every input.
- The theme toggle persists `sw-theme`, updates the page theme and browser theme color, and exposes its state through `aria-pressed`. All components must remain legible in light and dark modes. Use reduced motion preferences and avoid sticky hover effects on touch devices.
- Notifications and Chat retain real unread state and existing JS behavior. Dialogs need labeled actions, focus handling and error recovery. Maps retain Leaflet. Worker markers use profile photos or worker-icon fallbacks, never numbers; customer comparison pins remain blue.
- Three-stage quotation booking is authoritative across eight categories, 25 active specific services, and 28 retired historical service records. Show fixed or itemized quotations; do not introduce hourly billing into new UI. Qualification and regulatory messages must remain visible and accurate.

## Implementation boundary

`assets/css/stitch_foundation.css` is the shared visual layer loaded after existing styles. It restores the pre-UI/UX orange/slate tokens while retaining Stitch component styling and fonts. Existing CSS classes and JavaScript selectors remain in place so server-rendered pages and enhancements keep working. The source references are denied by Apache and excluded from release archives. Future interface phases should use these tokens and compare live screenshots against the rendered Stitch layouts, without copying their prototype branding or records.
