# Finances

## What

A private web app where Jacob sees and steers all his money in one place:
personal, business and charity accounts in Canada and the US, in CAD and USD,
plus investments and loans. Bank and card data arrives by itself where possible
(Plaid), by CSV/OFX import where not. Every real dollar is assigned to a
virtual envelope that reflects Jacob's own plan for it, independent of how the
books record it. Ma'aser is set aside from income as it arrives and tracked
until it is taken. Investments, properties included, show cash flow,
appreciation and an annualized return. It replaces the Access Money Organizer,
the Access Deals tracker and the Airtable base, and has to be faster to keep up
than any of them.

## Areas

- **Accounts:** real bank, card, cash and brokerage accounts, each owned by an
  entity and in one currency, filled by Plaid or by CSV/OFX import.
- **Envelopes:** virtual pots holding Cash, Assets and Loans, each kept apart
  in CAD and USD.
- **Transactions:** the review list, rules, splits, combined lines, categories,
  tags, notes and files.
- **Envelope moves:** transfers between envelopes and virtual currency
  exchanges.
- **Investments:** one stock, one property or a whole account, valued by hand,
  grouped freely, with returns.
- **Loans:** given and taken, tied to an envelope, paid off in parts.
- **Ma'aser:** set aside from each income into a ma'aser envelope; taken vs
  still to take.
- **Main screen, reports and charts.**
- **To-dos.**

## Decided

Who and how
- Single user, Jacob. Sign in with username and password; no second factor
  for now. Registration closes once the one account exists. *(Jacob; closing
  registration: Claude)*
- This is Jacob's own view of his money, not books. Nothing goes to
  bookkeepers or accountants; no exports for them. *(Jacob)*
- QuickBooks is not connected. Business accounts come in from their bank
  feeds like any other account. *(Jacob)*
- Entities: personal, each business name, and the charity. Each account
  belongs to one entity, and lists and reports can filter by entity.
  *(Jacob; filter: Claude)*
- Envelopes may hold money from any entity, the charity included. *(Jacob)*
- Fast entry and review is a goal in itself: Airtable was dropped because
  entry was slow, its automations clumsy and its limits too many. *(Jacob)*

Accounts and data in
- Plaid first, on the free Trial plan (10 bank logins), moving to
  pay-as-you-go if needed. If Plaid refuses or a bank won't connect, SimpleFIN
  Bridge, then CSV/OFX import. Import works for every account regardless.
  *(Jacob)*
- Plaid's keys and tokens are stored encrypted. *(Claude)*
- Each account can have a usual envelope. A transaction no rule places
  still waits in the review list, with that envelope filled in, so one
  click confirms it. Only rules assign on their own. *(Claude)*
- Reconciliation: a feed-connected account is checked against the bank's
  balance automatically; a cash or import-only account gets a balance Jacob
  enters on a date. A difference is fixed with a correction entry carrying a
  note. *(Jacob)*

Envelopes
- Each envelope has Cash, Assets and Loans, each kept separately in CAD and
  USD. Assets and Loans are hidden on envelopes that have none. *(Jacob)*
- Only Cash has to match the real accounts: per currency, all envelopes' Cash
  equals all accounts' balances. There is no "Unassigned" envelope; a
  mismatch is shown as "not balanced" with the amount left to place.
  *(Jacob)*
- An envelope may go negative. It is shown in red; no special listing.
  *(Jacob)*
- Combined CAD/USD totals are a view only, at the day's real rate, never a
  fixed rate. *(Jacob; real rate: Claude)*
- Reports can combine or separate Cash, Assets and Loans, and CAD and USD.
  *(Jacob)*

Transactions
- New transactions are placed by rules (account, payee and so on). Whatever
  no rule places waits in a review list, and the main screen shows "not
  balanced" until it is cleared. *(Jacob)*
- A transaction can be split across envelopes and categories, each part with
  its own description. *(Jacob)*
- Several bank transactions can be combined into one line with a date range;
  the originals stay underneath, so Cash still matches the bank. *(Jacob)*
- Each line has one category, with a subcategory if needed, for income and
  for expenses, plus any number of tags. *(Jacob)*
- Every transaction can carry notes and linked files. *(Jacob)*
- Transfers between Jacob's own accounts arrive as two bank transactions that
  he matches; matching can add an envelope move at the same time. *(Jacob)*
- Types, groups and counterparties are picked from lists, not free text.
  *(Claude)*
