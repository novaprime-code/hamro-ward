/**
 * The timing gate (docs/09 §9, `HW-E01-F07-T02`).
 *
 * §9 promised four performance and accessibility checks and for a long time
 * CI ran none. axe came first (`D-074`), then the page-weight gate (`D-109`),
 * which answers "how many bytes". This is the fourth and last: "how long".
 *
 * WHY NOT LIGHTHOUSE, WHICH THE BACKLOG ASKED FOR BY NAME. Two reasons, and
 * the second is the one that settles it.
 *
 * Lighthouse does not measure INP. It cannot: Interaction to Next Paint is
 * defined over a real person's interactions with a page, and a lab run has
 * none. What Lighthouse reports instead is Total Blocking Time, a proxy
 * chosen because it correlates with interaction latency in the field. §9 asks
 * for INP, and a browser driven through a real interaction can measure the
 * thing itself — the same `event` timing entries, carrying the same
 * `interactionId`, that Chrome computes field INP from.
 *
 * Lighthouse also models throttling rather than applying it. Its default
 * "simulated" mode loads the page unthrottled and then re-times the trace
 * through a network model. That is the right trade for scanning sites at
 * scale; here there is one site, and applying real CPU and network throttling
 * through CDP measures the machine rather than a model of it.
 *
 * So this uses the browser the other two gates already use, with the same
 * server, the same viewport and the same reporting. It is the check §9's row
 * describes; it is not the tool the backlog named, and the backlog entry says
 * so now.
 *
 * WHAT "UNDER THROTTLING" MEANS HERE. Chrome's own mid-tier mobile preset:
 * CPU slowed 4×, and Slow 4G (1.6 Mbps down, 750 Kbps up, 150 ms RTT). The
 * figures below are what this project costs under those conditions, on CI's
 * hardware, which is neither a real phone nor a real network.
 *
 * WHICH MEANS THE BUDGETS ARE A RATCHET, NOT §9'S TARGET. §9 wants LCP ≤ 2.5 s
 * and INP ≤ 200 ms at p75 on a mid Android over 4G. That is a field target
 * about real people, and no number measured in a container is evidence for or
 * against it: one run is not a p75, and a throttled x86 container is not a
 * phone. Asserting 2.5 s here would be stating the field target in a place
 * that cannot test it — the exact mistake §9 corrected when it found the
 * fonts row had never been true. So the budgets are today's measurements with
 * a little room, as the weight gate's are, and for the same reason: a ratchet
 * cannot say "this is fast enough", but it can say "this got slower", which
 * is the regression nobody was catching. §9's row keeps the field target as a
 * standing intention and now records what the lab sees.
 *
 * WHY THERE IS A FIXTURE API. See scripts/fixture-api.mjs: a page whose fetch
 * failed renders its error state, and timing that measures how fast this
 * project draws "we cannot show this right now".
 *
 * WHAT THIS GATE DOES NOT COVER. The home and ward pages. Both are
 * prerendered, so their content is decided at build time and a fixture that
 * only runs at serve time cannot reach them: they would be timed in the error
 * state they were built in. Timing them means building with the fixture up,
 * which is a second production build, and the other two gates are calibrated
 * against the build CI already makes. The ward page is the most-read page on
 * the site, so this is a real gap and not a tidy one — it is named in `09` §9
 * rather than left for someone to discover.
 */

import { spawn } from 'node:child_process';
import path from 'node:path';
import process from 'node:process';
import { fileURLToPath } from 'node:url';

import { chromium } from 'playwright';

import { startFixtureApi } from './fixture-api.mjs';

const PORT = Number(process.env.VITALS_PORT ?? 3212);
const API_PORT = Number(process.env.VITALS_API_PORT ?? 3996);
const BASE = `http://localhost:${PORT}`;

/**
 * Chrome DevTools' "Mid-tier mobile" throttling, applied rather than modelled.
 *
 * 4× is the preset Chrome picks for a mid-range Android, which is docs/01's
 * reader. Slow 4G is its companion network preset.
 */
const CPU_THROTTLE = 4;
const NETWORK = {
  offline: false,
  latency: 150,
  downloadThroughput: (1.6 * 1024 * 1024) / 8,
  uploadThroughput: (750 * 1024) / 8,
};

