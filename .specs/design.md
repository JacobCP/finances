# Finances: design direction

The look for the whole app, settled with Jacob on 10–11 December 2026 by
AGENTS.md's design steps. The reference mockup is the main screen
(`/dashboard`):

- `.specs/design/overview.html` is the static mockup, with light and dark mode
  from `prefers-color-scheme`. It loads Geist from `node_modules`, so run
  `npm i @fontsource/geist-sans @fontsource/geist-mono` before opening it.
- `.specs/design/overview-{light,dark}-{1440,375}.png` are the shots it was
  judged on.

The figures in it are sample data shaped like Jacob's envelopes, not his
balances.

## Brief

- **Who:** Jacob alone, almost always on a desktop. The phone is for a glance
  at balances.
- **What he comes away with:** whether each currency is balanced, what needs
  him, and what each envelope holds, in that order. He should get there
  without reading anything twice.
- **Priority:** fast entry and review. Airtable was dropped because entry was
  slow.
- **How it sounds:** calm and exact. Plain words, English, his own terms
  (ma'aser, envelope names) as he writes them.
- **Light and dark:** both, following the device setting.

## Direction: Instrument

Keyboard-first and quiet, in the manner of Linear and Raycast. The one loud
thing on every screen is the command bar, where an entry is typed as a line:
`84.20 Kroger Month Money`. Everything else is restrained: one sans, one
mono for figures, hairline rules, colour only for state.

Three directions were mocked and critiqued: Ledger (newspaper data pages),
Two pockets (colour-led, one colour per currency) and Instrument. Jacob picked
Instrument because entry speed is his priority. Ideas kept from the
references:

- **Linear and Raycast:** the command bar, single-key shortcuts shown as
  keycaps, a quiet sidebar with icons.
- **Actual Budget:** account balances always visible in a rail, and figures
  right-aligned in a dense grid.
- **Mercury:** the balance answer as the focal point of its card.

Refinement ran three `/critique` rounds. The third said it holds up beside
Linear and Mercury as the base to build on. Each round's fixes are in the
mockup.

## Tokens

These go into `resources/css/tokens.css` under the names it already uses, so
Flux and Tailwind pick them up unchanged. Light is `:root` and dark is `.dark`.

| Token | Light | Dark | Use |
|---|---|---|---|
| `--paper` | `#f6f7f8` | `#12171b` | page background |
| `--surface` | `#ffffff` | `#182025` | panels, tables, the accounts rail |
| `--surface-2` | `#eceff2` | `#222b31` | active nav item, hover row, total row |
| `--rule` | `#e2e6e9` | `#2a343b` | every border |
| `--rule-strong` | `#c9d0d5` | `#3a464e` | keycap borders, the line above totals |
| `--ink` | `#161b1f` | `#e6ebee` | primary text and figures |
| `--slate` | `#48535a` | `#b0bac0` | secondary text, labels, column heads |
| `--slate-soft` | `#66727a` | `#8f9ba3` | currency suffixes, empty cells (–), counts |
| `--signal` | `#2f5fd0` | `#8fb8ff` | the command bar's border, focus, primary buttons |
| `--signal-hover` | `#2550b4` | `#a9c8ff` | |
| `--signal-wash` | `#e8eefc` | `#1e2c3d` | focus ring around the command bar, selected row |
| `--on-signal` | `#ffffff` | `#0e1620` | text on signal |
| `--ok` | `#1d7a4e` | `#7fcfa4` | Balanced |
| `--ok-wash` | `#e4f3ea` | `#173026` | |
| `--flag` | `#8a5a00` | `#e8b860` | needs attention: to place, waiting for review, counts in nav |
| `--flag-wash` | `#fbf1dc` | `#2e2615` | |
| `--alert` | `#b3261e` | `#f2806f` | negative amounts, errors |
| `--alert-wash` | `#fdeceb` | `#331a17` | |

- **Shape:** `--radius-sm` is 6px (buttons, keycaps, nav items) and
  `--radius-md` is 8px (panels, cards, tables).
- **Shadows:** none on the page. `--shadow-overlay` is only for the command
  palette, menus and modals.

## Type

- **Families:** `--type-display` and `--type-body` are both Geist Sans.
  `--type-code` is Geist Mono. Both come from `@fontsource/geist-sans` and
  `@fontsource/geist-mono`, imported in `fonts.css`. Weights: sans 400, 500
  and 600; mono 400 and 500.
- **Where mono goes:** every money figure in tables, lists and the accounts
  rail, plus dates in lists, keycaps and the example in the command bar.
  Mono figures are the concept's identity. The big status line in a balance
  card is the exception: it uses sans with `tabular-nums`, so "Balanced" and
  "1,156.18 to place" match.
- **Scale:**
  - 22px/500 for the status line
  - 15px/600 for section headings, with the count next to them in 13px
    `--slate-soft`
  - 14px for body and row labels
  - 13px mono for figures
  - 12px for sub-lines, column heads and currency suffixes
  - Nothing smaller than 11px, which is for keycaps only.
- **Weights:** Bold is never used. 500 marks the active item and totals, and
  600 marks headings.

## Layout

- **Desktop:** three columns.
  - Sidebar nav, 216px, with icon and label. Counts sit at the right in
    `--flag` mono.
  - Main, up to 1000px.
  - Accounts rail, 304px on `--surface`.
- **Spacing steps:** 4, 8, 12, 16, 24 and 32px. Sections are 32px apart;
  rows pad 8–10px vertically and 14px horizontally.
- **Phone (≤760px):** one column.
  - The nav becomes a top strip: Overview, Review and **More**.
  - Key hints are hidden. List rows show a chevron instead of a keycap.
  - Tables keep the name and the two Cash columns. Assets and Loans move to
    the envelope's own page, and a one-line note says so.
  - The accounts rail drops below the main content.

## Components

- **Command bar:** the first thing in main, always. It has a 1px `--signal`
  border, and the `--signal-wash` ring appears only on focus. `/` focuses it
  from anywhere. Placeholder: "Type an entry or a command, e.g. 84.20 Kroger
  Month Money" (on phone just the example). Below it is one row of key hints:
  N New entry, M Move between envelopes, X Exchange currency, I Import a file,
  R Review.
- **Keycaps:** 11px mono in `--ink` on `--surface`, with a 1px
  `--rule-strong` border. A key always means the same command everywhere. On
  a row it runs that command pre-filled for the row (R on the review row
  opens Review; M on an overspent envelope opens Move with it filled in).
- **Balance cards:** one per currency, side by side.
  - Label: "Canadian dollars" / "US dollars".
  - Status line: "✓ Balanced" in `--ok`, or "1,156.18 to place" in `--flag`.
  - Below it in mono: "Envelopes" and "Accounts" with both totals.
  - An unbalanced card gets a `--flag` border and a 3px inset left edge. It
    carries no button. The Needs-you row is where the action lives.
- **Needs you:** a single panel of rows, each with a title, a one-line reason
  in `--slate`, an amount and a keycap. A row exists only while something is
  owed: transactions to place, ma'aser still to take, overspent envelopes, and
  to-dos due this week. Amounts are coloured only by state: `--flag` for an
  imbalance, `--alert` for negative, plain otherwise. When nothing is owed the
  section says "Nothing needs you."
- **Tables:** these are the envelopes, transactions and the review list.
  - Hairline rows and a 12px `--slate` header.
  - Figures right-aligned in mono, with an empty value shown as "–" in
    `--slate-soft`.
  - The total row is on `--surface-2` with a `--rule-strong` line above.
  - Every currency is named: in the column head when the column holds one
    currency, after the figure when it doesn't.
  - Loans read "lent 15,000.00 CAD" or "owed 186,400.00 USD", with the word
    in 12px sans. A loan is never red: red means something is wrong.
- **Accounts rail:**
  - Grouped by entity (Personal, each business, Charity).
  - Each row has the name, a sub-line where useful ("Counted Dec 2" for cash),
    and the balance with its currency.
  - At the foot are totals per currency on `--surface-2`, then "Bank feeds
    synced 12 min ago".
- **Entities:** shown as a small `--slate` tag after the name ("Business"),
  under it on phone.

## State and colour

Colour is never the only signal:

- Balanced has a check and the word.
- An imbalance says "to place" and the amount.
- A negative amount has a minus sign as well as red.
- Counts are numbers.

`--signal` blue is for the command bar, focus and the primary action only,
never for a status.

## Words

Write to Jacob, about his money, in his terms. Say what to do next ("Move
money in, or leave it negative"). Never explain how the app works inside. Use
the same name for an action everywhere: the R key, the Review nav item and
the review row all say Review.

## Open, Jacob's call

- **Figures in mono or in sans with tabular digits:** mono is the concept as
  picked. One critique round preferred sans. It is a one-line change in
  `tokens.css` either way.
