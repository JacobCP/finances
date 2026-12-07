# Finances: design

Status: **draft for review.** Nothing below is built yet. Section 9 lists the
decisions that are Jacob's to make before code goes in; everything else is a
recommendation he can overrule.

## 1. What this is

A private web app, one user, that is the book of record for the personal and
charity finances, mirrors the business books from QuickBooks Online, tracks
investments and properties, and adds a planning layer of envelopes on top.

It answers three different questions about the same money:

| View | Question | Where it lives |
| --- | --- | --- |
| Legal | What does each entity own, owe, earn and spend? | One double-entry ledger per legal entity |
| Accountant | What do I hand the bookkeeper at year end? | Reports and exports read from those ledgers |
| Planning | What is this money *for*? | Envelopes, a separate layer that never changes the ledgers |

The rule that holds the design together: **the ledgers are the facts, the
envelopes are intentions.** A planning change never writes to a ledger, and a
ledger line can carry a different meaning in each layer.

### Not in scope (for now)

- Writing back to QuickBooks. Business books stay in QBO; this app reads them.
- Tax filing, payroll, invoicing, bill pay. Exports go to the people who do those.
- Moving real money. Nothing here initiates a payment.
- Multiple users. One account; an accountant gets exports, not a login. (A
  read-only accountant login is easy to add later if wanted.)

## 2. Stack

Stay on what this repository already is, a Laravel starter:

- **Laravel 12, PHP 8.3+**, Livewire/Volt and Flux for the app UI. Livewire fits
  a dashboard of tables, filters and forms with little JavaScript.
- **Filament** for the admin side: chart of accounts, entities, import
  mappings, categorisation rules. These are CRUD screens, which is what
  Filament is for.
- **PostgreSQL** in every environment, including development. The ledger relies
  on things SQLite does not do well: deferred constraint triggers that check an
  entry balances at commit, `numeric` with exact precision, `jsonb` for raw
  feed payloads, and partial unique indexes for de-duplication. The starter runs
  SQLite locally; this app should not.
- **Queues** (database driver is enough at this size) for every feed sync,
  import and QBO pull, following the starter's `SendMessage` job pattern.
- **Charts**: a small JS chart library inside Livewire views (decided at the
  dashboard step, not now).
- **Money**: `brick/money` and `brick/math` in PHP. No floats anywhere money or
  quantities are touched.

Why not something else: a separate SPA plus API doubles the surface to secure
for no gain to one user; an existing accounting engine (Firefly III, GnuCash,
Beancount) was ruled out by the brief; the envelope layer and cross-entity view
are the parts no off-the-shelf tool does, and they are where the effort should go.

The starter's example domain (`Message`, SMS via Twilio) gets removed in the
first code PR. Email stays, for alerts such as "a feed has needed re-login for 3 days".

## 3. Data model

### 3.1 Entities

```
entities
  id, name, kind (personal | business | charity | holding)
  functional_currency (CAD | USD)   -- the currency its books balance in
  fiscal_year_end (month, day)
  books_source (native | qbo)        -- qbo = read-only mirror
  qbo_realm_id (nullable)
  lock_date (nullable)               -- no posting on or before this date
```

"Personal" is one entity (or one per person, if a spouse's finances are ever
tracked separately). Each business name that is its own legal company is its
own entity; trade names under one company are a **dimension** on that
company's books, not separate entities. The charity is its own entity.

Properties are handled in 3.6.

### 3.2 Ledger (per entity)

Classic double-entry, one chart of accounts per entity.

```
ledger_accounts
  id, entity_id, parent_id, code, name
  type (asset | liability | equity | income | expense)
  currency                       -- CAD, USD; a USD bank account is a USD account
  is_cash (bool)                 -- counts as spendable money for planning
  financial_account_id (nullable) -- the real bank/card/brokerage it represents
  archived_at

journal_entries
  id, entity_id, date, memo
  source (manual | feed | import | qbo | fx_reval | system)
  status (draft | posted)
  reverses_entry_id (nullable)
  transfer_group_id (nullable)   -- links the halves of an inter-entity move
  posted_at, created_at

journal_lines
  id, journal_entry_id, ledger_account_id
  amount            numeric(20,0)   -- minor units in the line's own currency, signed (debit +)
  currency          char(3)
  functional_amount numeric(20,0)   -- same, in the entity's functional currency
  fx_rate           numeric(20,10)  -- functional / own; 1 when same currency
  memo
  dimensions        -- trade name, property, charity fund, project (see 3.5)
```