/**
 * The budgets, in milliseconds.
 *
 * `lcp` is a ratchet, for the reasons in the header, and it is set against
 * measurement rather than assumption. Six runs across two machines put the
 * heaviest page between 2616 and 2816 ms — CI's own figure was the fastest of
 * them, so the runner is not the slower machine this comment first assumed,
 * and the 4200 ms budget sized for that assumption had 60% headroom and would
 * have caught nothing.
 *
 * 1000 ms is about 40% over the worst figure either machine has produced since
 * `HW-E11-F02-T05` moved the report page's viewer check to the server. The
 * ratchet it replaces was 3400 ms, calibrated when that page painted at 2.6 s
 * and the rest at 0.6 s; with the slow page now at 0.7 s, a budget of 3400 ms
 * would no longer notice the whole regression it was written to catch. The
 * wider margin here than the old 20% is because the figures are small enough
 * that a busy runner's noise is a larger share of them.
 * Tight enough that a real regression fails — a page taking a fifth longer to
 * paint is not noise — and loose enough that a busy runner does not, because
 * a timing gate that fails on a neighbour's build is one people learn to
 * re-run rather than read.
 *
 * `inp` is §9's real target, and asserting it here is honest where asserting
 * the LCP one would not be. LCP under this gate is mostly network, and the
 * network is Chrome's model of a slow connection rather than one; INP is
 * mostly CPU, and the CPU is genuinely slowed 4×. Interactions measuring
 * 32-72 ms with four times the work to do is evidence about a real phone in a
 * way that a modelled 2.6 s is not.
 */
const BUDGETS = {
  lcp: 1000,
  inp: 200,
};

/**
 * The pages, and the one real interaction each offers.
 *
 * Shorter than the accessibility gate's list and for the same reason as the
 * weight gate's: these pages share their chunks, so timing twenty measures
 * the same work twenty times. What differs is the shape — the heaviest
 * document, a form, and prose — and the script, since Devanagari is the
 * site's heaviest asset and its slowest to shape.
 *
 * `interact` is given only where a page has a control a visitor can actually
 * use. INP is a question about interaction; inventing one by clicking a
 * header link on a prose page would answer a question nobody asked.
 */
const PAGES = [
  {
    path: '/ne/report',
    name: 'report, signed out (ne)',
    /*
     * The heaviest document on the site: its server component is handed all
     * 753 local levels whoever asks, so a signed-out visitor downloads the
     * whole country before being told to sign in.
     *
     * No interaction. Everything this page offers a signed-out visitor is a
     * link to somewhere else, and an interaction that ends in a navigation
     * cannot be read back — the page that would report it is gone. Hovering
     * instead measures nothing: Chrome gives an `interactionId` to pointer
     * and keyboard interactions, not to a hover, so it reports 0 ms and looks
     * like a pass.
     */
  },
  { path: '/en/report', name: 'report, signed out (en)' },
  {
    path: '/ne/account/sign-in',
    name: 'sign in (ne)',
    /*
     * Typing, not clicking. A controlled input re-renders on every keystroke,
     * so this is the interaction most likely to be slow and the one a citizen
     * does most: a click is one event, a password is twenty.
     */
    interact: async (page) => {
      const email = page.locator('input[type="email"]');

      await email.click();
      await email.type('citizen@example.com', { delay: 30 });
    },
  },
  {
    path: '/ne/account/register',
    name: 'register (ne)',
    /*
     * A radio group as well as text. Choosing a language re-renders a group
     * rather than one field, which is a different and heavier update than a
     * keystroke, and it is on the path of every citizen who makes an account.
     */
    interact: async (page) => {
      // By role, not by `[type=text]`: the field has no type attribute, and
      // a selector that silently matches nothing reports a fast 0 ms.
      const name = page.getByRole('textbox').first();

      await name.click();
      await name.type('सीता', { delay: 30 });
      // The radio a person clicks is Radix's `[role=radio]` button; the real
      // input underneath it is hidden, and Playwright refuses to click an
      // element another one covers.
      await page.getByRole('radio').last().click();
    },
  },
  { path: '/ne/privacy', name: 'privacy, prose only (ne)' },
];

function log(line = '') {
  process.stdout.write(`${line}\n`);
}

/** Start the production server and wait for it to answer. */
async function serve() {
  const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
  const child = spawn(path.join(root, 'node_modules/.bin/next'), ['start', '-p', String(PORT)], {
    cwd: root,
    env: {
      ...process.env,
      API_INTERNAL_URL: `http://127.0.0.1:${API_PORT}`,
      NEXT_PUBLIC_SITE_URL: BASE,
      HW_ADMIN_HOST: `admin.localhost:${PORT}`,
      HW_RATE_LIMIT_PER_MINUTE: '0',
    },
    stdio: ['ignore', 'pipe', 'pipe'],
  });

  const output = [];
  child.stdout.on('data', (d) => output.push(String(d)));
  child.stderr.on('data', (d) => output.push(String(d)));

  const deadline = Date.now() + 90_000;
  for (;;) {
    if (child.exitCode !== null) {
      throw new Error(`next start exited with ${child.exitCode}:\n${output.join('')}`);
    }
    try {
      await fetch(`${BASE}/ne/privacy`, { signal: AbortSignal.timeout(2_000) });
      return { child, output };
    } catch {
      if (Date.now() > deadline) {
        throw new Error(`next start did not answer within 90s:\n${output.join('')}`);
      }
      await new Promise((r) => setTimeout(r, 500));
    }
  }
}

