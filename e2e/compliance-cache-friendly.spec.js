// @ts-check
const fs = require('fs');
const path = require('path');
const { test, expect } = require('@playwright/test');

/**
 * Anchor Compliance — cache-friendly mode (advanced.cache_friendly, default on).
 *
 * The server prints ONE strict page for every undecided visitor, whatever
 * their country, so a full-page cache can replay it. The runtime then asks
 * GET anchor-compliance/v1/posture and relaxes strict -> opt-out only for a
 * visitor the edge header puts outside the strict set.
 *
 * Each test sends CF-IPCountry on every request (the page AND the posture
 * call), which is exactly what Kinsta's edge does. The page response must be
 * the shared strict page anyway — that is what makes this a faithful stand-in
 * for a cache hit: the HTML ignores the header, only the posture answer uses
 * it. The browser timezone is deliberately set to the OPPOSITE region in
 * each test, to prove the server's answer (not the timezone tier) decides.
 *
 * Same fixture as compliance-banner.spec.js (bin/e2e-seed.sh): one page with
 * a YouTube iframe the blocker gates as `marketing`.
 */

const SEED_PATH = path.join(__dirname, '.seed.json');
const COOKIE_NAME = 'anchor_consent';
const POSTURE_ENDPOINT = /anchor-compliance(\/|%2F)v1(\/|%2F)posture/;

/** @type {{ compliance_page_url: string }} */
let seed;

test.beforeAll(() => {
  if (!fs.existsSync(SEED_PATH)) {
    throw new Error('Missing e2e/.seed.json — run `npm run env:seed` first.');
  }
  seed = JSON.parse(fs.readFileSync(SEED_PATH, 'utf8'));
  if (!seed.compliance_page_url) {
    throw new Error('Seed has no compliance_page_url — re-run `npm run env:seed`.');
  }
});

test.beforeEach(async ({ page }) => {
  // Keep the suite hermetic: an activated embed must not reach YouTube.
  await page.route(/youtube\.com|ytimg\.com|googlevideo\.com/, (route) => route.abort());
});

/** Every Consent Mode `update` pushed to the dataLayer, in order. */
async function consentUpdates(page) {
  return page.evaluate(() => (window.dataLayer || [])
    .filter((a) => a && a[0] === 'consent' && a[1] === 'update')
    .map((a) => a[2]));
}

/**
 * Records when each Consent Mode command reaches the dataLayer, in ms since
 * navigation start, so the relax can be compared with wait_for_update.
 */
async function recordConsentTimes(page) {
  await page.addInitScript(() => {
    window.__cmpTimes = [];
    const dl = [];
    const push = dl.push;
    dl.push = function (...items) {
      for (const a of items) {
        if (a && a[0] === 'consent') {
          window.__cmpTimes.push({ cmd: a[1], ad: a[2] && a[2].ad_storage, at: Math.round(performance.now()) });
        }
      }
      return push.apply(this, items);
    };
    window.dataLayer = dl;
  });
}

/** Loads the fixture page, returning the document response. */
async function visit(page) {
  const [posture, response] = await Promise.all([
    page.waitForResponse((r) => POSTURE_ENDPOINT.test(r.url())),
    page.goto(seed.compliance_page_url),
  ]);
  return { response, posture };
}

/** The shared-page invariants every undecided visitor's HTML must satisfy. */
async function expectSharedStrictPage(page, response) {
  const cacheControl = response.headers()['cache-control'] || '';
  expect(cacheControl, 'The undecided page must stay cacheable.').not.toContain('no-store');

  const html = await response.text();
  expect(html).toContain("gtag('consent','default',");
  expect(html).toMatch(/"ad_storage":"denied"/);
  expect(html).toContain('window.AnchorCompliancePostureConfig=');
  expect(html).toMatch(/<iframe[^>]+data-anchor-consent="marketing"/);

  const data = await page.evaluate(() => ({
    posture: window.AnchorComplianceData.posture,
    deferred: window.AnchorComplianceData.postureDeferred,
  }));
  expect(data).toEqual({ posture: 'strict', deferred: true });
}

