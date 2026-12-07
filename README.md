# laravel-starter

Clone this, rename it, and you have accounts, a database, an admin panel, email
and SMS already wired together. The look is a placeholder on purpose: each app
gets its own, from its brief.

**Stack:** Laravel 12 · Livewire 3 + Volt · Flux UI · Filament 4 · Tailwind 4 ·
SQLite · Resend · Twilio · deployed on Laravel Cloud.

## What you need installed

PHP 8.3 or newer, Composer, and Node. On Ubuntu that is one line, everything
from the distribution's own repositories:

    sudo apt install -y php8.3-cli php8.3-sqlite3 php8.3-mbstring php8.3-xml \
      php8.3-curl php8.3-zip php8.3-intl php8.3-gd php8.3-bcmath composer unzip

There is no container and no wrapper script — `php` and `composer` are the
commands.

**8.3 is the floor, deliberately:** it is what Ubuntu 24.04 ships. Laravel
Cloud gives a new environment its newest PHP (8.5 as of late 2026), and the
machine you develop on may be anywhere between. So `composer.json` pins
`config.platform.php` to `8.3.0`, and dependencies resolve for 8.3 even when
`composer update` runs on a newer PHP. That pin is load-bearing: without it the
lock file quietly picks up packages requiring something newer, and the app then
refuses to boot on 8.3. CI runs the suite on 8.3 and 8.5, so it catches both
directions: newer-only syntax, and anything 8.5 deprecates or breaks. Keep
Cloud's PHP on a version the CI matrix tests. To raise the floor, change the
pin, the matrix in `.github/workflows/ci.yml`, and the cloud setup script
below, in one sitting.

## Start a new app

    gh repo create my-app --private --template JacobCP/laravel-starter --clone
    cd my-app

    scripts/agent-setup.sh           # deps, .env, a seeded database, assets, the name
    cloud ship                       # deploy it, before you change anything

    php artisan serve                # http://localhost:8000
    npm run dev                      # vite, in a second terminal

Sign in as `test@example.com` / `password`. `composer run dev` runs the server,
queue, log tail and Vite in a single terminal if you prefer that.

`agent-setup.sh` is the same script a Claude Code session runs for itself at
startup, which is what keeps it honest — if it rots, every agent session breaks
with it and you find out immediately.

**Deploy before you customise.** A first deploy while the app is still the
untouched starter proves the pipeline works. A first deploy after two weeks of
changes makes every failure ambiguous. See [DEPLOY.md](DEPLOY.md).

### The app names itself

`agent-setup.sh` runs `scripts/rename.sh` on a new clone, using the repository's
own name — `acme-dispatch` becomes "Acme Dispatch". The name you gave GitHub is
already the right one, so you never type it twice. That covers `APP_NAME` in
`.env` and `.env.example`, the wordmark in the sidebar, `composer.json`'s name,
and the placeholder landing page, which it deletes and replaces with a redirect
to the dashboard.

It fires once, on the first setup, and it will not touch `laravel-starter`
itself. For a display name the repository name cannot give you:

    scripts/rename.sh "Dispatch HQ"

which you can run as often as you like.

What no script will do for you is the `Message` example in `app/Models`,
`database/migrations`, `app/Enums` and `resources/views/livewire/messages` — a
worked example of a thing that moves through states. Reshape it into your domain
or delete it; that is a modelling decision.

### The database

SQLite, in `database/database.sqlite`, which is not in git — back it up. It is
genuinely fine for a single-server app with modest write traffic. When it isn't,
switch `DB_CONNECTION` to `pgsql`; no application code changes.

### The admin panel

`/admin`, built with Filament. Only users with `is_admin = true` get in — see
`User::canAccessPanel`. To promote yourself:

    php artisan tinker
    >>> App\Models\User::where('email', 'you@example.com')->update(['is_admin' => true]);

New CRUD screens are one command: `php artisan make:filament-resource Invoice --generate`.

### Email and SMS

Both work unconfigured: `MAIL_MAILER=log` writes email to `storage/logs`, and
`App\Services\Sms` logs outgoing messages instead of sending them. Nothing is
blocked while you get around to signing up. Set `RESEND_KEY` (and
`MAIL_MAILER=resend`) and the `TWILIO_*` keys when you want real delivery.

Each has a worked example to copy. `App\Services\Sms` is the SMS one;
`App\Notifications\MessageFailed` is the email one — a queued notification that
tells a message's owner their send failed, wired into both failure paths of
`App\Jobs\SendMessage`.

## Seeing your work

    composer shot -- /messages /admin
    composer shot -- --guest /login /register

