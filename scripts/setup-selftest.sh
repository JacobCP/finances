#!/usr/bin/env bash
# Prove the setup fast paths can still fail.
#
# scripts/agent-setup.sh skips work whose result is already on disk, and every
# skip is a claim: that what is there is what should be there. A skip that has
# quietly stopped noticing prints nothing at all — setup "succeeds", and the
# damage surfaces much later as something unrelated. That is how a node_modules
# missing three packages reported itself as a missing Vite manifest entry.
#
# So: build a fixture tree, break one assumption at a time, and require the
# check to notice. And require it to stay quiet when nothing is wrong, because
# a check that always says stale is not a check, it is an unconditional install
# wearing one.
#
# Run by `composer check`. Exits non-zero if any check failed to fail.
set -uo pipefail
cd "$(dirname "$0")/.."

fail=0

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

# A miniature of the real thing: two packages that must be present, and one
# optional platform binary that legitimately is not.
reset() {
  rm -rf "$work/node_modules"
  mkdir -p "$work/node_modules/kept" "$work/node_modules/@scope/pkg"

  cat >"$work/package-lock.json" <<'JSON'
{
  "packages": {
    "": { "name": "fixture" },
    "node_modules/kept": { "version": "1.0.0" },
    "node_modules/@scope/pkg": { "version": "2.0.0" },
    "node_modules/@esbuild/darwin-arm64": { "version": "0.25.0", "optional": true }
  }
}
JSON

  cat >"$work/node_modules/.package-lock.json" <<'JSON'
{
  "packages": {
    "node_modules/kept": { "version": "1.0.0" },
    "node_modules/@scope/pkg": { "version": "2.0.0" }
  }
}
JSON
}

current() { node scripts/node-modules-current.mjs "$work" 2>/dev/null; }

breaks() {
  local what=$1
  if current; then
    echo "✗ setup self-test: $what"
    fail=1
  else
    echo "✓ $what"
  fi
}

# --- the healthy tree --------------------------------------------------------

# First, because every case below is only evidence if this one passes. An
# optional package absent is the normal state of any machine, not staleness.
reset
if current; then
  echo "✓ a complete tree reports current, with an optional package absent"
else
  echo "✗ setup self-test: a complete tree was reported stale"
  node scripts/node-modules-current.mjs "$work" 2>&1 | sed 's/^/      /'
  fail=1
fi

# --- the ways it should go stale ---------------------------------------------

# The @fontsource case exactly: in package.json, never installed.
reset
python3 - "$work" <<'PY'
import json, sys
p = f"{sys.argv[1]}/node_modules/.package-lock.json"
d = json.load(open(p))
del d["packages"]["node_modules/@scope/pkg"]
json.dump(d, open(p, "w"))
PY
rm -rf "$work/node_modules/@scope/pkg"
breaks "a package in the lock file that was never installed is caught"

# Recorded as installed, but the directory is gone.
reset
rm -rf "$work/node_modules/kept"
breaks "a package recorded but missing from disk is caught"

# The restored-cache case: everything present, at the wrong version.
reset
python3 - "$work" <<'PY'
import json, sys
p = f"{sys.argv[1]}/node_modules/.package-lock.json"
d = json.load(open(p))
d["packages"]["node_modules/kept"]["version"] = "0.9.0"
json.dump(d, open(p, "w"))
PY
breaks "a package at the wrong version is caught"

# A node_modules from a tarball or a copy, with no npm record in it at all.
reset
rm -f "$work/node_modules/.package-lock.json"
breaks "a tree npm never recorded an install into is caught"

# No lock file to compare against.
reset
rm -f "$work/package-lock.json"
breaks "a missing package-lock.json is caught"

# --- and current again -------------------------------------------------------

# Proves the resets above actually reset. Without it every `breaks` could be
# passing because the fixture stayed broken rather than because the check works.
reset
if current; then
  echo "✓ current again once the fixture is restored"
else
  echo "✗ setup self-test: the fixture did not come back current"
  node scripts/node-modules-current.mjs "$work" 2>&1 | sed 's/^/      /'
  fail=1
fi

exit "$fail"
