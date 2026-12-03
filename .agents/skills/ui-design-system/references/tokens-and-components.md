# Design Tokens & Clean Component Reference

Reference tokens, configuration templates, glassmorphism utilities, and component engineering rules for the `ui-design-system` skill.

> **Note:** Treat the snippets below as canonical templates. Always adapt syntax to match the target project's actual CSS/Tailwind version and existing token naming conventions.

---

## 1. Fonts Setup (`Inter` & `Azeret Mono`)

### HTML `<link>` (or equivalent framework font loader such as `next/font/google`)

```html
<link rel="preconnect" href="https://fonts.googleapis.com" />
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
<link
  href="https://fonts.googleapis.com/css2?family=Azeret+Mono:wght@400;500;600;700&family=Inter:wght@400;500;600;700&display=swap"
  rel="stylesheet"
/>
```

---

## 2. CSS Custom Properties (Design Tokens)

```css
:root,
[data-theme="dark"] {
  color-scheme: dark;

  /* Typography */
  --font-sans: "Inter", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
  --font-mono: "Azeret Mono", ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;

  /* Base Canvas & Surfaces (Dark Mode Default) */
  --bg-canvas: #09090b;
  --bg-subtle: #111114;
  --bg-elevated: #18181c;

  /* Candy Red Glassmorphism Surfaces */
  --glass-bg: rgba(20, 18, 22, 0.62);
  --glass-bg-hover: rgba(28, 24, 30, 0.72);
  --glass-bg-strong: rgba(16, 14, 18, 0.82);
  --glass-red-bg: rgba(225, 29, 72, 0.10);
  --glass-red-bg-hover: rgba(225, 29, 72, 0.16);
  --glass-blur: 16px;
  --glass-blur-heavy: 24px;

  /* Candy Red Brand Palette */
  --candy-300: #fda4af;
  --candy-400: #fb7185; /* Focus rings, readable accent text on dark */
  --candy-500: #f43f5e; /* Gradient start / highlights */
  --candy-600: #e11d48; /* Primary Candy Red CTA */
  --candy-700: #be123c; /* Hover / gradient end */
  --candy-800: #9f1239; /* Pressed / active state */
  --candy-glow: rgba(225, 29, 72, 0.30);

  /* Text Hierarchy (WCAG AA compliant on #09090B and glass surfaces) */
  --text-primary: #f4f4f5;   /* ~16:1 on #09090B */
  --text-secondary: #a1a1aa; /* ~7.5:1 on #09090B */
  --text-muted: #71717a;     /* Decorative / captions >= 14px bold or secondary hints */
  --text-on-candy: #ffffff;  /* >= 4.7:1 on #E11D48 / #BE123C */

  /* Borders & Specular Highlights */
  --border-subtle: rgba(255, 255, 255, 0.08);
  --border-strong: rgba(255, 255, 255, 0.15);
  --border-candy: rgba(244, 63, 94, 0.30);
  --border-candy-strong: rgba(251, 113, 133, 0.50);
  --glass-highlight: inset 0 1px 0 rgba(255, 255, 255, 0.08);

  /* Semantic Status Colors (Dark-tuned) */
  --status-success-text: #4ade80;
  --status-success-bg: rgba(34, 197, 94, 0.12);
  --status-success-border: rgba(74, 222, 128, 0.28);

  --status-warning-text: #fbbf24;
  --status-warning-bg: rgba(245, 158, 11, 0.12);
  --status-warning-border: rgba(251, 191, 36, 0.28);

  --status-danger-text: #fda4af;
  --status-danger-bg: rgba(225, 29, 72, 0.16);
  --status-danger-border: rgba(244, 63, 94, 0.36);

  --status-info-text: #38bdf8;
  --status-info-bg: rgba(14, 165, 233, 0.12);
  --status-info-border: rgba(56, 189, 248, 0.28);

  /* Radii */
  --radius-lg: 0.5rem;    /* 8px  - nested elements inside rounded-xl */
  --radius-xl: 0.75rem;   /* 12px - buttons, inputs, standard cards */
  --radius-2xl: 1rem;     /* 16px - major glass panels, dialogs, hero cards */
  --radius-full: 9999px;  /* badges, pills, avatars */

  /* Shadows */
  --shadow-glass: 0 12px 32px -8px rgba(0, 0, 0, 0.55), var(--glass-highlight);
  --shadow-glass-lg: 0 20px 48px -12px rgba(0, 0, 0, 0.70), var(--glass-highlight);
  --shadow-candy: 0 8px 28px -6px rgba(225, 29, 72, 0.35), inset 0 1px 0 rgba(255, 255, 255, 0.22);

  /* Motion */
  --ease-standard: cubic-bezier(0.2, 0.8, 0.2, 1);
  --duration-fast: 150ms;
  --duration-normal: 220ms;
  --duration-slow: 300ms;
}
```