/**
 * Largest Contentful Paint, read from the browser's own observer.
 *
 * `buffered: true` replays the entries that landed before the observer
 * existed, which for LCP is all of them: the metric is settled by the time
 * any script of ours can ask. The last entry wins, which is what LCP means —
 * the browser revises its candidate as larger content arrives.
 */
async function largestContentfulPaint(page) {
  return page.evaluate(
    () =>
      new Promise((resolve) => {
        let latest = 0;

        new PerformanceObserver((list) => {
          for (const entry of list.getEntries()) {
            latest = entry.startTime;
          }
        }).observe({ type: 'largest-contentful-paint', buffered: true });

        // LCP is not final until the page stops changing; a short settle is
        // enough here because these pages do not lazy-load content below the
        // fold. Without it the observer can answer before its first callback.
        setTimeout(() => resolve(latest), 600);
      }),
  );
}

/**
 * The slowest interaction on the page, measured the way INP is defined.
 *
 * Chrome groups the events of one interaction under an `interactionId` and
 * reports each event's duration — from the input to the next paint that
 * reflects it. Field INP is the worst of those (near-worst, on a busy page);
 * with one scripted interaction per page, the worst here is that
 * interaction's. `durationThreshold: 16` is the lowest Chrome accepts and
 * keeps a fast interaction from being reported as nothing at all.
 */
async function interactionLatency(page, interact) {
  await page.evaluate(() => {
    window.__vitalsWorst = 0;

    new PerformanceObserver((list) => {
      for (const entry of list.getEntries()) {
        if (entry.interactionId) {
          window.__vitalsWorst = Math.max(window.__vitalsWorst, entry.duration);
        }
      }
    }).observe({ type: 'event', buffered: true, durationThreshold: 16 });
  });

  await interact(page);

  // The observer is called in a task after the paint, so the last
  // interaction's entry has not necessarily arrived when `interact` returns.
  await page.waitForTimeout(500);

  return page.evaluate(() => window.__vitalsWorst);
}

async function measure(browser, entry) {
  const context = await browser.newContext({
    // docs/01's reader, and the viewport the other two gates use.
    viewport: { width: 390, height: 844 },
  });
  const page = await context.newPage();

  try {
    const cdp = await context.newCDPSession(page);

    await cdp.send('Network.enable');
    await cdp.send('Emulation.setCPUThrottlingRate', { rate: CPU_THROTTLE });
    await cdp.send('Network.emulateNetworkConditions', NETWORK);

    await page.goto(`${BASE}${entry.path}`, { waitUntil: 'load', timeout: 180_000 });

    const lcp = await largestContentfulPaint(page);
    const inp = entry.interact ? await interactionLatency(page, entry.interact) : null;

    return { lcp, inp };
  } finally {
    await context.close();
  }
}

async function main() {
  const api = await startFixtureApi(API_PORT);
  const { child, output } = await serve();
  const browser = await chromium.launch({
    executablePath: process.env.A11Y_CHROMIUM || undefined,
    args: ['--no-sandbox'],
  });

  const rows = [];

  try {
    for (const entry of PAGES) {
      rows.push({ name: entry.name, ...(await measure(browser, entry)) });
    }
  } finally {
    await browser.close();
    child.kill();
    api.close();
  }

  const ms = (value) => (value === null ? '—' : String(Math.round(value)));

  log();
  log(`  CPU throttled ${CPU_THROTTLE}x, Slow 4G, 390x844. Budgets: LCP ${BUDGETS.lcp} ms, INP ${BUDGETS.inp} ms.`);
  log();
  log(`  ${'page'.padEnd(38)}${'LCP'.padStart(8)}${'INP'.padStart(8)}`);
  log(`  ${'-'.repeat(38)}${'-'.repeat(8)}${'-'.repeat(8)}`);

  const failures = [];

  for (const row of rows) {
    log(`  ${row.name.padEnd(38)}${ms(row.lcp).padStart(8)}${ms(row.inp).padStart(8)}`);

    if (row.lcp > BUDGETS.lcp) {
      failures.push(`${row.name}: LCP ${Math.round(row.lcp)} ms over the ${BUDGETS.lcp} ms budget`);
    }

    if (row.inp !== null && row.inp > BUDGETS.inp) {
      failures.push(`${row.name}: INP ${Math.round(row.inp)} ms over the ${BUDGETS.inp} ms budget`);
    }
  }

  log();

  if (failures.length > 0) {
    for (const failure of failures) {
      log(`  FAIL  ${failure}`);
    }

    log();
    log('  Server output:');
    log(output.join(''));

    process.exitCode = 1;

    return;
  }

  log(`  ${rows.length} pages, all inside budget.`);
}

await main();