test.describe('US visitor on the shared strict page', () => {
  test.use({
    timezoneId: 'Europe/Berlin', // a strict timezone: only the server answer can relax this
    extraHTTPHeaders: { 'CF-IPCountry': 'US' },
  });

  test('relaxes to the opt-out notice, unblocks the gated embed and grants Consent Mode', async ({ page, context }) => {
    const { response, posture } = await visit(page);
    await expectSharedStrictPage(page, response);

    expect(await posture.json()).toEqual({ posture: 'optout', known: true });
    expect(posture.headers()['cache-control']).toContain('no-store');
    // Every ask carries its own query string, so a host cache that ignores
    // no-store can never hand one visitor's answer to the next.
    expect(new URL(posture.url()).searchParams.get('_acmp')).toMatch(/^[a-z0-9]{8,}$/);

    const banner = page.locator('#anchor-cmp-banner');
    await expect(banner).toBeVisible();
    await expect(page.locator('#anchor-cmp')).toHaveClass(/anchor-cmp--notice/);
    await expect(page.locator('#anchor-cmp')).not.toHaveClass(/anchor-cmp--gate/);
    await expect(banner).toHaveAttribute('aria-modal', 'false');

    // The blocked marketing iframe came back to life.
    const frame = page.locator('iframe.cmp-e2e-youtube');
    await expect(frame).toHaveAttribute('src', /youtube\.com\/embed/);

    const updates = await consentUpdates(page);
    expect(updates.length).toBeGreaterThan(0);
    expect(updates[0].ad_storage).toBe('granted');
    expect(updates[0].analytics_storage).toBe('granted');

    const state = await page.evaluate(() => window.AnchorConsent.get());
    expect(state.marketing).toBe(true);

    // Provisional only: no choice was made, so nothing is written.
    const cookies = await context.cookies();
    expect(cookies.find((c) => c.name === COOKIE_NAME)).toBeUndefined();
  });

  test('a later page in the session reuses the opt-out answer without asking again', async ({ page }) => {
    await visit(page);
    await expect(page.locator('iframe.cmp-e2e-youtube')).toHaveAttribute('src', /youtube\.com\/embed/);

    const asked = [];
    page.on('request', (r) => { if (POSTURE_ENDPOINT.test(r.url())) { asked.push(r.url()); } });
    await page.goto(seed.compliance_page_url);
    await expect(page.locator('iframe.cmp-e2e-youtube')).toHaveAttribute('src', /youtube\.com\/embed/);
    const early = await page.evaluate(() => window.AnchorCompliancePosture && window.AnchorCompliancePosture.early);
    expect(early, 'The cached answer grants straight from <head>.').toBe(true);
    expect(asked).toEqual([]);
  });
});

test.describe('EU visitor on the shared strict page', () => {
  test.use({
    timezoneId: 'America/New_York', // an opt-out timezone: must NOT outrank a known strict country
    extraHTTPHeaders: { 'CF-IPCountry': 'DE' },
  });

  test('stays behind the strict gate with every tag blocked', async ({ page, context }) => {
    const { response, posture } = await visit(page);
    await expectSharedStrictPage(page, response);

    expect(await posture.json()).toEqual({ posture: 'strict', known: true });

    const banner = page.locator('#anchor-cmp-banner');
    await expect(banner).toBeVisible();
    await expect(banner).toHaveAttribute('aria-modal', 'true');
    await expect(page.locator('#anchor-cmp')).toHaveClass(/anchor-cmp--gate/);

    const frame = page.locator('iframe.cmp-e2e-youtube');
    await expect(frame).toHaveAttribute('data-anchor-src', /youtube\.com\/embed/);
    expect(await frame.getAttribute('src')).toBeNull();

    expect(await consentUpdates(page)).toEqual([]);
    const state = await page.evaluate(() => window.AnchorConsent.get());
    expect(state.analytics).toBe(false);
    expect(state.marketing).toBe(false);

    const cookies = await context.cookies();
    expect(cookies.find((c) => c.name === COOKIE_NAME)).toBeUndefined();
  });
});

