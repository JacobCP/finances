#!/usr/bin/env node
/**
 * Screenshot the running app at phone and desktop widths so the agent can
 * look at what it built instead of guessing.
 *
 *   node scripts/shot.mjs                     # BASE_URL, or http://localhost:3000
 *   node scripts/shot.mjs / /login /dashboard # several paths in one pass
 *   node scripts/shot.mjs --dark /            # force the dark palette
 *   node scripts/shot.mjs --allow-redirect /  # accept landing on another path
 *
 * To shoot signed-in pages, set SHOT_LOGIN to the login path and give it an
 * account that exists in your development database:
 *
 *   SHOT_LOGIN=/login SHOT_EMAIL=test@example.com SHOT_PASSWORD=password \
 *     node scripts/shot.mjs /dashboard
 *
 * Writes .shots/<path>--<width>.png and prints the file list. Read the PNGs.
 * Any console error or failed request on the page is printed too — a screenshot
 * that looks fine while the console is red is still a broken page.
 */
import { chromium } from "playwright";
import { mkdir, rm } from "node:fs/promises";
import { existsSync } from "node:fs";
import path from "node:path";

const VIEWPORTS = [
  { name: "375", width: 375, height: 812, mobile: true },
  { name: "1440", width: 1440, height: 900, mobile: false },
];

const argv = process.argv.slice(2);
const dark = argv.includes("--dark");
const full = argv.includes("--full");
const allowRedirect = argv.includes("--allow-redirect");
const paths = argv.filter((a) => !a.startsWith("--"));
const base = (process.env.BASE_URL || "http://localhost:3000").replace(/\/$/, "");
const targets = paths.length ? paths : ["/"];
const outDir = ".shots";