---

## 3. Tailwind CSS Templates

### Option A: Tailwind CSS v4 (`@theme` in global CSS)

```css
@import "tailwindcss";

@theme {
  --font-sans: "Inter", -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
  --font-mono: "Azeret Mono", ui-monospace, SFMono-Regular, monospace;

  --color-canvas: #09090b;
  --color-surface: #111114;
  --color-elevated: #18181c;

  --color-candy-300: #fda4af;
  --color-candy-400: #fb7185;
  --color-candy-500: #f43f5e;
  --color-candy-600: #e11d48;
  --color-candy-700: #be123c;
  --color-candy-800: #9f1239;

  --shadow-glass: 0 12px 32px -8px rgba(0, 0, 0, 0.55), inset 0 1px 0 rgba(255, 255, 255, 0.08);
  --shadow-candy: 0 8px 28px -6px rgba(225, 29, 72, 0.35), inset 0 1px 0 rgba(255, 255, 255, 0.22);
}
```

### Option B: Tailwind CSS v3 (`tailwind.config.ts`)

```ts
import type { Config } from "tailwindcss";

const config: Config = {
  darkMode: "class",
  content: ["./src/**/*.{ts,tsx,js,jsx,html}"],
  theme: {
    extend: {
      fontFamily: {
        sans: ["Inter", "system-ui", "sans-serif"],
        mono: ["Azeret Mono", "ui-monospace", "monospace"],
      },
      colors: {
        canvas: "#09090B",
        surface: "#111114",
        elevated: "#18181C",
        candy: {
          300: "#FDA4AF",
          400: "#FB7185",
          500: "#F43F5E",
          600: "#E11D48",
          700: "#BE123C",
          800: "#9F1239",
        },
      },
      borderRadius: {
        xl: "0.75rem",
        "2xl": "1rem",
      },
      boxShadow: {
        glass:
          "0 12px 32px -8px rgba(0, 0, 0, 0.55), inset 0 1px 0 rgba(255, 255, 255, 0.08)",
        "glass-lg":
          "0 20px 48px -12px rgba(0, 0, 0, 0.70), inset 0 1px 0 rgba(255, 255, 255, 0.08)",
        candy:
          "0 8px 28px -6px rgba(225, 29, 72, 0.35), inset 0 1px 0 rgba(255, 255, 255, 0.22)",
      },
    },
  },
  plugins: [],
};

export default config;
```

---

## 4. Core Glassmorphism & Surface Utility Classes

