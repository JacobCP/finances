#!/usr/bin/env bash
# Rules that used to live only in AGENTS.md, checked instead of trusted.
#
# A written rule needs a human to notice when it is broken. A check tells you.
# Anything in AGENTS.md that a few lines of grep can decide belongs here, and
# the AGENTS.md line should then point at this script rather than ask nicely.
# Each rule says what it is and why above its own banner, so this header does
# not list them and cannot fall out of date with them.
#
# Every rule sets fail=1 and carries on, so one run reports all of them.
# Run by `composer check` and by CI. Exits non-zero on a violation.
set -uo pipefail
cd "$(dirname "$0")/.."

fail=0

# The only two files allowed to name a colour outright, each for a stated
# reason. This used to be a debt list as well, carrying the starter kit's own
# auth screens, layouts and dashboard; they are on tokens now. Nothing else
# belongs here — if a screen you are writing wants a colour, the answer is a
# token in resources/css/tokens.css, not another line below.
GRANDFATHERED=(
  # The design system itself. Hex values are the point.
  resources/css/tokens.css
  # Filament generates an eleven-shade ramp from a seed colour, so the panel
  # needs literal hex. The values carry a comment naming the token they match.
  app/Providers/Filament/AdminPanelProvider.php
)

# --- 1. the design system is the only source of colour and type --------------

# A raw hex value or a Tailwind palette utility (text-zinc-600) anywhere else is
# a hole in the design system, and the screen after it will drift further.

skip=$(mktemp)
trap 'rm -f "$skip"' EXIT
for f in "${GRANDFATHERED[@]}"; do printf '%s:\n' "$f" >>"$skip"; done

found=$(grep -rnE '#[0-9a-fA-F]{3,8}\b|\b(text|bg|border|ring|fill|stroke|from|via|to)-(slate|gray|zinc|neutral|stone|red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose)-(50|[1-9]00|950)\b' \
          resources/views resources/css app 2>/dev/null \
          | grep -vFf "$skip" || true)

if [ -n "$found" ]; then
  echo "✗ colour outside resources/css/tokens.css — use a token name, not a hex value or a shade number:"
  echo "$found" | sed 's/^/    /'
  echo "    (if this file is inherited starter-kit markup, tokenise it rather than"
  echo "     adding it to GRANDFATHERED in scripts/guard.sh)"
  fail=1
else
  echo "✓ colour and type come from tokens.css"
fi

# --- 2. --font-* belongs to Tailwind's @theme, never to raw CSS --------------

# Tailwind reads `--font-x` inside @theme and emits a `font-x` utility that
# resolves the same variable. Define `--font-x` as a plain custom property
# somewhere else and it wins the cascade, the theme entry resolves to itself,
# and the font falls back with nothing logged. The tokens are `--type-*` for
# exactly this reason; the @theme block is where the two names meet.
#
# awk, not grep, because "inside @theme" needs brace depth, and because the
# namespace is discussed in a comment in tokens.css that must not be flagged.

