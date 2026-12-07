#!/usr/bin/env node
// Exit 0 when node_modules matches package-lock.json, 1 when it does not.
//
// scripts/agent-setup.sh used to gate the install on `[ -d node_modules ]`,
// which is the mistake vendor_is_current() already exists to prevent, made a
// second time in the same file: a node_modules primed from somewhere else — a
// baked image, a restored cache, a checkout that predates a dependency — is a
// directory, so the install was skipped and packages added since were simply
// never there.
//
// That is not hypothetical. It is how the three @fontsource packages went
// missing: e06b314 added them to package.json, added resources/css/fonts.css,
// and added that file as a Vite entry, all at once. A node_modules from before
// it satisfied `[ -d node_modules ]` forever after, so the build could not
// resolve the font imports and three SelfHostedAssetsTest cases went red on a
// clean tree — reporting a missing Vite manifest entry, which names neither npm
// nor the packages actually absent.
//
// npm writes node_modules/.package-lock.json to describe the tree it installed.
// Comparing that against package-lock.json is the npm analogue of comparing
// vendor/composer/installed.json against composer.lock, and it is what the
// composer path here already does.
//
// Takes an optional root directory, which is how scripts/setup-selftest.sh
// points it at a fixture instead of the repo.
import { existsSync, readFileSync } from 'node:fs'
import { join } from 'node:path'

const root = process.argv[2] ?? '.'

const read = (p) => {
    try {
        return JSON.parse(readFileSync(join(root, p), 'utf8'))
    } catch {
        return null
    }
}

const stale = (why) => {
    process.stderr.write(`node_modules is stale: ${why}\n`)
    process.exit(1)
}

const lock = read('package-lock.json')
const installed = read('node_modules/.package-lock.json')

if (!lock) stale('package-lock.json is missing or unreadable')
if (!installed) stale('npm has not recorded an install here')

const have = installed.packages ?? {}

for (const [path, want] of Object.entries(lock.packages ?? {})) {
    // The root project describes this repo, not a dependency of it.
    if (path === '') continue

    // Platform-specific binaries — 68 of the 153 entries in this lock file are
    // esbuild and rollup builds for machines nobody here is running. Exactly
    // one is ever installed, so requiring them all would report stale forever
    // and reinstall on every session, which is its own kind of broken.
    if (want.optional) continue

    const got = have[path]
    if (!got) stale(`${path} is in the lock file but was never installed`)
    if (got.version !== want.version) {
        stale(`${path} is ${got.version}, the lock file asks for ${want.version}`)
    }
    // Recorded and on disk are different claims, and a half-deleted tree makes
    // only the second one false.
    if (!existsSync(join(root, path))) stale(`${path} is recorded but not on disk`)
}