- Balances are always calculated from entries, never stored. If that ever
  slows down, running totals are stored and checked nightly against the
  entries. *(Claude, agreed by Jacob)*
- An "Opening balance" entry sets a starting amount on an account, envelope,
  investment or loan. It never counts as income, never triggers ma'aser and
  never counts toward returns. *(Claude)*
- Each account, envelope, investment and loan is marked "confirmed" or
  "provisional", so starting balances can be added piece by piece, backdated,
  and revisited. *(Claude)*
- Start date: now. Past balances (likely from Airtable) are added later,
  piece by piece; no full import of the Access history. *(Jacob)*

Envelope moves
- A transfer between envelopes is one entry with two sides. *(Claude)*
- A virtual currency exchange: Jacob enters the envelope, amount, direction
  and rate, and picks the envelope that takes the opposite side (the last one
  used is filled in). Four linked entries are created and shown as one
  exchange. Real balances do not change. *(Jacob)*

Cash in investment accounts
- A brokerage account at a bank feed brings in its cash alone: deposits,
  withdrawals, dividends, interest, fees, and what buying and selling took or
  gave. What the holdings are worth is never a transaction. *(Jacob)*

Investments
- An investment is whatever suits the case: one stock, one property or a whole
  brokerage account. Properties are investments. *(Jacob)*
- Each investment belongs to exactly one envelope and counts as its Assets.
  *(Jacob)*