raw_fonts=$(awk '
  FNR == 1 { depth = 0; themedepth = 0; incomment = 0 }
  {
    line = ""; i = 1
    while (i <= length($0)) {
      if (incomment) {
        p = index(substr($0, i), "*/")
        if (p == 0) { i = length($0) + 1 } else { incomment = 0; i += p + 1 }
      } else {
        p = index(substr($0, i), "/*")
        if (p == 0) { line = line substr($0, i); i = length($0) + 1 }
        else { line = line substr($0, i, p - 1); incomment = 1; i += p + 1 }
      }
    }

    if (line ~ /@theme/) themedepth = depth + 1

    if (line ~ /--font-[A-Za-z0-9_-]+[ \t]*:/ && !(themedepth > 0 && depth >= themedepth))
      printf "%s:%d:%s\n", FILENAME, FNR, $0

    depth += gsub(/{/, "{", line)
    depth -= gsub(/}/, "}", line)
    if (themedepth > 0 && depth < themedepth) themedepth = 0
  }
' $(find resources/css -name '*.css' | sort) 2>/dev/null)

if [ -n "$raw_fonts" ]; then
  echo "✗ raw --font-* custom property — Tailwind owns that namespace:"
  echo "$raw_fonts" | sed 's/^/    /'
  echo "    Name the token --type-* in tokens.css, then map it inside the @theme"
  echo "    block (--font-display: var(--type-display)). A raw --font-* outside"
  echo "    @theme cancels the theme entry that reads it and the font silently"
  echo "    falls back."
  fail=1
else
  echo "✓ --font-* appears only inside @theme"
fi

# --- 3. .env.example lists every key the app's own config reads --------------

# .env.example is the setup checklist for a new deployment, so a key added to
# config/ and not to it becomes a production boot with a silent null. A
# commented-out `# KEY=` counts as listed: that is how the file marks a key you
# only set when you opt into the thing behind it.
#
# Laravel's nine stock config files are excluded. Their env() reads are the
# framework's whole driver matrix — beanstalkd, dynamodb, papertrail, sqlsrv —
# eighty-odd keys for drivers this app never boots, and listing them would bury
# the twenty a deployment actually sets. Add a key of your own to one of these
# and delete its line here so the check can see the file.
STOCK_CONFIG=(
  config/app.php
  config/auth.php
  config/cache.php
  config/database.php
  config/filesystems.php
  config/logging.php
  config/mail.php
  config/queue.php
  config/session.php
)

owned=$(find config -name '*.php' | sort)
for f in "${STOCK_CONFIG[@]}"; do
  owned=$(printf '%s\n' "$owned" | grep -vxF "$f" || true)
done

unlisted=""
if [ -n "$owned" ]; then
  for key in $(printf '%s\n' "$owned" | xargs grep -hoE "env\(['\"][A-Z0-9_]+['\"]" 2>/dev/null \
                 | sed -E "s/.*['\"]([A-Z0-9_]+)['\"]/\1/" | sort -u); do
    grep -qE "^[[:space:]]*#?[[:space:]]*${key}=" .env.example || unlisted="$unlisted $key"
  done
fi

if [ -n "$unlisted" ]; then
  echo "✗ read by config/ but missing from .env.example:$unlisted"
  echo "    Add each one to .env.example in this change — commented out (# KEY=)"
  echo "    if a deployment only sets it when it opts into the service. That file"
  echo "    is the checklist; a key that is not on it boots as null."
  fail=1
else
  echo "✓ .env.example lists every key config/ reads"
fi

# --- 4. assets come from this app's build, never a third-party host ----------

# The starter used to pull its three typefaces from a font CDN. On a network
# that does not allow that host — CI, an offline laptop, this project's own
# cloud sandbox — the request fails, every page quietly renders in system
# fonts, and `composer shot` reports a failure on every screen that has
# nothing to do with the screen. The design system is then a thing you can
# only see when the internet agrees.
#
# npm has the fonts, and everything else a page needs, and Vite fingerprints
# it into public/build where @vite can serve it. So a stylesheet or a script
# from somewhere else is the bug, not the convenience.
#
# rel="preload" is deliberately not listed: preloading an asset this app built
# is fine, and it is the CDN that is being ruled out, not the tag.

# Two clauses, and both halves were got wrong first time round.
#
# A preconnect or dns-prefetch only ever points at somebody else, so the tag
# alone is the violation. A stylesheet or a script is different: the tag is
# fine and the *host* is the problem, so an earlier version that flagged every
# rel="stylesheet" also flagged the local one Filament emits on /admin. A rule
# that fires on the correct thing is a rule someone deletes.
#
# Matched a line at a time rather than a tag at a time, because the tag that
# started this was written across four lines with the rel= on its own — which
# is also why the URL clause cannot require a tag on the same line, and so has
# to step around ordinary links to other sites.
remote=$(grep -rnE 'rel=["'"'"'](preconnect|dns-prefetch)["'"'"']|(href|src)[[:space:]]*=[[:space:]]*["'"'"'](https?:)?//' \
          resources/views 2>/dev/null \
          | grep -vE '<a[[:space:]]|navlist\.item|<x-|href=["'"'"']#' || true)

if [ -n "$remote" ]; then
  echo "✗ a Blade view loads an asset from outside this app's own build:"
  echo "$remote" | sed 's/^/    /'
  echo "    Install it (npm install, then @import it from resources/css/app.css)"
  echo "    so Vite builds it into public/build and @vite puts it on the page. A"
  echo "    render-time request to another host fails on a restricted network and"
  echo "    the page degrades with nothing logged."
  fail=1
else
  echo "✓ assets come from this app's own build"
fi

# --- 5 and 6. once the example is replaced, none of it is left behind --------

# Both rules wait for the Message model to go: until then the example is
# supposed to be here, and so is its placeholder look. They say they skipped
# rather than print a ✓, because a ✓ for a check that did not run is the thing
# guard-selftest.sh exists to prevent.

EXAMPLE='\b(MessageStatus|MessagePolicy|MessageFactory|MessageResource|MessageForm|MessagesTable|MessageFailed|SendMessage)\b|App\\Models\\Message\b|\bMessage::class\b|livewire/messages|messages\.index'

if [ -f app/Models/Message.php ]; then
  echo "– rules 5 and 6 skipped: the Message example is still here"
else
  # 5. Example code that outlived the model. A view still importing a deleted
  # class is unreachable until somebody routes to it, and then it is a 500 —
  # with every test green, because nothing tests a page nobody links to.
  leftovers=$(grep -rnE "$EXAMPLE" app resources routes database tests config 2>/dev/null || true)
  if [ -n "$leftovers" ]; then
    echo "✗ the Message example is gone but parts of it are not:"
    echo "$leftovers" | sed 's/^/    /'
    echo "    Delete them, or reshape them into your domain under a new name."
    fail=1
  else
    echo "✓ nothing of the Message example is left"
  fi

  # 6. The placeholder look outliving the example. tokens.css ships plain on
  # purpose, so an app's look gets decided rather than inherited.
  if grep -q 'PLACEHOLDER' resources/css/tokens.css 2>/dev/null; then
    echo "✗ resources/css/tokens.css is still the starter's placeholder"
    echo "    Set this app's own look from its brief (.specs/), then replace the"
    echo "    header with what the direction is and why."
    fail=1
  else
    echo "✓ tokens.css describes this app's own look"
  fi
fi

# --- 7. Filament hands a closure its query by name, not by type --------------

# Filament fills a closure's parameters by their names: `$query`, `$record`,
# `$data`, `$state`. A type alone is not enough. `fn (Builder $q)` in
# ->query(), ->modifyQueryUsing() or a tab gets a blank builder from the
# container instead, and the error lands far away ("newQueryWithoutRelationships()
# on null"). The Builder is the one a grep can decide; the rule holds for all.

# Only a closure handed straight to Filament: inside it, Eloquent's own
# ->where(function (Builder $q) ...) passes by position, and any name is fine.
misnamed=$(grep -rnE '(query|modifyQueryUsing)\(\s*(static\s+)?(fn|function)\s*\(\s*Builder \$[A-Za-z_]+' app/Filament 2>/dev/null \
             | grep -vE '(fn|function)\s*\(\s*Builder \$query\b' || true)

if [ -n "$misnamed" ]; then
  echo "✗ a Filament closure takes its Builder under a name other than \$query:"
  echo "$misnamed" | sed 's/^/    /'
  echo "    Filament injects by parameter name. Rename it \$query."
  fail=1
else
  echo "✓ Filament closures name their Builder \$query"
fi

exit "$fail"
