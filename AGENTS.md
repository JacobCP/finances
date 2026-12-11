# laravel-starter

A clone-and-rename starting point for a small app: accounts, a database, an
admin panel, email and SMS, already wired together. Read this before writing
code — most of what looks like a free choice here has already been made. The
look is not one of them: it is a placeholder, and each app gets its own.

## Commands

PHP and Composer run directly — no wrapper script, no container.
`scripts/agent-setup.sh` has already run at session start (see
`.claude/settings.json`), so dependencies, `.env`, a seeded database and a first
asset build are in place. It starts no servers: `composer shot` runs its own,
and `npm run dev` watches changes while you work.

    composer check                   # pint, guard, the whole suite — the one that matters
    vendor/bin/pint                  # fix what a failing check --test is complaining about
    composer shot -- /envelopes /admin  # build, serve, sign in, screenshot 375 + 1440
    composer shot -- --guest /login  # ...without signing in, for guest-only pages
    php artisan serve                # http://localhost:8000
    npm run dev                      # vite, in a second terminal
    php artisan test                 # the whole suite
    php artisan test --filter=EnvelopeBalanceTest
    bash scripts/guard.sh            # the AGENTS.md rules a grep can decide
    bash scripts/guard-selftest.sh   # ...and proof those rules can still fail
    php artisan migrate
    php artisan migrate:fresh --seed     # development only
    php artisan make:volt loans/index
    php artisan make:filament-resource Invoice --generate   # migrate first: it reads the table
    npm run build                    # compile assets by hand, if you ever need to

## The rules that are easy to break by accident

**Run `composer check` before you report back, and show what it said.** It is
Pint, the design-system guard and the full test suite in one command. "It should
work" is not a result; a green `check` is.

**Look at what you built.** After any UI change, run
`composer shot -- /envelopes` and read the PNGs it writes to `.shots/`. It
rebuilds if a view changed, starts a server on a free port, signs in, and shoots
at 375 and 1440; `--guest` for pages only a signed-out visitor sees. It fails
on console errors, failed requests and horizontal overflow at 375px, so a
clean exit means more than a nice-looking image. Design mobile first. A clean
shot says the page works, not that it works on the person it is for: when a
page your customers or the public see is new or substantially changed, run
`/critique` as well.

**A check must be able to fail.** The dangerous check is not one that goes red
but one that goes green without testing anything: it turns "nobody looked" into
"verified", and the next agent reports success in good faith. So a new rule in
`guard.sh` needs its violation in `guard-selftest.sh`, and a new skip in
`agent-setup.sh` its staleness in `setup-selftest.sh`; each breaks the thing on
a scratch copy and requires the check to notice. `composer shot` likewise fails
when it lands on a page other than the one asked for, since a screenshot under
the wrong name is evidence for something nobody saw.

**A step that names the owner is a stop.** Where a process here says the
owner picks, approves or supplies something, ask and wait for the answer; do
not build on your own recommendation in the meantime. Work that does not
depend on the answer can go on.

**Every check here reads what you wrote; none asks what you missed.** That is
where the bugs collected when five apps were built from this starter: a binding
to a deleted class, two people claiming the same row, a second way into a state
through Filament, an asset directory that 404s. Not one was a test failure. So
when a change touches state, money, permissions or a page a signed-out visitor
can reach, run `/code-review` before reporting back, and `/security-review` too
if it is publicly reachable. Judge what they say: at high effort they raise
uncertain findings on purpose, and a wrong one is worth a sentence saying why,
not a fix. Unlike the rest of this section they are not deterministic — a clean
review is a second opinion, never a proof.

**Find out what you are building before you build it.** `guard`, the suite and
`shot` all read something that already exists, so all of them pass on a
well-made version of the wrong thing. `/grill` covers that gap: five questions
at a time, each with numbered options and a recommendation, until nothing is
left assumed — who the app is for and what they should come away with included —
then it writes `.specs/<slug>.md` with the tests and routes that will prove the
result, and stops before any code. Specs are committed; they are how a later
session learns why. Skip it when the scope is already obvious — a check that
fires on everything gets ignored. Claude can reach for it too, but it always
needs your yes: with nobody there to answer, it just writes a spec of the
model's own guesses.

**Colour and type come from `resources/css/tokens.css`, always.** No hex values,
no font names, no `text-blue-600` in a Blade view. `resources/css/app.css` maps
the tokens onto the names Flux and Tailwind reach for, which is why an
unmodified Flux component already looks right. Type tokens are `--type-*`, never
`--font-*`: Tailwind owns that namespace, and a raw variable there silently
cancels the theme entry that reads it. `scripts/guard.sh` enforces both, and
exempts two files only — `tokens.css` itself and the Filament panel provider,
which needs literal hex for its ramp. Nothing else should join them: a screen
that wants a colour wants a token.

