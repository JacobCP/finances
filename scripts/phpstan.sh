#!/usr/bin/env bash
# Static analysis, plus the small dance needed to have a copy of it.
#
#   bash scripts/phpstan.sh          # analyse (this is what composer check runs)
#   bash scripts/phpstan.sh ensure   # just fetch it, used by agent-setup.sh
#
# phpstan/phpstan ships as a phar and is the one package here with no git
# source. Everywhere else that is a detail; in a Claude cloud session it is the
# whole problem. Composer's dist URLs are api.github.com zipballs, that API
# answers 403 for every repository in such a session, and every other package
# falls back to cloning from git — this one has nothing to fall back to. So
# `composer install` fails outright, and since agent-setup.sh runs it under
# `set -e`, a fresh clone ends with no database, no assets and no explanation.
#
# The release asset is reachable where the API is not, so fetch that instead.
# composer.json `replace`s phpstan/phpstan so composer never tries, and
# larastan — which does have a git source — installs normally and is read from
# vendor/ by the phar.
#
# Keep VERSION in step with what larastan/larastan requires; a phar much older
# or newer than the extension expects fails loudly at startup, which is the
# right way round. The filename carries the version for the same reason — cache
# it as plain phpstan.phar and bumping VERSION is a silent no-op on every
# machine that already fetched the old one.
set -euo pipefail
cd "$(dirname "$0")/.."

VERSION=2.2.13
PHAR="tools/phpstan-${VERSION}.phar"
URL="https://github.com/phpstan/phpstan/releases/download/${VERSION}/phpstan.phar"

if [ ! -f "$PHAR" ]; then
  mkdir -p tools
  echo "· fetching phpstan ${VERSION}"
  # Not fatal on its own: a machine that cannot reach the release asset should
  # still finish setting up. The analyse below is what goes red, and it says why.
  curl -fsSL --retry 3 -o "$PHAR.part" "$URL" && mv "$PHAR.part" "$PHAR" || {
    rm -f "$PHAR.part"
    echo "phpstan: could not download ${URL}" >&2
    echo "         Static analysis is the one check that will not run." >&2
    [ "${1:-}" = "ensure" ] && exit 0
    exit 1
  }
fi

[ "${1:-}" = "ensure" ] && exit 0

exec php "$PHAR" analyse --no-progress "$@"
