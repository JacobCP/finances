#!/usr/bin/env bash
# Drop the git histories composer leaves inside vendor/ when it installs from
# source. Safe to run any time; does nothing on a machine that got dist zips.
#
#   bash scripts/prune-vendor-histories.sh
#
# Why there are any: every dist URL on Packagist is an api.github.com zipball,
# and a Claude cloud session reaches GitHub through tools rather than raw HTTP —
# the API answers 403 for every repository, this one included. So --prefer-dist
# falls back to cloning each package from source. The install is fine, git being
# allowed where the API is not. What it leaves is 148 full histories, and the
# PHPUnit family committed .phar tool binaries for years: sebastian/complexity
# is 12M of code behind 120M of history. vendor/ lands at 4.6G instead of 1.1G,
# which is the difference between running one app in a sandbox and several.
#
# Safe because nothing here develops those packages, and composer does not read
# these directories to decide whether a package is installed — a later
# `composer install` is still a no-op. It does read them to *change* one: a
# package installed from source is updated with git inside its directory, and
# with the history gone every `composer update` stopped at "The .git directory
# is missing". So each pruned package is recorded as installed from dist, which
# composer updates by replacing the directory (falling back to source again).
#
# Called from two places, which between them cover every way vendor/ is filled:
# scripts/agent-setup.sh after a fresh install, and composer.json's
# post-update-cmd, because `composer update` and `composer require` re-clone
# and would otherwise put the 3.5G back with nothing saying so.
set -uo pipefail
cd "$(dirname "$0")/.."

[ -d vendor ] || exit 0

# Every run, not only one that pruned: a vendor/ pruned before this existed
# needs it too, and it changes nothing the second time.
php -r '
  $f = "vendor/composer/installed.json";
  $j = json_decode((string) @file_get_contents($f), true);
  if (! isset($j["packages"])) { exit; }
  foreach ($j["packages"] as &$p) {
    if (($p["installation-source"] ?? "") === "source" && isset($p["dist"])) {
      $p["installation-source"] = "dist";
    }
  }
  file_put_contents($f, json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
'

before=$(find vendor -maxdepth 3 -name .git -type d -prune | wc -l)
[ "$before" -eq 0 ] && exit 0

find vendor -maxdepth 3 -name .git -type d -prune -exec rm -rf {} + 2>/dev/null

echo "· dropped $before vendor git histories ($(du -sh vendor | cut -f1) left)"