**Volt validation goes in `rules()` and `messages()`,** not in `#[Validate]`
attributes with an override at the call site — `$this->validate([], [...])`
replaces the rules with nothing and throws MissingRulesException.

**Keep this file true, and short: about 200 lines.** It is the one part of the
repo that can be confidently wrong: stale code breaks loudly, stale prose just
misleads. When a rule here turns out false, delete it in the change that found
out. Add one only when a session lost time to something that will happen again,
that the code does not show and no check caught — a one-off mistake is not a
trap — and say where the rule stops, because one learned in one app gets applied
in every app after it. "Integrations degrade" was written for email, then
applied to payments, where it gave things away. Before adding, ask whether
`guard.sh`, a test or tightening a line already here would do instead. When an
app is done, tell the owner which of its lessons belong in the starter: by that
bar, weighed against the whole flow, not the latest snag.

## Layout

    .specs/                         what /grill settled, the brief included
    routes/web.php                  app routes; auth routes are in auth.php
    resources/views/livewire/       Volt single-file components (logic + markup)
    resources/views/components/layouts/  the app shell and nav
    resources/css/tokens.css        colour, type, shape — a placeholder at first
    app/Enums/                      stored values = the words the UI shows
    app/Models/Entry.php, Posting.php  an entry and its two sides (accounts, envelopes)
    app/Support/Ledger.php          the one way entries are written
    app/Support/Balances.php        every balance, summed from postings, never stored
    app/Support/EntryLine.php       reads a command-bar line: 84.20 Kroger Month Money
    app/Support/Import/             CSV and OFX reading, and the once-only Importer
    app/Support/Rules.php           which rule places a new transaction
    app/Support/Bank/               Plaid and SimpleFIN clients, BankSync (one sync)
    app/Support/Transfers.php       which transactions look like a transfer
    app/Support/Reconciliation.php  the books against a bank or entered balance
    app/Support/Money.php           whole cents <-> "1,234.56"
    app/Support/Rate.php            an exchange rate, CAD per USD, in millionths
    app/Support/Investments.php     an investment's value, returns (XIRR), promised
    app/Support/Loans.php           what loans still owe; closed at zero
    app/Support/Overview.php        the main screen's Needs you rows
    app/Support/EnvelopeHistory.php an envelope's postings with running balances
    app/Support/Reports/            balances over time and investment cash flow
    app/Support/Rates.php           the day's CAD/USD rate, for combined views only
    app/Providers/AppServiceProvider.php  escapes email Markdown (keep it)
    app/Filament/                   admin panel resources
    app/Providers/Filament/AdminPanelProvider.php  panel config and colours
    database/migrations/            schema history
    tests/Feature/                  the suite `composer check` runs
    scripts/guard.sh                the AGENTS.md rules that a grep can decide

## Conventions

- **Money is whole cents, negative for money out,** and every balance is a sum
  of postings at the moment it is asked for (`Balances`). Write entries only
  through `Ledger`, which keeps an entry's two sides in one currency inside one
  database transaction. An opening balance is `EntryKind::Opening`; income is
  read through `Posting::income()`, which leaves openings out, so ma'aser and
  returns must read income from there too. Keep a stored state value the same
  word the interface shows (`confirmed` → Confirmed) so no mapping layer exists;
  a code with a longer name (`CAD` → Canadian dollars) is not a state.
- **Integrations degrade, they don't crash** — where nothing is lost by it.
  Where degrading would give something away or let somebody in, as with payments
  and access, fail closed: refuse, and say why. A client for a bank feed should
  log and return when its keys are missing, so a fresh clone runs end to end
  and tests need no HTTP fake. Email is the same bargain:
  `.env.example` ships `MAIL_MAILER=log`, so mail renders into `storage/logs`
  with no Resend account.
- **Email is a queued Notification, not a Mailable:** `implements
  ShouldQueue`, `via()` returns `['mail']`, and the body is MailMessage's fluent methods so Laravel's markdown
  template styles it. Email cannot reach `tokens.css`; don't try.
- **Anything with a network in the way goes on a queue,** unless the request
  needs the answer to respond, such as a payment page to redirect to. The
  request dispatches a job; the job makes the call and writes a terminal state, and `failed()` writes one too so a
  row is never stranded mid-flight. No job runs in development until
  `php artisan queue:work` is running.