- Groups are named by Jacob; an investment can be in several. *(Jacob)*
- Values are entered by hand, as dated valuations; no market prices. *(Jacob)*
- A transaction linked to an investment has a role: Capital in, Capital
  returned, Income or Expense. *(Claude's suggestion, accepted by Jacob)*
- A revaluation is recorded as virtual income or loss in the investment's
  envelope and can count toward ma'aser like any other income. *(Jacob)*
- Cash an investment pays out lands in the Cash of its own envelope.
  *(Jacob)*
- Each investment shows profit, total return % and annualized return (XIRR),
  each split into cash flow (income − expenses) and appreciation, while held
  and at sale, with the itemized lines underneath. *(Jacob)*
- An investment can record future commitments (such as pre-construction
  payments). They show as "promised" in its envelope; available = balance −
  promised. *(Jacob)*
- A mortgage or line of credit on a property is a loan taken, linked to the
  investment, so it shows value and equity. *(Jacob)*
- Partner deals: only Jacob's own share is recorded; no settlement view.
  *(Jacob)*

Loans
- Each loan is its own record: who, direction, amount, currency, envelope.
  A loan given moves money from the envelope's Cash into its Loans; each
  payment moves it back. A loan taken is the reverse. Each shows what is
  still owed and closes itself at zero. *(Jacob; closing: Claude)*

Ma'aser
- Each income category has a default rate (10%, 20% or another), changeable
  on any single transaction, including to a custom amount. *(Jacob)*
- An income can carry an optional deduction with a reason before ma'aser is
  figured. Results are rounded to the cent. *(Jacob)*
- When income is recorded, the ma'aser is set aside automatically into the
  ma'aser envelope Jacob picks each time, at the full rate by default. He can
  change it; anything he lowers shows as still to take. *(Jacob)*
- "Taken" means moved into a ma'aser envelope; giving it away is not tracked
  separately. Each income shows due, taken and still to take; totals are per
  ma'aser envelope and currency. *(Jacob)*
- When paying out of a ma'aser envelope, Jacob can cover a percent or an
  amount from another envelope he picks. *(Jacob)*
- Each investment shows its earnings, the ma'aser due on them and what was
  taken. *(Jacob)*
- Which income counts and at what rate is always Jacob's choice; the app
  computes, it never decides. *(Claude)*

Main screen, reports and to-dos
- Main screen: every envelope's balances, whether Cash matches the accounts,
  and how many transactions wait for review. *(Jacob)*
- Envelope history: every change to Cash, Assets and Loans with a running
  balance, filterable by currency, category, tag and date. *(Jacob)*
- Investment cash-flow report by month, quarter or year, by investment or
  group. *(Jacob)*
- Charts over time for envelopes, accounts, investments and net worth.
  *(Jacob)*
- A simple to-do list; an item can link to an investment, loan or
  transaction. *(Jacob)*
- Nightly backups. *(Claude, agreed by Jacob)*

## Not doing

- Bookkeeping, a chart of accounts, or any export for bookkeepers.
- A QuickBooks connection.
- Market prices or live valuations for investments.
- Separate deal "events"; notes and files on transactions replace them.
- Partner settlement views.
- Importing the Access history or the Airtable base wholesale.
- A second user, roles or sharing.
- Two-factor sign-in, for now.
- Tax reports or charity filings.

## Build order

Jacob wants everything; this is the order it gets built in.

1. **Accounts, envelopes, transactions:** entities, accounts, envelopes with
   Cash in CAD and USD, entries with two sides, opening balances, the
   balance check, splits, categories, tags, notes and files.
2. **Data in:** CSV/OFX import, then Plaid, rules and the review list,
   combined lines, transfer matching, reconciliation.
3. **Envelope moves:** transfers and virtual currency exchange.
4. **Ma'aser:** rates, deductions, automatic set-aside, covering, due vs
   taken.
5. **Investments and loans:** Assets and Loans on envelopes, roles,
   valuations, groups, returns, commitments, linked mortgages.
6. **Main screen, history, reports, charts, to-dos.**

Done:

- **Part 0, look and shell (December 2026):** Instrument tokens in light and
  dark from the device, Geist and Geist Mono, the shell (sidebar, phone strip
  with More, command bar with `/` and key hints, accounts rail), sign-in,
  Filament colours. Sign-up closes once the one account exists, and that
  account is the admin; deleting it from Settings was removed, since it would
  reopen sign-up. Sign-in is by email and password. Nav entries appear as
  their routes are defined (see `App\Support\Navigation` for the names);
  the command bar answers that nothing runs yet until part 1 reads entries.
- **Part 1, accounts, envelopes, transactions (December 2026):** entities,
  accounts (one currency each, a usual envelope, confirmed or provisional),
  envelopes with Cash in CAD and USD, and entries with two sides: postings on
  accounts and postings on envelopes, in whole cents, negative for money out.
  Balances are summed from postings (`App\Support\Balances`); entries are
  written only through `App\Support\Ledger`. Opening balances are their own
  entry kind, one per account and per envelope and currency, and
  `Posting::income()` leaves them out, so ma'aser and returns must read income
  through it. Splits, categories (one level of subcategories), tags per split,
  notes and private files (`FILES_DISK`, which needs a private bucket on
  Cloud) are on the transaction page. The balance check is on /envelopes; a
  negative "to place" means spending not yet taken from an envelope. The
  command bar records `84.20 Kroger Month Money` (EntryLine: amount first, +
  for money in, envelope at the end, an account named anywhere or the last
  one used, payee the rest); with no envelope it waits to be placed. The
  Message example and the SMS service are gone. Combined lines are part 2's,
  with `SplitAndCombineTest` holding the split half until then.
- **Part 2, data in, part one (December 2026):** CSV and OFX import at
  `/imports/new` (the I key): the file is read and shown before anything is
  written, a CSV's columns are guessed, can be changed and are remembered on
  the account (`accounts.csv_layout`), and an OFX in another currency than
  the account is refused. Each imported entry has a unique `external_id`
  (the bank's FITID, else a hash of day, amount and payee with a count for
  identical lines), so a second or overlapping import adds nothing twice; an
  import can be taken back whole. Rules (`/rules`, `App\Support\Rules`) place
  by payee words, optional account and direction, the most particular
  winning, and can rename the payee. Review (`/review`, the R key, and the
  nav count) lists `Entry::waiting()`: transactions and combined lines with
  something left to place, prefilled with the account's usual envelope;
  Confirm calls `Ledger::place`, "Always for this payee" makes a rule.
  Combined lines are entries of kind `combined` holding the envelope side;
  their originals keep the account side and point at them by `combined_id`
  (`Ledger::combine`, `uncombine`, `takeOut`, `deleteTransaction`). An
  original leaving a placed line clears the line's placement so it waits
  again. Plaid's sync should write through `Importer::run`-style keys and
  `Rules`, so its lines land through rules or in Review the same way.
- **Part 3, data in, part two (December 2026):** bank feeds at
  `/connections` ("Bank feeds" on Accounts). A connection is one Plaid item
  or one SimpleFIN access URL (`bank_connections`, credentials encrypted with
  APP_KEY and hidden); each bank account is tied to one of Jacob's, made new,
  or left out, and takes nothing dated before its "Take from" day
  (`accounts.feed_from`), so a feed never runs over an opening balance.
  `App\Support\Bank\BankSync` asks the bank first, then writes everything in
  one transaction through `Importer::record` with the import keys
  (`{account}:id:{bank id}`), so lines land through rules or in Review and
  arrive once; pending lines wait for their posted copy; a line the bank
  changes follows it in date and amount, never payee; one it removes is
  deleted; one Jacob deletes by hand is kept out (`kept_out_lines`). Syncs
  are the queued `SyncBankConnection`, every four hours from `bank:sync` and
  on Sync now; a connection is Connected, Expired (sign in again, Plaid Link
  update mode) or Failing, with the reason shown. Plaid Link loads from
  Plaid's CDN on the click that needs it (`resources/js/plaid.js`), never
  with a page. SimpleFIN is called only on `SIMPLEFIN_HOSTS`. Transfers are
  entries of kind `transfer` holding their two sides through `combined_id`,
  as a combined line does: same currency only (CAD to USD stays two
  transactions, each placed); the sides' own placements are dropped; an
  optional envelope move is two postings described `Ledger::MOVE`; a fee
  waits in Review on the transfer; a side keeps its account and direction
  while matched. Review offers likely pairs (`App\Support\Transfers`), a
  transaction page offers its other side, and `/transfers/{id}` edits the
  move, places the fee or unmatches. Losing a side undoes the transfer.
  Reconciliation (`App\Support\Reconciliation`) compares the books at the
  end of a day with `balance_checks`: the bank's balance each sync for a fed
  account (a card owing is negative), else one entered from a statement on
  the account page. A correction is `EntryKind::Correction`, dated that day,
  with a required note, placed in an envelope or waiting in Review; never
  income. Envelope, category, tag and entity names are now unique ignoring
  case and spaces (`App\Rules\UniqueName`, `App\Support\Name`), and the
  command bar says so if two old envelopes still share a name.
- **Part 3 of the order, envelope moves (December 2026):** a move
  (`/moves/new`, the M key; `EntryKind::Move`) is one entry with two
  envelope postings in one currency, written by `Ledger::recordMove`,
  `updateMove`; it may leave an envelope negative. A virtual exchange
  (`/exchanges/new`, the X key; `EntryKind::Exchange`) is one entry whose
  four postings are the "four linked entries": the envelope gives one
  currency and gets the other (described `Ledger::EXCHANGED`), the envelope
  on the other side does the reverse (`Ledger::OTHER_SIDE`), so each
  currency sums to zero and no account changes. The rate is always CAD per
  USD, kept on `entries.rate` and handled in whole millionths by
  `App\Support\Rate` (× from USD, ÷ from CAD, rounded to the cent). The
  other side and the rate are filled in from the last exchange entered.
  Both pages stay open for the next entry, list the latest below, and edit
  and delete at `/moves/{id}` and `/exchanges/{id}`; `?from=`, `?to=`,
  `?currency=` and `?amount=` fill a move in, `?envelope=` an exchange, and
  an envelope's page links to both. `Entry::url()` gives any entry's page.
  `kind->isBetweenEnvelopes()` marks both; neither waits in Review or counts
  as income. A transfer's own optional move stays as part 3 left it (two
  postings described `Ledger::MOVE`). A CAD to USD transfer between
  accounts is still two transactions, each placed; no "real exchange"
  match was built.
