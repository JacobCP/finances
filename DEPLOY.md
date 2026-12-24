# Deploying

**[Laravel Cloud](https://laravel.com/cloud)**, on the $5/month Starter plan.
Unlimited applications and environments, custom domains and TLS included, and
compute that hibernates to zero cost while an app is idle — which is the shape
you want when you run a dozen small apps that are mostly asleep. The first
deploy is one guided command; every one after it is a `git push`.

Re-check the plans before committing money; the figures here were right in
August 2026.

## Install the CLI, once per machine

The Cloud CLI is not on Packagist — you clone it and alias it. Put it somewhere
permanent, because the alias points at wherever you left it:

    gh repo clone laravel/cloud-cli ~/tools/cloud-cli
    cd ~/tools/cloud-cli && composer install
    echo "alias cloud=\"php $HOME/tools/cloud-cli/cloud\"" >> ~/.bashrc
    source ~/.bashrc
    cloud auth

If `composer install` refuses because the CLI's lock file wants a newer PHP,
run `composer update` in that directory instead: its `composer.json` accepts 8.3,
only the lock file does not.

Zsh writes to `~/.zshrc` instead. `cloud auth` opens a browser once and keeps a
token, so both steps are per machine, not per app.

## First deployment

From the app's repository root:

    cloud ship

**This one is interactive.** It creates the application, attaches resources,
sets the environment and deploys, asking as it goes — budget five minutes and
have these four answers ready. Every deployment after it is a `git push`.

1. **Database — Postgres.** This is the one real difference from development,
   which runs on SQLite. Cloud injects the connection variables for the cluster
   it attaches, `DB_CONNECTION` included, so there is nothing to set. No application
   code changes; the migrations are plain Blueprint and run on both. CI runs the
   suite against Postgres 18 as well as SQLite so a dialect difference fails a
   pull request instead of a deploy. Choose **Postgres 18** to match, in the
   region nearest your users, and the **Custom** preset rather than Dev: Dev
   keeps only one day of backups, and Prod never sleeps. Compute 0.25–1, hibernation
   after 300 seconds and 7 retention days is Dev's cost with Prod's backups.
2. **Environment variables** — walk `.env.example` top to bottom; it is the
   checklist. Cloud already injects `APP_KEY`, `APP_ENV`, `APP_DEBUG`,
   `LOG_CHANNEL` and the `DB_*` connection, and underlines any custom line
   that overrides one: delete those rather than repeat them.
3. **Deploy command** — just the migrations:

       php artisan migrate --force

   Cloud caches config, routes and views during its own build, and flags
   `config:cache`, `route:cache` and `view:cache` here as against its
   practice, so leave them out.
4. **PHP version** — Cloud starts a new environment on its newest PHP. Keep it
   on one that CI's matrix tests (`.github/workflows/ci.yml`); if Cloud has
   moved past it, add the new version to the matrix first.

## Every deployment after that

Push to the branch the environment tracks. **Push-to-deploy is on by default**,
and releases are zero-downtime: the new build comes up before the old one is
drained. Nothing to configure and no GitHub Action to write.

## A live URL for every pull request

Under *Settings → Preview environments*, add an automation. Cloud then builds an
isolated environment for each pull request — its own compute and its own
database, both scaled to zero — comments the URL on the PR, redeploys it on new
commits, and destroys it when the PR is merged or closed.

Two things to know. Previews **do not inherit** the target environment's
variables, by design, so production secrets cannot leak into one; set what a
preview needs on the automation itself. And on Starter you get previews from a
single target environment, which for one production branch is all you need.

## The queue

`QUEUE_CONNECTION=database` works, but Cloud has managed queues — one per
environment and up to three workers on Starter — which is less to think about
than a worker process you supervise yourself, and it wakes for a job while the
app sleeps. On the environment's canvas: **Add compute → Managed queue**, then
deploy. It needs `aws/aws-sdk-php`, which nothing in the code mentions, so keep
it in `composer.json`. Cloud sets `QUEUE_CONNECTION=cloud` itself: a custom
`QUEUE_CONNECTION` line overrides that, so delete one if it is there. Anything that calls another
service (email, and later the bank feeds) belongs on a queue rather than in a
request. So **every environment needs a worker, preview environments
included**: without one, queued email and syncs never run.

## The scheduler and the bank feeds

Bank feeds sync every four hours from Laravel's scheduler (`bank:sync` in
`routes/console.php`), which queues one job per connection. Turn on the
**scheduler** for the environment (Cloud: the app cluster's settings, "Scheduler")
as well as a queue worker, or nothing syncs except by Sync now.

The same scheduler fetches the day's CAD/USD rate from the Bank of Canada
each evening (`rates:fetch`), for the combined CAD/USD views in Reports. It
needs no key. On a new environment run `php artisan rates:fetch` once with a
worker up: the first fetch goes back to the earliest entry, so charts of
past months have their rates.

Plaid needs `PLAID_CLIENT_ID`, `PLAID_SECRET` and `PLAID_ENV` (`sandbox`, then
`production` once Plaid approves it). Banks that sign in on their own site
open in a pop-up on a computer; to connect them from a phone, they also
need `PLAID_REDIRECT_URI` set to `APP_URL/connections` and the same address
under Allowed redirect URIs in Plaid's dashboard. SimpleFIN needs nothing set.
Access tokens are encrypted with `APP_KEY`: rotate it only with
`APP_PREVIOUS_KEYS`, or every bank has to be connected again.

## Files

Files linked to transactions go to the disk named by `FILES_DISK` (`local` by
default). A Cloud deploy does not keep the local disk, so attach a **private**
bucket to the environment and set `FILES_DISK` to its disk name. (Buckets are
read through `league/flysystem-aws-s3-v3`; keep it in `composer.json`.) Never a
public one: these are statements and receipts.

## Backups

Backups are a setting on the database cluster, not something you get by
default: point-in-time recovery for the retention days typed in when it was
created, and only one on the Dev preset. Zero turns it off. Check or change it
with the **Settings** button in the cluster's Backups section, under *Organization →
Resources → Databases*. That is a real
backup, unlike the SQLite file in development, which nothing backs up for you.
Restore one on purpose, once, before you need to.

## What this costs

- Laravel Cloud Starter: $5/month, including $5 of usage. Idle apps on flex
  compute cost nothing while they sleep.
- Resend: free up to 3,000 emails/month.
- Twilio: per message.

## If you would rather own the server

[Laravel Forge](https://forge.laravel.com) plus a VPS — about $12–20/month for
Forge covering unlimited servers, plus $5–12 for the box. You get root, so
anything Cloud does not support is yours to install; you also get the patching,
the TLS renewals, and your own backup verification. The setup is roughly: point
Forge at a Hetzner or DigitalOcean server and let it provision, create the site
against this repo, enable Quick Deploy, paste `.env.example`'s keys into Forge's
environment editor, put the four commands above into the deploy script after
`composer install`, add a daemon running `php artisan queue:work --tries=3`, and
enable the free Let's Encrypt certificate.

Choose it when you need the box, not to save money — at these sizes it costs
more than Cloud and takes half an hour per app instead of one command.
