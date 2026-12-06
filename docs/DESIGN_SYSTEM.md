# Design system

Mobile-first interface system for QuestionAnswer: design tokens, breakpoints, the component inventory, the thread presentation rules, and the accessibility bar every screen is held to. It is adopted by `GOV-010`; the localization rules it depends on are in [localization](I18N.md), the byte budgets in [performance](PERFORMANCE.md), and the asset gate in [testing](TESTING.md).

The bar is **WCAG 2.2 Level AA**, including the criteria added in 2.2 (focus not obscured, dragging, target size, consistent help, redundant entry, accessible authentication). Automated checks alone never establish conformance; the manual pass at the end of this page is part of the definition of done for every UI task.

## Principles

- **Server-rendered first.** Public pages are complete HTML with a canonical URL before any script runs. JavaScript adds navigation and composer behaviour; it never renders content that should have been in the response (`UI-002`).
- **One token source.** Colour, spacing, type, motion and elevation come from CSS custom properties in one file (`UI-001`). A component never hard-codes a hex value, a pixel gap or a duration.
- **Logical properties only.** Spacing and borders use `padding-inline`, `margin-block`, `border-inline-start`. There are no `-left`/`-right` overrides and no separate RTL stylesheet.
- **No inline styles or scripts.** Both would force `unsafe-inline` into the CSP that `SEC-C-03` requires. Component state is expressed with classes and data attributes.
- **Motion is an enhancement.** Nothing depends on an animation to convey state, and `prefers-reduced-motion` removes it rather than shortening it.

## Design tokens

Tokens are two-tier: **primitives** (`--qa-neutral-500`) are raw values, **semantic** tokens (`--qa-color-text`) are what components use. Only semantic tokens change between themes, so a theme switch cannot alter spacing or type.

### Colour

| Semantic token | Light | Dark | Use |
| --- | --- | --- | --- |
| `--qa-color-bg` | `#ffffff` | `#12171a` | Page background |
| `--qa-color-surface` | `#f7f8f8` | `#1a2024` | Cards, sheets, sticky bars |
| `--qa-color-surface-raised` | `#ffffff` | `#222a2f` | Dialogs and popovers |
| `--qa-color-text` | `#1a1f23` | `#e8ebec` | Body and headings |
| `--qa-color-text-muted` | `#6b7379` | `#a2abb0` | Secondary text, metadata |
| `--qa-color-border` | `#c3c8cd` | `#2c343a` | Dividers, input borders |
| `--qa-color-brand` | `#1f6f6a` | `#4fb3aa` | Primary actions, links |
| `--qa-color-brand-contrast` | `#ffffff` | `#0d1214` | Text on brand |
| `--qa-color-success` | `#1a7f37` | `#4ac26b` | Accepted answers, saved state |
| `--qa-color-warning` | `#9a6700` | `#d4a72c` | Moderation pending |
| `--qa-color-danger` | `#b42318` | `#ff8a80` | Destructive actions, errors |
| `--qa-color-focus` | `#175cd3` | `#7ab0ff` | Focus ring |

Contrast is a constraint, not a taste: body text meets **4.5:1** and large text and non-text indicators meet **3:1** in both themes. The muted value is the tightest pairing and is checked in `UI-008`'s visual regression run.

### Space, type, radius, motion, layers

| Group | Tokens |
| --- | --- |
| Space (4 px base) | `--qa-space-0` 0, `-1` 4 px, `-2` 8 px, `-3` 12 px, `-4` 16 px, `-5` 24 px, `-6` 32 px, `-7` 48 px, `-8` 64 px |
| Type family | `--qa-font-sans` system stack; `--qa-font-mono` system mono stack. No webfont: it costs bytes and delays first render |
| Type size | `--qa-text-xs` 0.75 rem, `-sm` 0.875, `-base` 1, `-lg` 1.125, `-xl` 1.25, `-2xl` 1.5, `-3xl` 1.875 |
| Line height | `--qa-leading-tight` 1.2 (headings), `-normal` 1.5 (body), `-relaxed` 1.65 (long answers) |
| Radius | `--qa-radius-sm` 4 px, `-md` 8 px, `-lg` 12 px, `-pill` 999 px |
| Motion duration | `--qa-motion-fast` 120 ms, `-base` 200 ms, `-slow` 320 ms |
| Motion easing | `--qa-ease-standard` `cubic-bezier(0.2, 0, 0, 1)`, `--qa-ease-exit` `cubic-bezier(0.4, 0, 1, 1)` |
| Layers | `--qa-layer-base` 0, `-sticky` 10, `-dropdown` 100, `-dialog` 1000, `-toast` 2000 |
| Focus | `--qa-focus-width` 2 px, `--qa-focus-offset` 2 px, colour from `--qa-color-focus` |

Under `prefers-reduced-motion: reduce` every duration token collapses to `1ms` and transforms are removed. Under `forced-colors: active` components fall back to system colours and keep a visible `outline` for focus, rather than relying on a background change.