- **Cash in investment accounts (December 2026):** a Plaid account of type
  `investment` is checked against its `available` balance (the cash; null at
  banks that give none, so no check), never `current` (everything in it).
  Its lines come from Plaid's Investments product
  (`PlaidClient::investmentLines`), read by date since it has no cursor:
  from "Take from" the first time, then from two weeks before
  `bank_connections.investments_synced_at`. Left out: shares moved in or
  out, splits, and trades in the money market fund the cash sits in. What
  the bank leaves unclear (no type, another currency) is named on the
  connection, not guessed at. No check is kept until the lines were read.
  `bank_connections.investments` says whether the bank offers it (TD Canada
  Trust does not) and whether Jacob has allowed it, which he does once in
  Plaid's update mode, using no new login. Its trouble is said on the
  connection and never stops the other accounts. A trade is linked to an
  investment like any transaction; also entering it there counts it twice.
  A trade Plaid later changes or cancels is not followed; the cash check
  shows it.
- **Part 4 of the order, ma'aser (December 2026):** `/maaser` (nav count:
  incomes with something still to take) and `/maaser/{entry}` for one
  income. `App\Support\Maaser` computes; an income is an entry with
  `Posting::income()` postings. Due = rate × (income − deduction), rounded
  half up to the cent; the rate is the entry's own (`entries.maaser_rate`),
  else the category's, else its parent's, else 10% (`DEFAULT_RATE`), in
  basis points; 0 means it does not count. `entries.maaser_amount` is a
  custom amount replacing the figure; `maaser_deduction` (cents taken off)
  needs `maaser_deduction_reason`. Parts at different rates each take their
  own, the deduction spread in proportion. Rates by category and which
  envelopes hold ma'aser (`envelopes.is_maaser`) are set on `/maaser`.
  Setting aside is a move (`Ledger::setAsideMaaser`) tied by
  `entries.maaser_for_id`; taken = what those moves put in; covering a
  payment out of a ma'aser envelope is a move tied by `covers_id`
  (`Ledger::coverMaaser`, "25%" or an amount). Both go with the entry they
  point at; combining relinks them to the line, taking a line apart to its
  first original. A new income on the transaction page sets aside the full
  due into the picked ma'aser envelope unless lowered; on an existing one
  blank sets nothing, so a resave never takes what Jacob left. Income that
  arrives by rule, Review or a combined line is set aside from `/maaser`
  (one income, or Set aside all). Due is never below zero. Investments'
  ma'aser (earnings, due, taken) is part 5's, reading `Maaser::figure` and
  `taken` for the investment's income entries.