```css
/* Page backdrop with restrained Candy Red ambient glow */
.app-backdrop {
  background-color: var(--bg-canvas);
  background-image:
    radial-gradient(60% 45% at 15% 0%, rgba(225, 29, 72, 0.14), transparent 70%),
    radial-gradient(50% 40% at 85% 10%, rgba(244, 63, 94, 0.08), transparent 70%);
  color: var(--text-primary);
  font-family: var(--font-sans);
}

/* Neutral Dark Glass Card (rounded-xl / rounded-2xl) */
.glass-panel {
  background: rgba(18, 16, 20, 0.88); /* fallback without backdrop-filter */
  border: 1px solid var(--border-subtle);
  border-radius: var(--radius-2xl);
  box-shadow: var(--shadow-glass);
}

@supports (backdrop-filter: blur(1px)) {
  .glass-panel {
    background: var(--glass-bg);
    backdrop-filter: blur(var(--glass-blur)) saturate(140%);
    -webkit-backdrop-filter: blur(var(--glass-blur)) saturate(140%);
  }
}

/* Candy Red Highlighted Glass Card */
.glass-panel-candy {
  background: linear-gradient(
    145deg,
    rgba(225, 29, 72, 0.16) 0%,
    rgba(20, 16, 20, 0.78) 65%
  );
  border: 1px solid var(--border-candy);
  border-radius: var(--radius-2xl);
  box-shadow: var(--shadow-glass), 0 0 36px -12px var(--candy-glow);
  backdrop-filter: blur(var(--glass-blur)) saturate(150%);
  -webkit-backdrop-filter: blur(var(--glass-blur)) saturate(150%);
}

/* Primary Candy Red CTA */
.btn-candy {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 0.5rem;
  min-height: 2.75rem; /* 44px touch target */
  padding: 0.625rem 1.25rem;
  border-radius: var(--radius-xl);
  background: linear-gradient(135deg, var(--candy-500) 0%, var(--candy-600) 55%, var(--candy-700) 100%);
  color: var(--text-on-candy);
  font-weight: 600;
  font-size: 0.875rem;
  border: 1px solid rgba(255, 255, 255, 0.14);
  box-shadow: var(--shadow-candy);
  transition:
    transform var(--duration-fast) var(--ease-standard),
    filter var(--duration-fast) var(--ease-standard),
    box-shadow var(--duration-fast) var(--ease-standard);
}

.btn-candy:hover:not(:disabled) {
  filter: brightness(1.08);
  transform: translateY(-1px);
}

.btn-candy:active:not(:disabled) {
  transform: scale(0.98);
}

.btn-candy:focus-visible {
  outline: 2px solid var(--candy-400);
  outline-offset: 2px;
}

.btn-candy:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

/* Numeric / Code / Status Styling (Azeret Mono) */
.font-metric {
  font-family: var(--font-mono);
  font-variant-numeric: tabular-nums;
  letter-spacing: -0.02em;
}

.badge-status {
  display: inline-flex;
  align-items: center;
  gap: 0.375rem;
  padding: 0.25rem 0.625rem;
  border-radius: var(--radius-full);
  font-family: var(--font-mono);
  font-size: 0.75rem;
  font-weight: 500;
  line-height: 1;
  letter-spacing: 0.04em;
  text-transform: uppercase;
}

/* Reduced Motion Respect */
@media (prefers-reduced-motion: reduce) {
  *,
  *::before,
  *::after {
    animation-duration: 0.01ms !important;
    animation-iteration-count: 1 !important;
    transition-duration: 0.01ms !important;
    scroll-behavior: auto !important;
  }
}
```

---

## 5. Clean Component Authoring Rules

### Structure & Composition
1. **Single responsibility**: Keep each UI primitive (`Button`, `GlassCard`, `StatusBadge`, `MetricTile`, `EmptyState`) focused on one visual responsibility; compose complex views from primitives rather than monolithic 500-line components.
2. **Predictable variants & class merging**: Expose small, typed variant unions (e.g., `variant?: "primary" | "glass" | "ghost" | "danger"`, `size?: "sm" | "md" | "lg"`) and accept `className` for spacing overrides without breaking core styles.
3. **Semantic HTML first**: Use native `<button type="button">`, `<a href>`, `<table/thead/tbody>`, and `<label htmlFor>` instead of clickable `<div>` elements.
4. **Strict typography discipline**:
   - UI labels, descriptions, headings → `font-sans` (`Inter`).
   - Amounts, percentages, dates/times, IDs, code snippets, status pills → `font-mono tabular-nums` (`Azeret Mono`).

### State-Complete Component Pattern
Structure data-driven components with explicit branches so no edge case is forgotten:

```tsx
// Pattern: Data container with Loading, Error, Empty, and Ready states
if (isLoading) {
  return <GlassSkeletonList count={4} />; // Same geometry as real cards (zero CLS)
}

if (error) {
  return (
    <ErrorState
      title="Không thể tải dữ liệu"
      description={error.message}
      onRetry={refetch}
    />
  );
}

if (!items.length) {
  return (
    <EmptyState
      title="Chưa có dữ liệu"
      description="Bắt đầu bằng cách tạo mục đầu tiên."
      action={<Button variant="primary" onClick={onCreate}>Tạo mới</Button>}
    />
  );
}

return <DataView items={items} />;
```

### Anti-Patterns to Avoid
- **Over-blurring**: Applying `backdrop-blur-2xl` to every small cell inside a 100-row table causes scrolling jank; apply glass blur to the outer container, and use crisp solid/translucent borders for inner rows.
- **Unreadable glass**: Placing light gray text (`#71717A`) over semi-transparent crimson glows where contrast drops below `4.5:1`.
- **Hardcoded magic colors**: Scattering random `#ff1234` or `#222` values instead of using tokens (`--candy-600`, `bg-candy-600`, `border-white/10`).
- **Silent async actions**: Triggering API calls on button click without loading feedback, duplicate-click prevention, or error recovery.
- **Unformatted numbers**: Rendering currency, metrics, or table amounts in proportional `Inter` without `Azeret Mono` + `tabular-nums`.