Invariants, enforced in the database on Postgres and again in the one service
class that posts entries:

1. A posted entry's `functional_amount` lines sum to zero.
2. A line's currency equals its account's currency.
3. Posted entries are immutable. Corrections are reversing entries; drafts are editable.
4. Nothing posts on or before the entity's `lock_date`.
5. An entity with `books_source = qbo` accepts only `source = qbo` entries.

Money is stored as integer minor units in `numeric(20,0)`, never floats.

### 3.3 Multi-currency

- Each entity has one functional currency. For a Canadian resident the
  personal books are CAD; a Canadian company's books are CAD; any US entity
  would be USD.
- A USD account inside CAD books is a USD ledger account. Each line keeps both
  the USD amount and the CAD amount at that day's rate.
- **Rates: Bank of Canada daily rates** (the free Valet API), fetched nightly
  and stored in `fx_rates (date, base, quote, rate, source)`. Weekends and
  holidays use the last published rate. A manual rate can override for a
  specific transaction (the rate the bank actually gave).
- **Revaluation:** at each month end, a system entry restates foreign-currency
  balance-sheet accounts at the closing rate, posting the difference to
  *Unrealised FX gain/loss*. Realised FX on conversions falls out naturally:
  a CAD→USD transfer is one entry with a CAD line, a USD line, and the gap
  booked to *FX gain/loss*.
- Every report can show native amounts, functional amounts, or both.

### 3.4 Between entities

Money moving from the business to personal, or personal to the charity, is two
entries in two books, joined by `transfer_group_id`: the company books a
dividend, shareholder loan or reimbursement; the person books the receipt. The
app proposes the matching side when it sees the same amount leave one entity's
account and land in another's within a few days, and the user picks the
legal meaning. It never guesses the meaning silently, because that is a tax
question.

### 3.5 Dimensions

Some splits cut across accounts rather than being accounts: which trade name a
sale belongs to, which property an expense is for, which restricted fund a
charity donation goes to. These are a small `dimensions` / `dimension_values`
table attached to journal lines, so the chart of accounts stays short and any
report can filter or group by them.

### 3.6 Properties

```
properties
  id, name, address, owner_entity_id, ownership_share
  acquired_on, acquisition_cost, disposed_on
property_valuations (property_id, date, value, currency, basis: appraisal | assessment | estimate)
```

The property's cost and mortgage are ordinary ledger accounts in its owner's
books; rents and expenses are tagged with the property dimension, so a per-property
income statement is a filter. Market value is kept outside the ledger (it is not
a transaction) and shown on the net-worth view.

How the properties are held (personally, in a company, jointly, rented out or
lived in) changes which books they sit in: see open questions.

### 3.7 Raw feed data

What arrives from a bank feed or a file is **not** a journal entry. It lands
first in:

```
financial_accounts
  id, entity_id, institution, name, mask (last 4), currency, kind
  connection_id (nullable), external_account_id

bank_transactions
  id, financial_account_id, external_id (nullable)
  posted_on, amount, currency, description, payee, raw jsonb
  fingerprint  -- for de-duplication, see 4.4
  status (new | matched | ignored)
  journal_line_id (nullable)
```

