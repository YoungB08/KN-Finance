---
name: ui-design-system
description: >-
  Modern UI/UX design system and component guidelines featuring a Dark Mode default,
  Candy Red glassmorphism surfaces, soft rounded geometry (rounded-xl/rounded-2xl),
  Inter + Azeret Mono typography, responsive layout rules, smooth micro-interactions,
  WCAG accessibility contrast, and complete loading/empty/error states. Activate this
  skill whenever designing, building, styling, refactoring, or reviewing any web or
  app user interface, page, dashboard, form, modal, table, design token, CSS, or
  Tailwind UI component (thiết kế giao diện, chỉnh sửa UI/UX, build frontend/web/app).
---

# UI Design System (Dark Mode & Candy Red Glassmorphism)

Follow this design system whenever creating, updating, or reviewing frontend interfaces so every screen feels cohesive, refined, legible, and production-ready.

For copy-pasteable CSS custom properties, Tailwind v3/v4 configuration templates, glass utility classes, and clean component coding rules, read [tokens-and-components.md](./references/tokens-and-components.md) before writing styles or components.

---

## 1. Visual Identity & Theme

### Dark Mode Default
- **Default canvas**: Design dark-first on deep obsidian-charcoal backgrounds (`#09090B` base, `#111114` elevated) rather than flat pure `#000000` so depth, borders, and shadows remain perceptible.
- **Ambient atmosphere**: Layer subtle, low-opacity radial Candy Red ambient gradients behind hero sections or primary panels (`rgba(225, 29, 72, 0.12)` fading to transparent) to give warmth without reducing text contrast.

### Candy Red Glassmorphism
- **Translucent surfaces**: Use semi-transparent dark or subtly crimson-tinted fills paired with `backdrop-filter: blur(16px) saturate(140%)`.
- **Crisp hairline borders**: Frame glass containers with `1px solid` semi-transparent borders (`rgba(255, 255, 255, 0.08)` for neutral glass; `rgba(244, 63, 94, 0.28)` for Candy Red highlighted/active surfaces).
- **Specular top edge & soft shadows**: Add a delicate inner top highlight (`inset 0 1px 0 rgba(255, 255, 255, 0.08)`) and soft, wide diffused drop shadows (`0 12px 32px -8px rgba(0, 0, 0, 0.55)`) plus restrained Candy Red outer glow (`0 8px 28px -6px rgba(225, 29, 72, 0.28)`) reserved for primary CTAs and active focal cards.
- **Restraint & performance**: Avoid nesting more than 2 blurred glass layers directly on top of each other to prevent visual muddiness and GPU overdraw. Always provide a higher-opacity background fallback when `backdrop-filter` is unsupported.

---

## 2. Geometry, Spacing & Visual Hierarchy

### Soft Rounded Corners
- **Standard controls & cards**: Use `rounded-xl` (`12px`) for buttons, inputs, dropdowns, compact cards, and table wrappers.
- **Major containers & overlays**: Use `rounded-2xl` (`16px`) for primary dashboard panels, feature cards, dialogs, and drawers.
- **Pills & badges**: Use `rounded-full` for status pills, tags, and avatars.
- **Concentric nesting**: Ensure inner elements have a smaller radius than their parent (`innerRadius = outerRadius - padding`, e.g., `rounded-xl` inside a `rounded-2xl` card with `p-2`/`p-3`).

### Smooth Gradients
- Favor subtle multi-stop gradients for primary Candy Red buttons (`#F43F5E` → `#E11D48` → `#BE123C`), subtle glass surface sheens, and decorative dividers.
- Avoid harsh neon saturation, jarring color jumps, or high-contrast gradients directly behind body paragraphs.

### Whitespace & Visual Hierarchy
- Follow an **8px spacing rhythm** (`4px` micro-steps for tight icon/label alignment).
- Give containers generous internal breathing room (`p-5` / `p-6` on desktop cards, `p-4` on mobile; `gap-4` to `gap-6` between grid items; `space-y-6` to `space-y-8` between sections).
- Establish clear **3-level visual hierarchy**:
  1. **Primary focal point**: One dominant Candy Red CTA or key KPI per view/section.
  2. **Secondary structure**: Clean glass cards, clear section headers, subtle dividers.
  3. **Tertiary metadata**: Muted text (`#A1A1AA` / `#71717A`), secondary ghost buttons, hairline separators.

---

## 3. Typography

Load and apply two complementary typefaces:

| Role | Font Family | Usage |
| :--- | :--- | :--- |
| **UI & Editorial** | `Inter` (fallback: `system-ui, sans-serif`) | Headings, navigation, body text, form labels, buttons, tooltips |
| **Data, Code & Status** | `Azeret Mono` (fallback: `ui-monospace, monospace`) | Financial amounts, KPI figures, percentages, timestamps, IDs, code blocks, status badges/pills |