const slug = (p) => (p.replace(/^\//, "").replace(/[/?=&]/g, "-") || "home");

const login = {
  path: process.env.SHOT_LOGIN,
  email: process.env.SHOT_EMAIL,
  password: process.env.SHOT_PASSWORD,
};

/** Signs in once per browser context, so the session cookie covers every shot. */
async function signIn(context) {
  const page = await context.newPage();
  await page.goto(`${base}${login.path}`, { waitUntil: "networkidle" });
  await page.fill('input[type="email"], input[name="email"]', login.email);
  await page.fill('input[type="password"], input[name="password"]', login.password);
  await Promise.all([
    page.waitForURL((url) => !url.pathname.endsWith(login.path), { timeout: 15_000 }),
    page.click('button[type="submit"]'),
  ]);
  await page.close();
}

/**
 * Playwright wants the Chromium it downloaded itself, and that download comes
 * from cdn.playwright.dev — a host some networks block outright, this
 * project's own cloud sandbox among them. There the download fails, the
 * failure is quiet, and the first shot of the session dies at launch telling
 * you to run the install command that just failed.
 *
 * Machines like that usually have a Chromium anyway, so look for one before
 * giving up. Point SHOT_CHROME at a binary to skip the guessing. A version
 * gap between Playwright and the browser it drives is fine for screenshots;
 * having no browser at all is not.
 */
const CHROMIUMS = [
  process.env.SHOT_CHROME,
  "/opt/pw-browsers/chromium", // Claude Code's cloud sandbox ships this one
  "/usr/bin/chromium",
  "/usr/bin/chromium-browser",
  "/usr/bin/google-chrome",
].filter(Boolean);

async function launch() {
  try {
    return await chromium.launch();
  } catch (missing) {
    for (const executablePath of CHROMIUMS) {
      if (!existsSync(executablePath)) continue;
      try {
        const browser = await chromium.launch({ executablePath });
        console.error(`· playwright has no browser of its own; using ${executablePath}`);
        return browser;
      } catch {
        // Present but unusable. Keep looking rather than reporting this one.
      }
    }
    console.error(
      `shot: no usable Chromium.\n` +
        `      Playwright's own download failed or was never run, and none of\n` +
        `      ${CHROMIUMS.join(", ")}\n` +
        `      could be launched. Install one with \`npx playwright install chromium\`,\n` +
        `      or set SHOT_CHROME to a Chromium binary this machine already has.\n`,
    );
    throw missing;
  }
}

await rm(outDir, { recursive: true, force: true });
await mkdir(outDir, { recursive: true });

const browser = await launch();
const written = [];
let problems = 0;

for (const vp of VIEWPORTS) {
  const context = await browser.newContext({
    // Chromium keeps its own trust store, so on a TLS-inspecting network
    // (NetFree, corporate proxies) web fonts and other third-party assets fail
    // with ERR_CERT_AUTHORITY_INVALID and the page renders in fallback fonts.
    // This is a local screenshot tool pointed at your own dev server.
    ignoreHTTPSErrors: true,
    viewport: { width: vp.width, height: vp.height },
    deviceScaleFactor: 2,
    isMobile: vp.mobile,
    hasTouch: vp.mobile,
    colorScheme: dark ? "dark" : "light",
  });

  if (login.path && login.email && login.password) {
    try {
      await signIn(context);
    } catch (e) {
      console.error(`✗ sign-in at ${login.path} failed — ${e.message}`);
      problems++;
    }
  }

  for (const p of targets) {
    const page = await context.newPage();
    const noise = [];
    page.on("console", (m) => m.type() === "error" && noise.push(`console: ${m.text()}`));
    page.on("pageerror", (e) => noise.push(`pageerror: ${e.message}`));
    page.on("requestfailed", (r) =>
      noise.push(`requestfailed: ${r.url()} — ${r.failure()?.errorText}`),
    );

    const url = `${base}${p.startsWith("/") ? p : `/${p}`}`;
    try {
      const res = await page.goto(url, { waitUntil: "networkidle", timeout: 30_000 });
      if (res && res.status() >= 400) noise.push(`http ${res.status()}`);

      // The file is about to be named after the path you asked for. If the app
      // sent us somewhere else — a guard redirecting /login to the dashboard,
      // say — the image would be evidence for a page nobody looked at. Say so
      // rather than writing a confidently mislabelled screenshot.
      if (!allowRedirect) {
        const tidy = (s) => s.replace(/\/+$/, "") || "/";
        const asked = tidy((p.startsWith("/") ? p : `/${p}`).split(/[?#]/)[0]);
        const landed = tidy(new URL(page.url()).pathname);
        if (asked !== landed) {
          noise.push(
            `asked for ${asked} but landed on ${landed} — this image is not ${asked} ` +
              `(--allow-redirect if that is what you meant)`,
          );
        }
      }
    } catch (e) {
      console.error(`✗ ${url} — ${e.message}`);
      problems++;
      await page.close();
      continue;
    }

    // Lazy images load when scrolled into view, and nothing scrolls here: below
    // the fold, or in a sideways carousel, they come out blank, and whoever
    // reads the shot reports a broken page. Load them all before shooting.
    await page.evaluate(() => {
      const imgs = [...document.images];
      for (const i of imgs) if (i.loading === "lazy") i.loading = "eager";
      const loaded = imgs.map(
        (i) =>
          i.complete ||
          new Promise((r) => {
            i.addEventListener("load", r, { once: true });
            i.addEventListener("error", r, { once: true });
          }),
      );
      return Promise.race([Promise.all(loaded), new Promise((r) => setTimeout(r, 10_000))]);
    });

    const file = path.join(outDir, `${slug(p)}--${vp.name}${dark ? "-dark" : ""}.png`);
    await page.screenshot({ path: file, fullPage: full });
    written.push(file);

    // Horizontal overflow is the single most common mobile bug. Catch it here
    // rather than hoping it shows up in the image.
    if (vp.mobile) {
      const overflow = await page.evaluate(
        () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
      );
      if (overflow > 1) noise.push(`overflows horizontally by ${overflow}px at 375`);
    }

    if (noise.length) {
      problems += noise.length;
      console.error(`! ${url} @${vp.name}`);
      for (const n of noise) console.error(`    ${n}`);
    }

    await page.close();
  }

  await context.close();
}

await browser.close();

for (const f of written) console.log(f);
if (!written.length) {
  console.error(`\nNothing captured. Is the dev server up at ${base}?`);
  process.exit(1);
}
if (problems) {
  console.error(`\n${problems} problem(s) above — fix these before reading the images as "fine".`);
  process.exit(1);
}