### Breakpoints

| Name | Min width | Layout |
| --- | --- | --- |
| (base) | 0 | Single column, bottom navigation, full-width composer |
| `sm` | 480 px | Two-column cards in feeds, larger thread indent |
| `md` | 768 px | Sidebar becomes persistent, sticky composer, two-pane admin |
| `lg` | 1024 px | Reading measure capped at 68ch, sidebar fixed, third admin pane |
| `xl` | 1280 px | Wider gutters only; the reading measure never grows |

There are no breakpoints between 1280 px and print. A layout must survive **400 % zoom at 320 px** and **200 % text-only zoom** without horizontal scrolling (`1.4.10`, `1.4.4`); that is the real test, not the breakpoint list.

## Component inventory

Each component ships with its states, and a component without a focus and disabled state is incomplete.

| Component | Variants and states |
| --- | --- |
| Button | primary, secondary, ghost, danger; default, hover, focus-visible, active, disabled, busy |
| Link | inline, block, external (with visible indication), visited |
| Input, textarea, select | default, focus, filled, error, disabled, readonly, with hint and error text |
| Combobox | closed, open, filtering, empty, keyboard-navigated, multi-select |
| Checkbox, radio, switch | default, focus, checked, indeterminate, disabled |
| Form | inline validation, error summary with links to fields, success confirmation |
| Card | question, answer, tag, collection, admin |
| Feed list | default, loading skeleton, empty, error, end-of-list |
| Thread node | question, answer, clarification, comment; collapsed, highlighted, accepted, moderated, deleted |
| Toolbar | thread actions (vote, reply, share, cite, flag, moderate) |
| Tabs | horizontal, scrollable on mobile, keyboard arrow navigation |
| Dialog | modal, confirmation, destructive confirmation, focus-trapped |
| Bottom sheet | mobile dialog variant, drag handle, dismissible with Escape |
| Toast and inline status | polite and assertive live regions, dismissible |
| Pagination | keyset "load more", numbered fallback in admin |
| Breadcrumb and pagination trail | current item, separators hidden from assistive tech |
| Navigation | bottom bar, sidebar, mobile drawer, language switcher |
| Search field and results | empty, no results, query highlighted, scope indicator |
| Table | admin lists, sortable headers, row actions, responsive to cards |
| Badge and status chip | status, verification, moderation state |
| Avatar and author line | with role badge and verification mark |
| Empty state and error page | 404, 410, 403, 500, offline |
| Markdown/block renderer | headings, lists, code, blockquote, callout, citation, table |
| PWA install prompt | available, dismissed, installed |

The inventory is the contract between `UI-001`…`UI-008` and admin tasks; adding a component means adding its states and its checklist rows here first.

## Thread presentation

The question → answer → clarification → reply chain is the product's core surface, and it is where accessibility is most often lost.

- **Indentation step.** `--qa-thread-indent` is 16 px at base and 24 px from `sm`. It is applied as `padding-inline-start`, so it mirrors in RTL without a second rule.
- **Visible cap.** Indentation is drawn for at most **three levels**. A node at depth 3 or deeper renders at the capped indent with a `data-depth` attribute and a "Continue thread" affordance that opens the branch as its own view. The data keeps its true depth — only the drawing is capped — so the tree, permalinks and JSON-LD stay correct.
- **Collapse.** Any node with children has a toggle with `aria-expanded` and `aria-controls`, and the collapsed state announces the number of hidden replies ("3 replies hidden"). Collapsing must not move focus and must not jump the scroll position.
- **Permalinks.** Every node has a stable anchor. Following one moves focus to that node's heading (`tabindex="-1"`), not merely the scroll position.
- **Keyboard.** `Enter`/`Space` toggles a node; the toggle is a real button; replies are reachable in DOM order; no keyboard trap and no dependence on arrow keys.
- **Overflow.** A thread may never cause horizontal scrolling at 320 px. Long unbroken strings (URLs, emails, code) wrap with `overflow-wrap: anywhere`, and the capped indent is what keeps deep threads inside the viewport.
- **Moderated and deleted nodes** keep their position with an explicit placeholder, so a thread's shape is not silently rewritten.

## Localization and direction

Direction is a property of the locale, set once on the document root (`dir="rtl"` for a right-to-left locale). Layout uses logical properties, so no component needs a mirrored variant.

- User-authored content carries `dir="auto"`, so a Hebrew answer inside an English page renders correctly without changing the page direction.
- Code, numbers and URLs stay left-to-right with `dir="ltr"` on those elements.
- Directional icons (back, next, expand) swap by `[dir="rtl"]` selector; non-directional icons do not.
- Bidi control characters are stripped from user input and imports before storage (`SEC-C-07`), so a name cannot be made to render as something else in an administrator's session.
- Every layout survives **40 % string expansion** without truncation; the language switcher preserves the current route and query.

## WCAG 2.2 AA checklist