### Typographic Rules
- **Tabular numerals**: Always apply `font-variant-numeric: tabular-nums` (`tabular-nums` in Tailwind) on `Azeret Mono` numbers so columns, tables, and live counters never jitter horizontally.
- **Scale & rhythm**:
  - Page title: `1.5rem–2rem` (`24–32px`), `font-semibold`/`font-bold`, tight tracking (`-0.025em`), line-height `1.2`.
  - Section title: `1.125rem–1.25rem` (`18–20px`), `font-semibold`, tracking `-0.015em`.
  - Body text: `0.875rem–1rem` (`14–16px`), line-height `1.5–1.6`, max measure `65ch` for readability.
  - Mono badges & captions: `0.75rem` (`12px`), `Azeret Mono`, `font-medium`, uppercase with `tracking-wider` (`0.06em`) for status pills.
- Keep text off pure `#FFFFFF` when long-form: use `#F8FAFC` / `#F4F4F5` for primary text and `#A1A1AA` for secondary copy to reduce eye strain on dark glass.

---

## 4. UX, Motion & Accessibility Standards

### Multi-Device Responsiveness
- Design **mobile-first** with fluid layouts (`grid`, `flexbox`, container queries where helpful) across breakpoints (`sm` 640px, `md` 768px, `lg` 1024px, `xl` 1280px).
- Prevent unintended horizontal scroll on narrow screens; wrap wide data tables in horizontal scroll containers or adapt rows into stacked glass cards on mobile.
- Keep all interactive touch targets at least **44×44px** on touch viewports.

### Smooth Micro-Interactions
- Animate only compositor-friendly properties (`transform`, `opacity`, `border-color`, `background-color`, `box-shadow`). Never animate `width`, `height`, or `top/left` layout properties.
- Standard timings:
  - Hover / focus feedback: `150ms–200ms` (`cubic-bezier(0.2, 0.8, 0.2, 1)`).
  - Modals / panels / drawers: `200ms–280ms` ease-out enter, `150ms` ease-in exit.
  - Tactile button press: subtle `active:scale-[0.98]`.
- Always honor `@media (prefers-reduced-motion: reduce)` by disabling transforms/shimmers and keeping transitions instant or opacity-only.

### Accessibility & Color Contrast
- **WCAG AA minimum**: Maintain `>= 4.5:1` contrast for normal text and `>= 3:1` for large text (`>= 18px` bold / `>= 24px`) and interactive UI icons/borders—especially over translucent glass backgrounds.
- **No color-only meaning**: Pair semantic status colors (success, warning, danger, info) with an icon and/or concise text label in `Azeret Mono`.
- **Keyboard & screen readers**:
  - Use semantic HTML (`<button>`, `<a href>`, `<nav>`, `<main>`, `<label for>`, `<dialog>`).
  - Always show a crisp `:focus-visible` ring (`2px solid #FB7185` with `2px` offset) — never remove focus outlines without a visible replacement.
  - Add `aria-label` to icon-only buttons and `aria-live="polite"` to async status regions/toasts.

### Mandatory UI States
Every interactive control and data-driven view MUST explicitly handle all states:
1. **Loading**: Glass skeleton placeholders matching the exact layout geometry (avoid layout shift/CLS) or inline button spinner while disabling duplicate submits (`aria-busy="true"`).
2. **Empty**: Centered calm glass state with icon, brief explanation of why it is empty, and a clear next-step CTA.
3. **Error**: Distinct, non-alarming crimson-tinted alert explaining what failed in plain language plus a direct **Retry** or recovery action.
4. **Interactive states**: Default, hover, active/pressed, `:focus-visible`, disabled (`opacity-50 pointer-events-none`), and selected/current.

---

## 5. Workflow When Building or Editing UI

1. **Inspect existing project conventions first**: Check whether the project uses Tailwind v3, Tailwind v4, CSS Modules, or vanilla CSS before applying tokens. Preserve existing architecture and naming.
2. **Consult reference tokens**: Read [tokens-and-components.md](./references/tokens-and-components.md) for exact color values, CSS variables, Tailwind config snippets, and clean component structure.
3. **Compose with tokens, not magic values**: Reference design tokens / semantic classes consistently instead of scattering arbitrary hex colors or blur radii.
4. **Verify before finishing**: Run through the checklist below.

### Verification Checklist
- [ ] Dark mode base canvas and Candy Red glassmorphism surfaces have crisp 1px translucent borders and balanced blur/shadow without muddy over-nesting.
- [ ] Radii follow `rounded-xl` (controls/cards) and `rounded-2xl` (major containers/modals) with generous spacing.
- [ ] `Inter` is applied to UI text; `Azeret Mono` + `tabular-nums` is applied to numbers, code, IDs, and status tags.
- [ ] Layout adapts cleanly on mobile, tablet, and desktop with ≥ 44px touch targets and no horizontal overflow.
- [ ] Contrast meets WCAG AA (`>= 4.5:1` text), keyboard `:focus-visible` works on every control, and `prefers-reduced-motion` is respected.
- [ ] Loading, empty, error, and disabled states are all implemented cleanly.