- **Part 5 of the order, investments and loans (December 2026):**
  `/investments` (held and sold, filtered by group with `?group=`, totals
  per currency; groups are added and deleted there) and
  `/investments/{id}`; `/loans` (open and closed) and `/loans/{id}`;
  `?investment=` on `/loans` opens a mortgage form for it. An investment
  (`investments`: one envelope, one currency, unique name) counts as its
  envelope's Assets and a loan as its Loans, each the sum of postings in
  that bucket on entries carrying `entries.investment_id` or `loan_id`
  (`App\Support\Investments::value`, `App\Support\Loans::balance`;
  `Balances::envelopeHoldings` per envelope). Loans postings are positive
  for money lent ("lent") and negative for money owed ("owed"). A
  transaction is linked through `Ledger::linkInvestment` (role in
  `entries.investment_role`: Capital in, Capital returned, Income,
  Expense) or `Ledger::linkLoan` (`entries.loan_interest`: the interest
  part of a payment, kept in Cash with its own category); linking moves
  its whole Cash side to the holding's envelope, and capital or principal
  adds one Assets or Loans posting written from the account side
  (`writeHoldingSide`), so editing it, or the bank changing it, keeps
  them in step; its direction can't be flipped while linked.
  `recordInvestmentMoney` / `recordLoanMoney` make the transaction and
  link it; `unlink` takes the value back and leaves the Cash. Linked
  transactions are not combined or matched as transfers. A valuation is an
  entry of kind `revaluation` (`entries.valuation` is the value entered;
  its one Assets posting is the change since the value before, worked out
  again in place by `Ledger::restate` whenever anything about the
  investment changes, so ma'aser set aside for it stays tied). With an
  income category it is income for ma'aser (`Posting::income()` now
  includes revaluations; `Ledger::currencyOf` handles them). Openings for
  an investment or loan are `Ledger::setHoldingOpening`; for returns an
  opening counts as money put in on its date, never as profit. Selling
  (`Ledger::markSold`) keeps a zero valuation with payee `Ledger::SOLD`
  after the last money, so late proceeds still count. Returns
  (`Investments::returns`): profit, % of put in and XIRR, each split into
  cash flow and appreciation (the cash-flow XIRR holds the value at what
  is still in; appreciation is the rest), with the lines. Commitments
  (`commitments`) are promised until a capital-in payment is tied to them
  or they are marked settled; `Investments::promised()` gives per envelope
  and currency, and the envelope page shows available = Cash − promised.
  A loan taken can link to an investment (`loans.investment_id`), which
  then shows what it owes and equity. `Investments::maaser` gives an
  investment's earnings with due, taken and still to take. `/envelopes`
  has Assets and Loans columns on wide screens once any envelope has
  them; an envelope's page shows both. Deleting an investment or loan is
  refused while transactions are linked. Fixed from part 4's review:
  decimal commas ("84,20", "1.234,56") in `Money::parse`; a transaction
  deleted while its form was open now says so (`stillThere` in
  `updateTransaction`); a feed reset made during a sync survives it
  (`bank_connections.resets`) and a sync is queued again; account names
  are unique ignoring case and spaces (two that shared a name before can
  still be saved until renamed); a rule's words are trimmed before the
  two-letter check; an envelope with rules, investments or loans is not
  deleted, and says why.