Automated tooling (axe) covers part of this table and the manual pass covers the rest. A row is satisfied only when the cited evidence exists.

| Criterion | How it is met | Check |
| --- | --- | --- |
| 1.3.1 Info and relationships | Semantic landmarks, heading levels, real tables, `fieldset`/`legend` | Automated + manual |
| 1.4.3 Contrast (minimum) | Token contrast pairs meet 4.5:1 / 3:1 in both themes | Automated + manual |
| 1.4.4 Resize text | 200 % text-only zoom without loss | Manual |
| 1.4.10 Reflow | No horizontal scroll at 320 px equivalent, 400 % zoom | Manual |
| 1.4.11 Non-text contrast | Input borders, focus rings, icons ≥ 3:1 | Automated + manual |
| 1.4.12 Text spacing | User overrides of line height, letter and word spacing do not clip | Manual |
| 2.1.1 Keyboard | Every action reachable by keyboard | Manual |
| 2.1.2 No keyboard trap | Dialogs trap deliberately and release on close/Escape | Manual |
| 2.2.2 Pause, stop, hide | No auto-advancing content; motion is decorative and reduced on request | Manual |
| 2.3.1 Three flashes | No flashing content is authored; social cards are static | Manual |
| 2.4.3 Focus order | DOM order matches visual order; thread toggles in place | Manual |
| 2.4.4 Link purpose | Links name their destination; "read more" carries context | Manual |
| 2.4.6 Headings and labels | Every form field has a persistent visible label | Automated |
| 2.4.7 Focus visible | A 2 px ring with 2 px offset on every focusable element | Automated + manual |
| **2.4.11 Focus not obscured (Minimum)** | Sticky header and composer never cover a focused element; `scroll-padding-block` set | Manual |
| **2.5.7 Dragging movements** | The bottom sheet and any drag interaction have a non-drag alternative (buttons) | Manual |
| **2.5.8 Target size (Minimum)** | Every target ≥ 24×24 px; primary actions ≥ 44×44 px on touch | Automated + manual |
| 3.1.1 Language of page | `lang` on the root, from the locale | Automated |
| 3.1.2 Language of parts | `dir="auto"` and `lang` on quoted foreign content | Manual |
| 3.2.3 Consistent navigation | The same navigation in the same order across pages | Manual |
| 3.2.4 Consistent identification | The same action is named the same way everywhere | Manual |
| **3.2.6 Consistent help** | Help and contact links appear in the same place on every page | Manual |
| 3.3.1 Error identification | Errors name the field and the problem in text, not colour alone | Automated + manual |
| 3.3.2 Labels or instructions | Required fields and formats stated before submission | Manual |
| 3.3.3 Error suggestion | Correction is suggested where the fix is known | Manual |
| **3.3.7 Redundant entry** | The composer and checkout-style flows do not re-ask information already given | Manual |
| **3.3.8 Accessible authentication (Minimum)** | Sign-in allows passkeys and password managers; no cognitive test; paste is not blocked | Manual |
| 4.1.2 Name, role, value | Real elements, or ARIA only where HTML cannot express it | Automated + manual |
| 4.1.3 Status messages | Toasts and live validation use `role="status"` / `aria-live`, not focus stealing | Manual |

### Manual pass, required for every UI task

1. **Keyboard only.** Reach and operate every control, including thread collapse, dialog open/close, language switch and search, without a pointer.
2. **Screen reader.** One pass with NVDA on Windows and one with VoiceOver on macOS/iOS: heading outline, thread structure, form errors announced, dialog boundaries announced.
3. **Zoom.** 200 % text-only and 400 % page zoom at 320 px width, on a question page, a thread with depth 6, and an admin table.
4. **Forced colors.** Windows high-contrast mode keeps focus visible and does not lose state indicators.
5. **Reduced motion.** With the OS preference set, no transition or transform remains.
6. **RTL.** A right-to-left locale renders with correct indentation, mirrored icons and unchanged reading order.
7. **Forms.** Submit empty and invalid, confirm the error summary links to fields and that the first invalid field receives focus.
8. **Thread mechanics.** Collapse and expand preserve focus and scroll; a permalink moves focus to the target node.

## Budgets

The system is constrained by the shared-hosting byte budget in [performance](PERFORMANCE.md): compressed initial CSS ≤ 20 KB, initial JS ≤ 30 KB, and no mandatory third-party request. Consequences that are design decisions, not implementation details:

- No webfont, no icon font: a single self-hosted SVG sprite with `currentColor` fills.
- Tokens are custom properties in one stylesheet; theme switching swaps token values on the root element rather than loading a second file.
- Icons are inline SVG from the sprite, never base64 images, so they inherit colour and scale with text.
- Images are lazy with explicit `width`/`height` to protect CLS, and social cards are generated server-side (`SEO-004`), not in the browser.

Values in this document are the starting point; `UI-001` implements them and `UI-008` may tune individual values against the visual-regression and budget gates, provided the contrast and target-size constraints above are not relaxed.