test.describe('US visitor signalling GPC on a cached page', () => {
  test.use({
    timezoneId: 'America/New_York',
    extraHTTPHeaders: { 'CF-IPCountry': 'US' },
  });

  test('gets the opt-out notice but never a marketing or analytics grant', async ({ page, context }) => {
    // GPC visible to the browser only, as on a cache hit warmed by a request
    // without Sec-GPC (a Sec-GPC request itself is sent no-store).
    await page.addInitScript(() => {
      Object.defineProperty(Navigator.prototype, 'globalPrivacyControl', { get: () => true, configurable: true });
    });

    const { response, posture } = await visit(page);
    await expectSharedStrictPage(page, response);
    expect(await posture.json()).toEqual({ posture: 'optout', known: true });

    // The marketing embed stays blocked.
    const frame = page.locator('iframe.cmp-e2e-youtube');
    // GPC on an opt-out page is recorded as the visitor's opt-out at once,
    // which closes the banner (same as an uncached opt-out page); the GPC
    // notice was built into it first.
    await expect(page.locator('.anchor-cmp-gpc-notice')).toHaveCount(1);
    await expect(page.locator('#anchor-cmp-banner')).toBeHidden();
    await expect(frame).toHaveAttribute('data-anchor-src', /youtube\.com\/embed/);
    expect(await frame.getAttribute('src')).toBeNull();

    // No Consent Mode update ever granted ads or analytics.
    for (const update of await consentUpdates(page)) {
      expect(update.ad_storage).toBe('denied');
      expect(update.ad_user_data).toBe('denied');
      expect(update.ad_personalization).toBe('denied');
      expect(update.analytics_storage).toBe('denied');
    }
    expect(await page.evaluate(() => window.AnchorCompliancePosture.early)).toBe(false);

    const state = await page.evaluate(() => window.AnchorConsent.get());
    expect(state.marketing).toBe(false);
    expect(state.analytics).toBe(false);

    // Same as an uncached opt-out page: GPC is recorded as the visitor's
    // opt-out (functional kept, analytics + marketing off).
    await expect.poll(async () => (await context.cookies()).some((c) => c.name === COOKIE_NAME)).toBe(true);
    const raw = (await context.cookies()).find((c) => c.name === COOKIE_NAME).value;
    const cats = JSON.parse(Buffer.from(raw.replace(/-/g, '+').replace(/_/g, '/'), 'base64').toString('utf8')).cats;
    expect(cats).not.toContain('marketing');
    expect(cats).not.toContain('analytics');
  });

  test('a request that carries Sec-GPC is never cacheable', async ({ page }) => {
    await page.setExtraHTTPHeaders({ 'CF-IPCountry': 'US', 'Sec-GPC': '1' });
    const response = await page.goto(seed.compliance_page_url);
    expect(response.headers()['cache-control'] || '').toContain('no-store');
  });
});