Screenshots land in `.shots/` at 375px and 1440px. One command does the lot: it
rebuilds the assets if you have touched a view, reuses your dev server or starts
a throwaway one, signs in as the seeded account, and shoots. It exits non-zero
on console errors, failed requests, or horizontal overflow on mobile, so a clean
exit is a real result rather than a pretty picture.

A page that works is not yet a page that works on the person it is for. For
pages your customers or the public see, `/critique` hands the screenshots and
the brief to an agent that did not build them.

## Checking your work

    composer check

One command: Pint, the design-system guard, the guard's own self-test, and the
full test suite. It is what `AGENTS.md` tells the agent to run before reporting
back, and it is the whole quality gate — you should never need to remember the
pieces.

`scripts/guard.sh` enforces the rules that used to be requests in `AGENTS.md`:
colour and type come from `tokens.css` and nowhere else, type tokens are
`--type-*` and never `--font-*`, `.env.example` lists every key `config/`
reads, and a Blade view never pulls a stylesheet or a script off another host —
fonts and everything else come through `@vite` from this app's own build, so a
restricted network cannot quietly strip the design off the page. Exactly two
files are exempt from the colour rule: `tokens.css` itself,
and the Filament panel provider, which needs a literal hex seed to generate its
own colour ramp. Once the `Message` example is gone, it also fails on anything
of the example left behind, and on `tokens.css` still being the placeholder.

`scripts/guard-selftest.sh` then breaks each of those rules on a scratch copy
and requires the guard to catch it. A grep that has quietly stopped matching
prints the same ✓ as one that works, forever, and nothing goes red to tell you —
so the guard has to prove it can still fail. Add a rule, add its violation
there.

CI runs that exact command — `.github/workflows/ci.yml` installs dependencies
and then calls `composer check`, against both SQLite and Postgres. It never
assembles its own list of steps, because a second list is a list that drifts:
add a check to `composer.json` and CI picks it up with no further edits.

## Working on this from claude.ai

Pick the **laravel-starter** cloud environment and this repository, and the agent
is ready to work immediately: `.claude/settings.json` runs `agent-setup.sh` at
session start, so dependencies, the database, the built assets and the app's own
name are in place before your first prompt. A new app needs nothing done to it
locally first.

The agent screenshots the app **running inside its own sandbox**, not the
deployed site — that is what `npm run shot` does. It never needs network access
to your hosting, and two agents on two branches never collide.

### Creating that environment, once

At [claude.ai/code](https://claude.ai/code): the cloud icon above the message
box, then **Add cloud environment**. Leave network access on **Trusted**.

**One environment serves every app you ever clone from this starter.** SQLite
means there is nothing per-app to configure, so there is nothing to keep in step.

Setup script — the sandbox already has PHP 8.3, Composer and Node; these are the
extensions Laravel and Filament want, and the browser `shot.mjs` drives:

    #!/bin/bash
    apt-get update -qq
    apt-get install -y -qq php8.3-sqlite3 php8.3-mbstring php8.3-xml php8.3-curl \
      php8.3-zip php8.3-intl php8.3-gd php8.3-bcmath || true
    PLAYWRIGHT_BROWSERS_PATH=/ms-playwright \
      npx --yes playwright@1.62.1 install --with-deps chromium || true

One environment variable, so the session finds the browser the setup script
downloaded:

    PLAYWRIGHT_BROWSERS_PATH=/ms-playwright

Anyone who can use an environment can read its variables. Nothing secret belongs
in this one, and nothing needs to be.

Two things that rot. The version in that `playwright@` line has to match
`package.json` (currently `^1.62.1`) or the driver rejects the downloaded build —
bump them together. And the snapshot the setup script produces expires after
about a week, so the first session after a quiet spell is slower while it
rebuilds.

## Updates to the starter do not reach this app

That is deliberate, and it is how starters normally work — `rails new`,
`create-next-app` and GitHub's own *Use this template* all hand you a repo with
no link back. Your app is yours from the first commit; nothing upstream can
reach in and break it.

The flow that does have value runs the other way. When you fix something here
that was really a starter bug, copy the fix back into `laravel-starter` and
commit it there, so the next app starts with it.

## Deploying

See [DEPLOY.md](DEPLOY.md).

## If you are behind a TLS-inspecting network

NetFree and corporate proxies re-sign HTTPS with their own root certificate.
Composer reads the system CA store, so it works once that certificate is
installed system-wide. Node ships its own list and ignores the system one, so
`npm` and `npx` fail with *unable to get local issuer certificate* until you add
this to your shell profile:

    export NODE_EXTRA_CA_CERTS=/etc/ssl/certs/ca-certificates.crt

## Notes for the agent

[AGENTS.md](AGENTS.md) — read it before making changes. `CLAUDE.md` points at it.