A review screen turns new rows into journal entries, helped by rules ("Hydro
One → Utilities, Property: 12 Main St"). This keeps the books clean: a feed can
be re-pulled, corrected or de-duplicated without touching what is posted.

### 3.8 Envelopes (planning layer)

Envelopes sit above all entities and all currencies.

```
envelopes
  id, parent_id, name, kind (goal | source | spending | unassigned), archived_at
  target_amount, target_currency, target_date  (all nullable)

envelope_postings
  id, envelope_id, date, amount numeric(20,0), currency
  kind (allocation | transfer | inflow | outflow | adjustment)
  group_id          -- the two sides of a transfer share one
  journal_line_id   -- nullable: the real transaction this posting interprets
  memo
```

How it behaves:

- **An envelope holds amounts per currency.** "Project X: 2,000 USD and
  1,000 CAD" is two balances, not one converted number. A CAD-equivalent total
  is shown beside it, clearly labelled as converted at today's rate.
- **Transfers** between envelopes are two postings with one `group_id`, equal
  and opposite per currency. Converting inside the plan (move 1,000 CAD of
  "Project X" into USD) is allowed and records the rate used.
- **Real transactions get a planning meaning separately.** A journal line can
  have zero, one or several envelope postings, with their own amounts. A
  20,000 CAD dividend from the company is "Dividend income" legally and "+15,000
  Project X, +5,000 Tax reserve" in the plan. A ledger line with no envelope
  posting falls into *Unassigned*.
- **Money is where it is; envelopes say what it is for.** The plan does not
  pin an envelope to an account. The reconciling check, per currency:
  `Σ cash balances in planning-included accounts = Σ envelope balances`, where
  *Unassigned* absorbs the difference. The dashboard shows Unassigned
  prominently: a negative Unassigned means more is promised than exists.
- Which accounts count is a setting per account (`is_cash` plus an include
  flag), so business cash can be planned for even though it is in another
  legal entity, and a brokerage can be left out.
- "From a certain source" is a `source` envelope kind or a tag on inflow
  postings, so a report can answer "what did the money from X end up funding?"

### 3.9 Investments

```
securities         id, symbol, exchange, name, currency, kind (equity | etf | fund | bond | private | cash)
holdings_lots      id, financial_account_id, security_id, acquired_on, quantity numeric(28,10), cost
investment_txns    id, financial_account_id, security_id, date, kind
                   (buy | sell | dividend | interest | fee | split | transfer_in | transfer_out
                    | capital_call | distribution | return_of_capital)
                   quantity, price, amount, currency, journal_entry_id
prices             security_id, date, close, currency, source
valuations         security_id or financial_account_id, date, value, currency  -- private marks
```

- **Public holdings**: positions and transactions come from the aggregator
  where it supports the institution, else from broker CSV exports. Prices from
  a market data API nightly.
- **Private investments**: entered by hand: commitment, capital calls,
  distributions, and periodic marks from statements.
- **Performance**:
  - **TWR** (time-weighted) for public accounts, daily where daily values exist,
    Modified Dietz by month otherwise. This measures the investments,
    independent of when money was added.
  - **IRR / XIRR** (money-weighted) for private investments and for any account
    on request, plus **TVPI, DPI, RVPI** for private funds.
  - Shown in native currency and in CAD, since a USD fund can do well in USD
    and badly in CAD.
- **Adjusted cost base** for non-registered Canadian accounts, pooled across
  accounts holding the same security as Canadian tax rules require, so capital
  gains can be handed to the accountant. Registered accounts (RRSP, TFSA, etc.)
  are flagged and excluded. The exact rules get checked with the accountant
  before the report is trusted.

### 3.10 Charity

A `charity` entity with its own books, plus:

- A **fund** dimension: unrestricted vs each restricted fund, so restricted
  money is visible and reports can show fund balances.
- A donations register (donor, date, amount, receipt number, receipt issued),
  feeding receipt tracking and a year-end donor summary.
- A mapping from its chart of accounts to the lines of the annual information
  return, to be set up with the charity's accountant.

## 4. Ingestion

### 4.1 Bank and card feeds: what is out there

Canada has no working open-banking regime yet. The consumer-driven banking
regulations were published in draft in June 2026, and implementation is
targeted within a year of the final rules, so for now every Canadian feed is
screen-scraping or a bank-specific deal, and breaks when banks change their
login or MFA flows. US coverage is much better.

| Option | Canada | US | Investments | Cost for one person | Catch |
| --- | --- | --- | --- | --- | --- |
| **Plaid** | Big 5 banks, Desjardins, Tangerine, Wealthsimple and many more; reliability uneven (RBC and TD had outages in 2025) | Excellent | Yes (holdings + transactions) | Trial plan: 10 live connections free; then pay-as-you-go, no minimum, per-connection monthly fees | Needs a developer account and production approval; terms are written for companies |
| **SimpleFIN Bridge** | Unclear; reportedly built on MX, which has some Canadian coverage | Good | Balances + transactions, little holdings detail | 15 USD a year, up to 25 institutions | Hobbyist service, no SLA; one daily refresh |
| **Flinks** | The strongest Canadian coverage, including credit unions | Limited | Some | Sales-led, priced for businesses | Unlikely to sell to one person |
| **Wealthica API** | Canadian brokerages (Questrade, Wealthsimple, RBC DI, InvestorLine…) | No | Strong | Sales-led | Same; but the consumer Wealthica app can export |
| **MX / Finicity / Yodlee** | Partial | Good | Yes | Enterprise contracts | Not sold to individuals |
| **Files only** | Every bank | Every bank | Broker CSVs | Free | Manual, monthly |

Sources: [Plaid pricing](https://plaid.com/pricing),
[Plaid free use](https://support.plaid.com/hc/en-us/articles/16194695660311-Can-I-use-Plaid-for-free),
[SimpleFIN Bridge](https://beta-bridge.simplefin.org/),
[Flinks pricing](https://flinks.com/pricing/),
[Wealthica developers](https://wealthica.com/developers/),
[Monarch's Canadian connection statuses](https://help.monarch.com/hc/en-us/articles/21805499595156),
[PocketSmith on Canadian feeds](https://www.pocketsmith.com/blog/canada-sorry-the-connection-just-isnt-there-anymore),
[DLA Piper on the draft regulations](https://www.dlapiper.com/en/insights/publications/2026/08/preparing-for-open-banking-key-takeaways-from-canadas-draft-consumer-driven-banking-regulations).
Prices checked December 2026.

**Recommendation:** Plaid as the main feed for both countries, starting on its
free trial (a connection is one bank login, so 10 covers more than 10
accounts), with file import built first and kept as a first-class path, not a
fallback. Add SimpleFIN later only for any US institution Plaid handles badly.
Revisit when Canadian open banking goes live. See decision D2.

### 4.2 Connector design

Every source implements one interface (`fetchAccounts`, `fetchTransactions(since)`,
`fetchHoldings`), so adding or swapping a provider is one class. Each sync is a
queued job, writes only to `bank_transactions` / investment staging, records
its outcome per connection, and surfaces "needs re-login" on the dashboard
instead of failing silently.

### 4.3 File import

CSV, OFX and QFX. OFX/QFX are parsed directly (they carry a transaction ID,
`FITID`, that makes de-duplication exact). CSV needs a mapping per bank
(columns, date format, sign convention, which column is amount vs
debit/credit), saved once per financial account and reused.

### 4.4 De-duplication

- With an external ID (feed or OFX `FITID`): unique on `(financial_account_id, external_id)`.
- Without (most CSVs): a fingerprint of account, date, amount and normalised
  description, plus an occurrence counter for genuinely identical transactions
  on the same day.
- Overlap between a feed and a file (pending vs posted dates differ by a day or
  two): matched on account, amount and a ±3-day window, and shown for
  confirmation rather than merged silently.

### 4.5 QuickBooks Online (read-only)

- One QBO connection per business entity (each QBO company is its own realm),
  OAuth 2.0 with the `com.intuit.quickbooks.accounting` scope; the app never
  calls a write endpoint.
- Pull the chart of accounts, then transactions via Intuit's Change Data Capture
  endpoint for incremental syncs, with a periodic full General Ledger report
  pull to reconcile. Mirrored into that entity's ledger with `source = qbo`,
  so consolidated net worth and envelopes see business cash without retyping it.
- Cost: Intuit's free Builder tier allows 500,000 read calls a month; a
  nightly sync of a few companies uses a tiny fraction of that.
- Production keys require Intuit's app review even for a private app; budget a
  few weeks for it, and develop against the sandbox meanwhile.

Business bank accounts: see decision D3.

## 5. Reports and exports

Per entity, any date range, in functional currency (native amounts on request):

- Trial balance, balance sheet, income statement, general ledger detail
- Bank reconciliation status per account
- Per-dimension statements (per property, per trade name, per charity fund)
- Investment: holdings, realised gains with ACB, income (dividends, interest,
  foreign income), performance
- Charity: fund balances, donations and receipts
- Consolidated net worth across entities (clearly labelled as a personal view,
  not a legal consolidation)
- Planning: envelope balances, history, and the Unassigned check

Exports: CSV and XLSX for every report, plus a year-end package per entity (GL
detail, TB, statements, supporting attachment list) for the accountant. Closing
a year sets the entity's `lock_date`.

## 6. Security

Single user, very sensitive data, low traffic: the aim is a small attack
surface more than clever defences.

- **Authentication:** registration disabled after the first account. Passkeys
  (WebAuthn) as the main login, TOTP as backup, recovery codes printed and
  stored offline. Sessions short (re-auth after 12 hours idle, re-confirm before
  exporting or changing connections). Login rate limiting and an email on every
  new-device login.
- **Network:** HTTPS only, HSTS, strict CSP. If the host allows, restrict the
  admin panel or the whole app to known IPs or a private network (decision D1).
- **Encryption at rest:** the host's disk and database encryption, plus
  application-level encryption (Laravel encrypted casts) for the most sensitive
  fields: aggregator access tokens, QBO refresh tokens, full account numbers,
  SINs/tax IDs if ever stored. A database dump alone then does not unlock the
  bank connections. The app key lives only in the host's secret store.
- **Secrets:** nothing in the repo; `.env.example` lists names only. Aggregator
  and Intuit credentials in the host's secret manager; separate keys for
  sandbox and production.
- **Backups:** the host's automated daily database backups, plus a nightly
  `pg_dump`, encrypted with a public key whose private half is kept offline,
  pushed to storage at a different provider. A restore is rehearsed once at
  setup and then periodically; an untested backup is not a backup.
- **Audit:** every posting, reversal, rule change, connection change, export and
  login is logged with time and IP, append-only.
- **Dependencies:** Dependabot and `composer audit` in CI.
- **Least data:** store what the reports need; no card numbers beyond the last 4,
  no bank passwords ever (the aggregator holds those).

## 7. Build order

Each step is its own PR, shippable on its own.

1. **Foundation:** switch to Postgres, remove the example domain, lock
   registration, passkeys + TOTP, audit log, deploy to the chosen host with backups.
2. **Ledger core:** entities, chart of accounts (with starter templates per
   entity kind), journal entries with the invariants above, FX rates, manual
   entry screen, trial balance.
3. **File import:** OFX/QFX/CSV, de-duplication, review queue, rules.
4. **Reports v1:** balance sheet, income statement, GL, CSV/XLSX export, lock dates.
5. **Envelopes:** envelopes, allocations, transfers, tagging transactions,
   Unassigned check, planning dashboard.
6. **Bank feeds:** the chosen aggregator behind the connector interface.
7. **QBO mirror:** OAuth, CDC sync, mirrored business books.
8. **Investments:** securities, holdings, prices, TWR/IRR, ACB.
9. **Properties and charity** specifics.
10. **Dashboard polish** and the year-end packages.

Personal books become useful at step 4 with file imports alone; feeds and QBO
make them less work, not possible.

## 8. Testing

Every ledger invariant gets a test that tries to break it (unbalanced entry,
posting after lock date, writing to a QBO-mirrored entity). Performance maths
(TWR, XIRR, ACB) is tested against worked examples checked by hand. Importers
are tested with real-shaped sample files, anonymised, committed under
`tests/fixtures`.

## 9. Decisions for Jacob

- **D1 Hosting.** Laravel Cloud (managed, about 5 USD a month plus database,
  least upkeep, publicly reachable so security rests on login) vs a small
  Canadian VPS reachable only over a private network such as Tailscale (most
  private, but OS patching and backups are yours) vs a computer at home (data
  never leaves, but uptime and backups are entirely on you).
  *Recommended: Laravel Cloud*, unless keeping the app off the public internet
  matters more than upkeep.
- **D2 Bank feeds.** Plaid trial plus file import (recommended) vs SimpleFIN
  plus file import (cheapest, weaker in Canada) vs file import only for now.
- **D3 Business bank data.** Take business bank activity only from QBO
  (recommended: one source, already categorised by the bookkeeper) vs also
  connect business accounts directly (fresher, but two sources to reconcile).

### Open questions (answers shape the model, not the stack)

1. How are the properties held: personally, in a company, jointly? Rented out,
   lived in, or both?
2. Are the "different business names" separate companies, or trade names of
   one company? Is any of them a US entity?
3. Is there any US tax filing (for example as a US citizen or for US
   property), which would need USD-denominated reports of personal activity?
4. Which institutions, roughly? A list of bank and brokerage names (no numbers)
   lets the feed decision be checked against real coverage.
5. How far back should history go: this year, or several years of imports?