- **Adding config** means editing `config/*.php` and `.env.example` in the same
  change — it is the setup checklist for a deployment, and `guard.sh` checks it.
- **`composer.json` pins `config.platform.php` to `8.3.0`.** Leave it: it is
  the floor. Without it `composer update` on a newer PHP resolves packages that
  refuse to boot on 8.3. CI runs the suite on 8.3 and on 8.5, Laravel Cloud's
  default for a new environment, so newer-only syntax fails there, not here.
  Cloud picks its newest PHP: keep the environment on a version CI tests.
- **Every user-facing message says what to do next.** Laravel's default
  validation messages name the rule; override them in `messages()`.
- **Admin access is `users.is_admin`**, checked in `User::canAccessPanel`. It is
  one boolean on purpose — reach for a roles package when one boolean genuinely
  stops being enough, not before.
- **A state a job or an action owns is read-only in Filament.** `--generate`
  makes every enum column an editable Select: a second way through the states
  that skips the job, the notification and the guard, and leaves a row saying
  Sent that nobody sent. Disable those fields rather than keep the generator's
  output. The panel reads state, the app writes it; ledger rows are written
  only through `Ledger`, never from Filament.
- Feature tests are PHPUnit classes (not Pest functions), matching the starter
  kit. Volt components are tested with `Volt::actingAs($user)->test('name')`.

## Design direction

**Instrument** (settled December 2026; the whole of it is in `.specs/design.md`,
with the mockup in `.specs/design/`): keyboard-first and quiet, after Linear
and Raycast. The command bar is the one loud thing on every screen; one sans
(Geist) and mono figures (Geist Mono); hairline rules; colour only for state;
light and dark from the device. Build every screen to that file, and shoot it
against the mockup.

This section belongs to the app. The starter's look is a placeholder
(`tokens.css` says so, and `guard.sh` fails once the example is gone and the
placeholder is not). Setting the look, once per app, words included:

1. **Brief:** the spec's Brief section — who arrives, what they should come
   away with, how it should sound. None yet? Ask, or `/grill` with a yes.
2. **Material:** what the site will really show — a product, photos, a logo,
   data. Ask the owner for what exists and never draw a stand-in for it;
   what doesn't exist yet gets realistic content in its real shape. No good
   photos? Stage the real thing: in free-licence stock, or rendered in 3D.
3. **References,** for brainstorming, looked at rather than read. One or two
   close to the app, for its audience and voice, and two or three of the
   best-run sites in a neighbouring trade, for craft. Most are blocked from
   a cloud session: name the domains for the owner to allow in its network
   settings, then screenshot them. Keep only the ideas better than your own
   and say why; keeping none is fine.
4. **Two or three directions,** each its own concept rather than a variant
   of one layout: a static mockup of the main public page with real copy
   and the real material, shot at 375 and 1440, planned and reviewed
   through the `frontend-design` skill. Then one `/critique` round on all
   of them, beside the strongest reference shots; fix what misrepresents a
   concept, not what is merely unpolished, and the owner picks a concept.
5. **Refine the pick** in a loop: `/critique`, fix, shoot again, until it
   holds up beside the references or what is left is a gap no edit closes
   (real photographs, say) or the owner's call. Each round is a fresh
   `/critique` beside the reference shots; report how many rounds ran and
   which of those conditions ended the loop. Then the details:
   spacing rhythm, type scale, the language's own typesetting (right-to-left
   Hebrew, say), the phone layout.
6. **Build:** colours become named tokens in `tokens.css`; fonts come from
   `@fontsource`, imported in `fonts.css`. Then a separate copy pass over
   every page and message, against the brief's voice, and the same loop and
   details on the built pages before the owner sees them. Record the
   direction here and atop `tokens.css`.

What holds for any app: one loud thing per screen, colour never the only
signal, and every value a token, so the whole look moves at once.

Known nit: Filament builds its own ramp from the light `--signal`, so admin
buttons land a shade off the app's in dark mode. Cosmetic; fixing it means an
eleven-shade palette by hand.

**The shell** is `components/layouts/app.blade.php`; what it links to is
`App\Support\Navigation`. A nav entry or key hint appears once a route with
its listed name exists, so a new page needs only its route. The accounts rail
is the Volt component `accounts-rail`; it and every ledger page redraw on the
`ledger-changed` event, which anything that writes entries dispatches. The
command bar is the Volt component `command-bar`, and `resources/js/app.js` binds `/` and the hint keys.
