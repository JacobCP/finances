#!/usr/bin/env bash
# Prove the guards can still fail.
#
# scripts/guard.sh prints a ✓ per rule and everyone reads that as evidence. But
# a grep that has quietly stopped matching anything prints exactly the same ✓,
# for the rest of the repo's life, and nothing ever goes red to tell you. A
# check that cannot fail is not a guardrail, it is a decoration that looks like
# one — and the wrong kind of green is worse than no check at all, because it
# converts "nobody looked" into "verified".
#
# So: copy everything guard.sh reads into a scratch tree, break one rule at a
# time, and require that the guard notices — and that it is *that* rule which
# complains, so a broken rule 1 can never stand in as proof for rule 3.
#
# Adding a rule to guard.sh means adding its violation here. That is the price
# of the rule being believed.
#
# Run by `composer check`. Exits non-zero if any rule failed to fail.
set -uo pipefail
cd "$(dirname "$0")/.."

fail=0

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

# guard.sh does `cd "$(dirname "$0")/.."`, so a copy of it inside the scratch
# tree checks the scratch tree. The real working tree is never touched.
mkdir -p "$work/scripts"
cp scripts/guard.sh "$work/scripts/"
cp -r resources app config routes database tests "$work/"
cp .env.example "$work/"

run() { (cd "$work" && bash scripts/guard.sh 2>&1); }

# If the untouched copy is already failing, every "it fails on a violation"
# below would pass for the wrong reason.
baseline=$(run)
if [ $? -ne 0 ]; then
  echo "✗ guard self-test: the untouched copy already fails, so nothing below would prove anything"
  printf '%s\n' "$baseline" | sed 's/^/    /'
  exit 1
fi

# breaks <label> <needle> — the caller has already written the violation.
# Requires a non-zero exit AND that the message belongs to the rule under test.
breaks() {
  local label=$1 needle=$2 out code
  out=$(run)
  code=$?

  if [ "$code" -eq 0 ]; then
    echo "✗ guard self-test: $label"
    echo "      the guard passed something that violates the rule — the ✓ it prints"
    echo "      on a normal run is therefore not evidence of anything"
    fail=1
  elif ! printf '%s' "$out" | grep -qF "$needle"; then
    echo "✗ guard self-test: $label"
    echo "      the guard failed, but not with this rule's message, so some other"
    echo "      rule caught it and this one is still unproven"
    echo "      expected to see: $needle"
    printf '%s\n' "$out" | sed 's/^/      /'
    fail=1
  else
    echo "✓ $label"
  fi
}

# --- rule 1: colour and type come from tokens.css ----------------------------

cat >"$work/resources/views/guard-selftest.blade.php" <<'BLADE'
<div class="text-zinc-600">a palette utility outside the design system</div>
BLADE
breaks "rule 1 catches a Tailwind palette utility" \
  "✗ colour outside resources/css/tokens.css"

cat >"$work/resources/views/guard-selftest.blade.php" <<'BLADE'
<div style="color: #ab12cd">a hex value outside the design system</div>
BLADE
breaks "rule 1 catches a raw hex value" \
  "✗ colour outside resources/css/tokens.css"

rm "$work/resources/views/guard-selftest.blade.php"

# --- rule 2: --font-* belongs to Tailwind's @theme ---------------------------

printf '\n:root { --font-selftest: "Nope", sans-serif; }\n' >>"$work/resources/css/app.css"
breaks "rule 2 catches a raw --font-* outside @theme" \
  "✗ raw --font-* custom property"
cp resources/css/app.css "$work/resources/css/app.css"

# The mirror case, which is the one that rots silently: the legitimate mapping
# inside @theme must NOT be flagged, or the rule gets deleted for crying wolf.
cat >"$work/resources/css/guard-selftest.css" <<'CSS'
@theme {
  --font-selftest: var(--type-body);
}
CSS
legit=$(run)
if [ $? -ne 0 ]; then
  echo "✗ guard self-test: rule 2 flags the legitimate @theme mapping"
  printf '%s\n' "$legit" | sed 's/^/      /'
  fail=1
else
  echo "✓ rule 2 allows --font-* inside @theme"
fi
rm "$work/resources/css/guard-selftest.css"

# --- rule 3: .env.example lists every key config/ reads ----------------------

cat >"$work/config/guard_selftest.php" <<'PHP'
<?php

return ['key' => env('GUARD_SELFTEST_KEY')];
PHP
breaks "rule 3 catches a config key missing from .env.example" \
  "✗ read by config/ but missing from .env.example"

# ...and accepts it once listed, including the commented-out form the file uses
# for keys a deployment only sets when it opts in.
printf '\n# GUARD_SELFTEST_KEY=\n' >>"$work/.env.example"
listed=$(run)
if [ $? -ne 0 ]; then
  echo "✗ guard self-test: rule 3 still complains about a key that is listed"
  printf '%s\n' "$listed" | sed 's/^/      /'
  fail=1
else
  echo "✓ rule 3 accepts a key listed as '# KEY='"
fi
rm "$work/config/guard_selftest.php"
cp .env.example "$work/.env.example"

# --- rule 4: assets come from this app's own build ---------------------------

cat >"$work/resources/views/guard-selftest.blade.php" <<'BLADE'
<link
    href="https://fonts.example.com/css?family=nope:400"
    rel="stylesheet"
/>
BLADE
breaks "rule 4 catches a stylesheet from another host" \
  "✗ a Blade view loads an asset from outside this app's own build"

cat >"$work/resources/views/guard-selftest.blade.php" <<'BLADE'
<script src="https://cdn.example.com/thing.min.js"></script>
BLADE
breaks "rule 4 catches a script from another host" \
  "✗ a Blade view loads an asset from outside this app's own build"

