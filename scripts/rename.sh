#!/usr/bin/env bash
# Turn the starter into your app.
#
#   scripts/rename.sh "Acme Dispatch"
#
# Normally you never type this: agent-setup.sh runs it for you on a new clone,
# using the repository's own name, so the name you gave GitHub becomes the name
# in the app. Run it by hand when you want a display name the repository name
# does not give you.
#
# Everything it changes is a leftover a grep can find. What it deliberately
# leaves alone is the Message example — which model your app needs is a
# decision, not a label — so it prints that as the work that remains.
#
# Naming is re-runnable: it sets the name to whatever you pass, over and over.
# Clearing the placeholder landing page happens once and then never again.
set -euo pipefail
cd "$(dirname "$0")/.."

name="${1:-}"
case "$name" in
  "")
    echo "usage: scripts/rename.sh \"Your App Name\"" >&2
    exit 1 ;;
  *[!A-Za-z0-9\ .-]*)
    echo "rename: letters, digits, spaces, dots and hyphens only." >&2
    echo "        The name is written into .env, composer.json and a Blade view," >&2
    echo "        and a quote or an ampersand breaks one of the three." >&2
    exit 1 ;;
esac

# Lowercase with hyphens: the form composer.json wants.
slug=$(printf '%s' "$name" | tr '[:upper:] ' '[:lower:]-' | tr -cd 'a-z0-9-')

# The charset above already rules these out; escaping them anyway means loosening
# the charset later cannot quietly turn a name into a sed instruction.
name_sed=$(printf '%s' "$name" | sed -e 's/[&\\]/\\&/g')

changed=0
say() { echo "  ✓ $*"; changed=1; }

# Apply a sed program, and report only if the file actually moved. That is what
# makes every naming step below safe to run again with a different name.
edit() { # edit <label> <file> <sed program>
  [ -f "$2" ] || return 0
  local before after
  before=$(cat "$2")
  sed -i "$3" "$2"
  after=$(cat "$2")
  [ "$before" = "$after" ] || say "$1"
}

echo "Renaming to \"$name\" ($slug)"

# --- the name ---------------------------------------------------------------

# .env may not exist yet — agent-setup.sh copies it from .env.example — so this
# works whether you rename before or after the first setup.
for f in .env .env.example; do
  edit "$f: APP_NAME" "$f" "s|^APP_NAME=.*\$|APP_NAME=\"$name_sed\"|"
done

edit "sidebar wordmark" resources/views/components/app-logo.blade.php \
  "s|\(font-semibold\">\)[^<]*\(</span>\)|\1$name_sed\2|"

# An app is never published, so the vendor half is a placeholder either way —
# but leaving laravel/livewire-starter-kit there is how a rename looks unfinished.
edit "composer.json: name and description" composer.json \
  "s|^    \"name\": \".*\",\$|    \"name\": \"app/$slug\",|
   s|^    \"description\": \".*\",\$|    \"description\": \"$name_sed\",|"

# --- the placeholder landing page -------------------------------------------

# The page, the route that renders it and the test that asserts it are one
# change; if the page is gone, all three already happened.
if [ -f resources/views/welcome.blade.php ]; then
  rm resources/views/welcome.blade.php

  # `/` is named `home` and the auth layouts link to it, so the name has to
  # survive. Sending it to the dashboard is enough: that route's auth middleware
  # bounces a guest to the login page.
  start=$(grep -n "^Route::get('/', function () {\$" routes/web.php | cut -d: -f1)
  if [ -n "${start:-}" ] && [ "$(sed -n "$((start + 2))p" routes/web.php)" = "})->name('home');" ]; then
    {
      head -n "$((start - 1))" routes/web.php
      echo "Route::redirect('/', '/dashboard')->name('home');"
      tail -n "+$((start + 3))" routes/web.php
    } >routes/web.php.tmp && mv routes/web.php.tmp routes/web.php
  else
    echo "  ! routes/web.php no longer has the stock '/' route — point it somewhere yourself" >&2
  fi

  # ExampleTest asserted that `/` returns 200, which it no longer does.
  rm -f tests/Feature/ExampleTest.php
  cat >tests/Feature/HomeTest.php <<'PHP'
<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomeTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_home_route_leads_to_the_dashboard(): void
    {
        $this->get('/')->assertRedirect('/dashboard');
    }
}
PHP

  say "deleted welcome.blade.php, redirected /, replaced ExampleTest with HomeTest"

  cat <<'MSG'

Left for you: the example domain, a worked example of a thing that moves
through states. Reshape it into your domain, or delete it. It reaches further
than it looks, and the last three are the ones that bite:

  app/Models/Message.php, its migration, app/Enums/MessageStatus.php
  app/Services/Sms.php, app/Jobs/SendMessage.php
  app/Notifications/MessageFailed.php
  app/Filament/Resources/Messages/, app/Policies/MessagePolicy.php
  resources/views/livewire/messages/
  tests/Feature/MessagesTest.php, tests/Feature/MessageFailedNotificationTest.php
  routes/web.php, database/seeders/, README.md, DEPLOY.md

  app/Providers/AppServiceProvider.php   binds Sms. Delete the service and
                                         leave this and the app stops booting,
                                         with every check still green.
  config/services.php + .env.example     the twilio.* keys. `composer remove
                                         twilio/sdk` needs the network, so the
                                         package outlives the code that used it.
Once app/Models/Message.php is gone, scripts/guard.sh fails on anything of it
left behind, and on resources/css/tokens.css still being the placeholder.
MSG
fi

[ "$changed" -eq 1 ] || echo "  Already named that."