test.describe('host with no country header (e.g. SiteGround)', () => {
  // No CF-IPCountry at all: the posture route answers unknown, the default
  // unknown_fallback is strict, so only the timezone tier can relax.

  test.describe('US timezone', () => {
    test.use({ timezoneId: 'America/Chicago' });

    test('relaxes through the timezone tier and remembers it for the session', async ({ page, context }) => {
      await recordConsentTimes(page);
      const { response, posture } = await visit(page);
      await expectSharedStrictPage(page, response);
      expect(await posture.json()).toEqual({ posture: 'strict', known: false });

      await expect(page.locator('#anchor-cmp')).toHaveClass(/anchor-cmp--notice/);
      await expect(page.locator('#anchor-cmp')).not.toHaveClass(/anchor-cmp--gate/);
      await expect(page.locator('iframe.cmp-e2e-youtube')).toHaveAttribute('src', /youtube\.com\/embed/);
      expect((await page.evaluate(() => window.AnchorConsent.get())).marketing).toBe(true);

      const first = await page.evaluate(() => window.__cmpTimes);
      const def = first.find((t) => t.cmd === 'default');
      const upd = first.find((t) => t.cmd === 'update' && t.ad === 'granted');
      expect(upd, 'a granted update is pushed').toBeTruthy();
      console.log(`[timing] no-geo host, first page: default at ${def.at} ms, granted update at ${upd.at} ms (+${upd.at - def.at} ms)`);
      expect((await context.cookies()).find((c) => c.name === COOKIE_NAME)).toBeUndefined();

      // Next page: the runtime remembered the decision, so <head> grants at
      // once and the server is not asked again.
      const asked = [];
      page.on('request', (r) => { if (POSTURE_ENDPOINT.test(r.url())) { asked.push(r.url()); } });
      await page.goto(seed.compliance_page_url);
      await expect(page.locator('iframe.cmp-e2e-youtube')).toHaveAttribute('src', /youtube\.com\/embed/);
      expect(asked).toEqual([]);
      expect(await page.evaluate(() => window.AnchorCompliancePosture.early)).toBe(true);
      const second = await page.evaluate(() => window.__cmpTimes);
      const def2 = second.find((t) => t.cmd === 'default');
      const upd2 = second.find((t) => t.cmd === 'update' && t.ad === 'granted');
      console.log(`[timing] no-geo host, later page: default at ${def2.at} ms, granted update at ${upd2.at} ms (+${upd2.at - def2.at} ms)`);
      expect(upd2.at - def2.at).toBeLessThan(50);
    });

    test('a GPC visitor gets no analytics or marketing grant', async ({ page }) => {
      await page.addInitScript(() => {
        Object.defineProperty(Navigator.prototype, 'globalPrivacyControl', { get: () => true, configurable: true });
      });
      const { posture } = await visit(page);
      expect(await posture.json()).toEqual({ posture: 'strict', known: false });
      await expect(page.locator('#anchor-cmp-banner')).toBeVisible();

      const frame = page.locator('iframe.cmp-e2e-youtube');
      await expect(frame).toHaveAttribute('data-anchor-src', /youtube\.com\/embed/);
      expect(await frame.getAttribute('src')).toBeNull();
      for (const update of await consentUpdates(page)) {
        expect(update.ad_storage).toBe('denied');
        expect(update.analytics_storage).toBe('denied');
      }
      const state = await page.evaluate(() => window.AnchorConsent.get());
      expect(state.marketing).toBe(false);
      expect(state.analytics).toBe(false);
    });
  });

  test.describe('European timezone', () => {
    test.use({ timezoneId: 'Europe/Paris' });

    test('stays strict', async ({ page }) => {
      const { posture } = await visit(page);
      expect(await posture.json()).toEqual({ posture: 'strict', known: false });
      await expect(page.locator('#anchor-cmp-banner')).toHaveAttribute('aria-modal', 'true');
      await expect(page.locator('#anchor-cmp')).toHaveClass(/anchor-cmp--gate/);
      expect(await page.locator('iframe.cmp-e2e-youtube').getAttribute('src')).toBeNull();
      expect(await consentUpdates(page)).toEqual([]);
    });
  });
});

test.describe('timing on a host that passes the country header (Kinsta)', () => {
  test.use({ timezoneId: 'Europe/Berlin', extraHTTPHeaders: { 'CF-IPCountry': 'US' } });

  test('the granted update lands from <head> as soon as the posture answer arrives', async ({ page }) => {
    await recordConsentTimes(page);
    await visit(page);
    await expect(page.locator('iframe.cmp-e2e-youtube')).toHaveAttribute('src', /youtube\.com\/embed/);
    const times = await page.evaluate(() => window.__cmpTimes);
    const def = times.find((t) => t.cmd === 'default');
    const upd = times.find((t) => t.cmd === 'update' && t.ad === 'granted');
    console.log(`[timing] header host, first page: default at ${def.at} ms, granted update at ${upd.at} ms (+${upd.at - def.at} ms)`);
    expect(await page.evaluate(() => window.AnchorCompliancePosture.early)).toBe(true);
  });
});