# Single quotes are what Blade and most formatters actually emit, and the first
# version of this rule matched only double ones — so a whole spelling of the bug
# was invisible while the guard printed a tick over it.
cat >"$work/resources/views/guard-selftest.blade.php" <<'BLADE'
<link rel='stylesheet' href='https://fonts.example.com/css?family=nope'>
BLADE
breaks "rule 4 catches a single-quoted remote stylesheet" \
  "✗ a Blade view loads an asset from outside this app's own build"

# Protocol-relative: the same request with the scheme left off.
cat >"$work/resources/views/guard-selftest.blade.php" <<'BLADE'
<script src="//cdn.example.com/thing.min.js"></script>
BLADE
breaks "rule 4 catches a protocol-relative remote script" \
  "✗ a Blade view loads an asset from outside this app's own build"

# The mirror case: a link to another page is not an asset, and neither is
# preloading something this app built. Flag either and the rule gets deleted
# for crying wolf on the layouts that already do the first one.
cat >"$work/resources/views/guard-selftest.blade.php" <<'BLADE'
<a href="https://laravel.com/docs" target="_blank">the docs</a>
<link rel="preload" as="font" href="/build/assets/public-sans.woff2" />
<link rel="stylesheet" href="/build/assets/fonts-abc123.css" />
BLADE
allowed=$(run)
if [ $? -ne 0 ]; then
  echo "✗ guard self-test: rule 4 flags a link to another page, or an asset this app built"
  printf '%s\n' "$allowed" | sed 's/^/      /'
  fail=1
else
  echo "✓ rule 4 allows an outbound link and this app own stylesheet"
fi

rm "$work/resources/views/guard-selftest.blade.php"

# --- rules 5 and 6: the example replaced -------------------------------------

# Deleting only the model leaves the rest of the example behind and the
# placeholder tokens untouched — a violation of both rules at once.
#
# Once an app has replaced the example for real, there is nothing left to
# delete, and an rm here would leave the copy clean and both rules unproven.
# So in that case plant the same two violations instead: a file still naming
# the example, and the placeholder word back in tokens.css.
#
# The two are checked apart because an app can set its look before it
# replaces the example (Finances did): then the model is still here to
# delete, but the placeholder word is already gone and has to be planted.
if [ -f "$work/app/Models/Message.php" ]; then
  rm "$work/app/Models/Message.php"
else
  printf '<?php\n\nuse App\\Enums\\MessageStatus;\n' > "$work/app/Leftover.php"
fi
grep -q 'PLACEHOLDER' "$work/resources/css/tokens.css" \
  || sed -i '1s|^|/* PLACEHOLDER */\n|' "$work/resources/css/tokens.css"
breaks "rule 5 catches example code left after the model is gone" \
  "✗ the Message example is gone but parts of it are not"
breaks "rule 6 catches the placeholder look outliving the example" \
  "✗ resources/css/tokens.css is still the starter's placeholder"

# The mirror case: the example removed completely, and a look of the app's own.
# Without it, both rules could be firing on anything once the model is gone.
(cd "$work" && grep -rlE '\b(MessageStatus|MessagePolicy|MessageFactory|MessageResource|MessageForm|MessagesTable|MessageFailed|SendMessage)\b|App\\Models\\Message\b|\bMessage::class\b|livewire/messages|messages\.index' \
   app resources routes database tests config | xargs rm -f)
rm -f "$work/app/Leftover.php"
sed -i 's/PLACEHOLDER/Harbour/' "$work/resources/css/tokens.css"
replaced=$(run)
if [ $? -ne 0 ]; then
  echo "✗ guard self-test: rules 5 and 6 fail an example that was fully replaced"
  printf '%s\n' "$replaced" | sed 's/^/      /'
  fail=1
else
  echo "✓ rules 5 and 6 pass once the example is fully replaced"
fi

# Put the example back from the real tree, which nothing here has touched.
rm -rf "$work/resources" "$work/app" "$work/config" "$work/routes" "$work/database" "$work/tests"
cp -r resources app config routes database tests "$work/"

# --- rule 7: a Filament closure's Builder named anything but $query --------

mkdir -p "$work/app/Filament"
cat >"$work/app/Filament/GuardSelftest.php" <<'PHP'
<?php
$table->modifyQueryUsing(fn (Builder $q) => $q->latest());
PHP
breaks "rule 7 catches a Filament closure naming its Builder \$q" \
  "✗ a Filament closure takes its Builder under a name other than"

# ...but not Eloquent's own nested closure, which passes by position.
cat >"$work/app/Filament/GuardSelftest.php" <<'PHP'
<?php
$table->modifyQueryUsing(fn (Builder $query) => $query->where(function (Builder $q) {
    $q->whereNull('sent_at');
}));
PHP
nested=$(run)
if [ $? -ne 0 ]; then
  echo "✗ guard self-test: rule 7 flags Eloquent's nested where-closure"
  printf '%s\n' "$nested" | sed 's/^/      /'
  fail=1
else
  echo "✓ rule 7 allows Eloquent's nested closure any name"
fi
rm "$work/app/Filament/GuardSelftest.php"

# --- and green again ---------------------------------------------------------

# Proves the reverts above actually reverted. Without this a rule could be stuck
# failing and every `breaks` would pass for that reason instead of the real one.
final=$(run)
if [ $? -ne 0 ]; then
  echo "✗ guard self-test: the copy did not come back clean after the violations were removed"
  printf '%s\n' "$final" | sed 's/^/      /'
  fail=1
else
  echo "✓ clean again once the violations are removed"
fi

exit "$fail"