- **Part 6 of the order, main screen, history, reports, charts, to-dos
  (December 2026):** `/dashboard` is the mockup: the balance cards, Needs
  you and the envelopes table (`x-envelope-table`, shared with
  `/envelopes`). `App\Support\Overview::needsYou()` gives the rows, each
  only while something is owed: transactions to place (the unplaced amount
  per currency, R), accounts off from their balance check
  (`Reconciliation::differences`), ma'aser still to take (T), each
  envelope and currency below zero (M, opening `/moves/new` filled in to
  bring it to zero), promised payments due within 30 days or past due, and
  to-dos due within the week, overdue included (D). T and D are bound on
  the Overview only, through `data-shortcut` on their rows; R and M there
  run the hint's command. An envelope's page shows its full history
  (`App\Support\EnvelopeHistory`): every Cash, Assets and Loans posting
  with the running balance of that bucket and currency, the balance
  counted over every posting so filters (currency, holding, category with
  its subcategories, tag, dates, all in the address) hide rows without
  changing it; the latest 500 rows are shown. `/reports` charts month-end
  balances (`App\Support\Reports\Series`) for net worth (accounts plus
  envelopes' Assets and Loans, each of the three optional), all accounts
  or one (by entity), an envelope (by holding), all investments, a group
  or one; one chart per currency, one axis each, drawn as inline SVG
  (`x-line-chart`) with the figures in a table under it. "Combined, in
  CAD" turns USD into CAD at each month end's real rate: the Bank of
  Canada's daily rate, kept in `exchange_rates` by `rates:fetch` (daily,
  queued `FetchExchangeRates`, `App\Support\Rates`; a day without one
  takes the latest before it, and a month with none is a gap). The rate is
  never used to write an entry. The investment cash-flow report
  (`App\Support\Reports\CashFlow`) sums linked transactions' account
  money by role per month, quarter or year, for all investments, a group
  or one, per currency. `/todos` is the list (`todos`: title, optional due
  day, done day, and an optional investment, loan or transaction that
  loses the link, never the item, when deleted); investment, loan and
  transaction pages have "Add a to-do" (`?investment=`, `?loan=`,
  `?entry=`). The nav count on To-dos is what is due within the week.
  Not built: nightly backups, which are Laravel Cloud's database setting
  rather than code (DEPLOY.md), and "Bank feeds synced" at the foot of the
  accounts rail.

The look (AGENTS.md's design direction) is set before step 6's screens are
built, and checked on each screen after.

## Done when

Tests in `tests/Feature`:
- `EnvelopeBalanceTest`: per currency, envelope Cash equals account balances;
  a mismatch reports "not balanced" with the amount left to place; negative
  envelopes are allowed.
- `OpeningBalanceTest`: a backdated opening balance updates later balances,
  triggers no ma'aser and counts toward no return.
- `SplitAndCombineTest`: a split spreads one transaction across envelopes; a
  combined line keeps its originals and the bank balance.
- `ImportTest`: a CSV and an OFX file import once, with no duplicates on a
  second import.
- `PlaidSyncTest`: synced transactions land through rules or in the review
  list, with Plaid faked.
- `TransferMatchTest`: two bank transactions match into one transfer, with an
  optional envelope move.
- `CurrencyExchangeTest`: an exchange creates four linked entries (the four
  postings of one exchange entry) and leaves real balances unchanged.
- `EnvelopeMoveTest`: a move is one entry with two sides and leaves every
  account as it was.
- `MaaserTest`: income sets aside rate × (amount + deduction) into the chosen
  envelope; a lowered amount shows as still to take; covering moves the
  chosen part.
- `InvestmentReturnTest`: roles and valuations give profit, total %, XIRR,
  cash flow and appreciation; commitments reduce available.
- `LoanTest`: a loan given or taken moves Cash and Loans, payments reduce the
  balance, and it closes at zero.
- `ReconciliationTest`: a correction entry clears a difference against a
  bank or entered balance.
- `SingleUserTest`: registration closes once the account exists; every page
  needs sign-in.

`composer shot` routes: `/dashboard`, `/accounts`, `/envelopes`,
`/envelopes/{id}`, `/transactions`, `/review`, `/investments`,
`/investments/{id}`, `/loans`, `/maaser`, `/reports`, `/todos`, and
`--guest /login`.