test.describe('choices made while the posture answer is still pending', () => {
  test.use({ timezoneId: 'Europe/Berlin', extraHTTPHeaders: { 'CF-IPCountry': 'US' } });

  /** Holds the posture answer until release() is called, then answers opt-out. */
  async function holdPosture(page) {
    let release;
    const released = new Promise((r) => { release = r; });
    await page.route(POSTURE_ENDPOINT, async (route) => {
      await released;
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        headers: { 'Cache-Control': 'no-store' },
        body: JSON.stringify({ posture: 'optout', known: true }),
      });
    });
    return () => release();
  }

  test('a reject with cookies blocked is never overridden by a late opt-out answer', async ({ page }) => {
    // Cookies blocked: every write is dropped, so the choice cannot persist.
    await page.addInitScript(() => {
      const desc = Object.getOwnPropertyDescriptor(Document.prototype, 'cookie');
      Object.defineProperty(Document.prototype, 'cookie', {
        configurable: true,
        get() { return desc.get.call(this); },
        set() { /* blocked */ },
      });
    });
    const release = await holdPosture(page);
    const answered = page.waitForResponse((r) => POSTURE_ENDPOINT.test(r.url()));

    await page.goto(seed.compliance_page_url);
    await page.click('.anchor-cmp-link[data-anchor-action="open-preferences"]');
    await expect(page.locator('#anchor-cmp-prefs')).toBeVisible();
    await page.click('#anchor-cmp-prefs [data-anchor-action="reject-all"]');
    expect(await page.evaluate(() => window.AnchorComplianceChoiceMade)).toBe(true);

    release();
    await answered;
    await page.waitForTimeout(2000); // past the answer and the 1.5 s banner timer

    for (const update of await consentUpdates(page)) {
      expect(update.ad_storage).toBe('denied');
      expect(update.analytics_storage).toBe('denied');
    }
    expect(await page.evaluate(() => window.AnchorCompliancePosture.early)).toBe(false);
    const state = await page.evaluate(() => window.AnchorConsent.get());
    expect(state.marketing).toBe(false);
    expect(state.analytics).toBe(false);
    expect(await page.locator('iframe.cmp-e2e-youtube').getAttribute('src')).toBeNull();
    // The panel with the "could not be saved" warning stays put.
    await expect(page.locator('#anchor-cmp-prefs')).toBeVisible();
    await expect(page.locator('#anchor-cmp-banner')).toBeHidden();
  });

  test('preferences opened during the wait stay open when the answer and the timer land', async ({ page }) => {
    const release = await holdPosture(page);
    const answered = page.waitForResponse((r) => POSTURE_ENDPOINT.test(r.url()));

    await page.goto(seed.compliance_page_url);
    await page.click('.anchor-cmp-link[data-anchor-action="open-preferences"]');
    const prefs = page.locator('#anchor-cmp-prefs');
    await expect(prefs).toBeVisible();

    await page.waitForTimeout(1800); // the 1.5 s banner timer fires
    await expect(prefs).toBeVisible();
    await expect(page.locator('#anchor-cmp-banner')).toBeHidden();

    release();
    await answered;
    // The opt-out answer still applies to the page underneath.
    await expect(page.locator('iframe.cmp-e2e-youtube')).toHaveAttribute('src', /youtube\.com\/embed/);
    await expect(page.locator('#anchor-cmp')).not.toHaveClass(/anchor-cmp--gate/);
    await expect(prefs).toBeVisible();
    await expect(page.locator('#anchor-cmp-banner')).toBeHidden();
  });
});

test.describe('audit record', () => {
  test.use({ timezoneId: 'Europe/Berlin', extraHTTPHeaders: { 'CF-IPCountry': 'US' } });

  test('the consent POST carries the posture the page showed', async ({ page }) => {
    await visit(page);
    await expect(page.locator('#anchor-cmp')).toHaveClass(/anchor-cmp--notice/);
    const [request] = await Promise.all([
      page.waitForRequest((r) => /anchor-compliance\/v1\/consent/.test(r.url()) && r.method() === 'POST'),
      page.click('#anchor-cmp-banner [data-anchor-action="accept-all"]'),
    ]);
    expect(request.postDataJSON().posture).toBe('optout');
  });
});
