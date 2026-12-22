// @ts-check
const fs = require('fs');
const path = require('path');
const { test, expect } = require('@playwright/test');

/**
 * Anchor Compliance — what call-tracking scripts rely on.
 *
 *   - Original phone numbers come back on a marketing opt-out (numbers.js)
 *     and stay back while the visitor is opted out.
 *   - The contract above `var api` in frontend.js: detection from <head>,
 *     the ready event, has() as the CURRENT grant, a change event for every
 *     change of effective state including the strict -> opt-out relax.
 *   - Anchor Call Tracking's Web Storage keys are deleted on the opt-out.
 *
 * The fixture page (bin/e2e-seed.sh) is served with a phone number block
 * and a fake swap script added to it on the way to the browser. The swap
 * script is printed already neutralized as `marketing`, exactly as the
 * blocker prints a CallTrackingMetrics tag, so it only runs once the
 * runtime grants marketing.
 */

const SEED_PATH = path.join(__dirname, '.seed.json');
const POSTURE_ENDPOINT = /anchor-compliance(\/|%2F)v1(\/|%2F)posture/;
const ORIGINAL = '(555) 123-4567';
const SWAPPED = '(555) 999-0000';

/** @type {{ compliance_page_url: string }} */
let seed;

test.beforeAll(() => {
  if (!fs.existsSync(SEED_PATH)) {
    throw new Error('Missing e2e/.seed.json — run `npm run env:seed` first.');
  }
  seed = JSON.parse(fs.readFileSync(SEED_PATH, 'utf8'));
});

const FIXTURE = [
  `<p id="cmp-ph">Call us: ${ORIGINAL}</p>`,
  `<a id="cmp-tel" href="tel:+15551234567">${ORIGINAL}</a>`,
  // For the review-round cases: an icon before a number, other text beside
  // a number, and a link a swap script replaces whole.
  '<p id="cmp-icon-wrap"><span id="cmp-icon">*</span>Office: (555) 222-3333</p>',
  '<p id="cmp-total">Total: $10. Call (555) 444-5555</p>',
  '<div id="cmp-link-wrap"><a id="cmp-tel2" href="tel:+15556667777">(555) 666-7777</a></div>',
  // A stand-in for a call-tracking swap: edits one text node in place and
  // REPLACES the link's text node, so both restore paths are exercised.
  '<script type="text/plain" data-anchor-consent="marketing">',
  'window.__swaps = 0;',
  'window.__swap = function () {',
  "  var p = document.getElementById('cmp-ph'), a = document.getElementById('cmp-tel');",
  `  p.firstChild.nodeValue = 'Call us: ${SWAPPED}';`,
  "  a.setAttribute('href', 'tel:+15559990000');",
  `  a.replaceChild(document.createTextNode('${SWAPPED}'), a.firstChild);`,
  '  window.__swaps++;',
  '};',
  'window.__swap();',
  '</script>',
].join('\n');

/** Serves the fixture page with the phone block added after <body>. */
async function withPhoneFixture(page) {
  await page.route((url) => url.href.split('#')[0] === seed.compliance_page_url, async (route) => {
    const response = await route.fetch();
    const html = (await response.text()).replace(/<body[^>]*>/, (m) => `${m}\n${FIXTURE}`);
    await route.fulfill({ response, body: html });
  });
}

/** Records every consent event the document receives. */
async function recordEvents(page) {
  await page.addInitScript(() => {
    window.__events = [];
    const log = (type) => (e) => window.__events.push({
      type,
      marketing: e.detail.categories.marketing,
      consentId: e.detail.consentId,
      posture: e.detail.posture,
      has: window.AnchorConsent ? window.AnchorConsent.has('marketing') : null,
    });
    document.addEventListener('anchor-consent-change', log('change'));
    document.addEventListener('anchor-consent-ready', log('ready'));
  });
}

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

async function shown(page) {
  return page.evaluate(() => ({
    text: document.getElementById('cmp-ph').textContent,
    link: document.getElementById('cmp-tel').textContent,
    href: document.getElementById('cmp-tel').getAttribute('href'),
  }));
}

test.describe('US visitor whose numbers a call-tracking script swaps', () => {
  test.use({ timezoneId: 'Europe/Berlin', extraHTTPHeaders: { 'CF-IPCountry': 'US' } });

  test.beforeEach(async ({ page }) => {
    await page.route(/youtube\.com|ytimg\.com|googlevideo\.com/, (route) => route.abort());
  });

  test('rejecting puts the original numbers back and keeps them there', async ({ page }) => {
    await withPhoneFixture(page);
    await recordEvents(page);
    const release = await holdPosture(page);
    const answered = page.waitForResponse((r) => POSTURE_ENDPOINT.test(r.url()));

    const response = await page.goto(seed.compliance_page_url);
    const html = await response.text();
    expect(html.indexOf('AnchorCompliancePostureConfig'), 'Detection signal is printed in <head>.')
      .toBeLessThan(html.indexOf('</head>'));

    // Before the posture answer: a cached strict page, nothing granted yet.
    await page.waitForFunction(() => window.__events.some((e) => e.type === 'ready'));
    expect(await page.evaluate(() => window.AnchorConsent.has('marketing'))).toBe(false);
    expect(await page.evaluate(() => window.AnchorConsent.version)).toBe(2);
    expect(await shown(page)).toEqual({ text: `Call us: ${ORIGINAL}`, link: ORIGINAL, href: 'tel:+15551234567' });

    // The relax grants marketing, notifies, and the swap script runs.
    release();
    await answered;
    await page.waitForFunction(() => window.__swaps === 1);
    expect(await page.evaluate(() => window.AnchorConsent.has('marketing'))).toBe(true);
    expect(await shown(page)).toEqual({ text: `Call us: ${SWAPPED}`, link: SWAPPED, href: 'tel:+15559990000' });
    const relax = (await page.evaluate(() => window.__events)).filter((e) => e.type === 'change');
    expect(relax).toEqual([{ type: 'change', marketing: true, consentId: null, posture: 'optout', has: true }]);

    // Anchor Call Tracking wrote its storage while marketing was granted.
    await page.evaluate(() => {
      localStorage.setItem('anchor_attr', '{}');
      localStorage.setItem('anchor_visitor', 'v1');
      localStorage.setItem('anchor_pool_client1', '{}');
      localStorage.setItem('site_unrelated', 'keep');
      sessionStorage.setItem('anchor_pv', '{}');
    });

    // 3.54.2: the opt-out banner has no opt-out link of its own; the
    // sale/share opt-out is in the preference center behind Customize.
    await expect(page.locator('#anchor-cmp-banner [data-anchor-action="reject-all"]')).toBeHidden();
    await page.click('#anchor-cmp-banner [data-anchor-action="customize"]');
    const optOut = page.locator('#anchor-cmp-prefs [data-anchor-action="reject-all"]');
    await expect(optOut).toHaveText('Do Not Sell or Share My Personal Information');
    await optOut.click();
    await expect.poll(() => shown(page), { timeout: 1000 })
      .toEqual({ text: `Call us: ${ORIGINAL}`, link: ORIGINAL, href: 'tel:+15551234567' });

    const events = (await page.evaluate(() => window.__events)).filter((e) => e.type === 'change');
    expect(events).toHaveLength(2);
    expect(events[1].marketing).toBe(false);
    expect(events[1].has).toBe(false);
    expect(typeof events[1].consentId).toBe('string');

    const left = await page.evaluate(() => ({
      local: Object.keys(localStorage).sort(),
      session: Object.keys(sessionStorage).sort(),
    }));
    // Other scripts' keys (here WooCommerce's cart hash) are left alone.
    expect(left.local.filter((k) => k.indexOf('anchor_') === 0)).toEqual([]);
    expect(left.local).toContain('site_unrelated');
    expect(left.session).not.toContain('anchor_pv');
    expect(left.session).toContain('anchor_cmp_posture');

    // The swap script tries again: the original comes back within the loop.
    await page.evaluate(() => window.__swap());
    await expect.poll(() => shown(page), { timeout: 1000 })
      .toEqual({ text: `Call us: ${ORIGINAL}`, link: ORIGINAL, href: 'tel:+15551234567' });
    expect(await page.evaluate(() => window.AnchorComplianceNumbers.guarding())).toBe(true);

    // Granting marketing again stops the loop; a swap then stays.
    await page.evaluate(() => window.AnchorConsent.accept());
    expect(await page.evaluate(() => window.AnchorComplianceNumbers.guarding())).toBe(false);
    await page.evaluate(() => window.__swap());
    await page.waitForTimeout(600);
    expect((await shown(page)).link).toBe(SWAPPED);
    // Paragraph text, link text and link href.
    expect(await page.evaluate(() => window.AnchorConsent.restoreNumbers())).toBe(3);
    expect((await shown(page)).link).toBe(ORIGINAL);
  });

  test('a consented page still publishes the detection signal, settled by the server', async ({ page }) => {
    const answered = page.waitForResponse((r) => POSTURE_ENDPOINT.test(r.url()));
    await page.goto(seed.compliance_page_url);
    await answered;
    await page.click('#anchor-cmp-banner [data-anchor-action="customize"]');
    await page.click('#anchor-cmp-prefs [data-anchor-action="reject-all"]');

    let asked = 0;
    page.on('request', (r) => { if (POSTURE_ENDPOINT.test(r.url())) { asked++; } });
    await page.goto(seed.compliance_page_url);
    const signal = await page.evaluate(() => ({
      deferred: window.AnchorCompliancePosture.deferred,
      result: window.AnchorCompliancePosture.result,
      marketing: window.AnchorConsent.has('marketing'),
    }));
    expect(signal).toEqual({ deferred: false, result: { posture: 'optout', known: true, server: true }, marketing: false });
    expect(asked).toBe(0);
  });
});

test.describe('how a swap script changed the page', () => {
  test.use({ timezoneId: 'Europe/Berlin', extraHTTPHeaders: { 'CF-IPCountry': 'US' } });

  test.beforeEach(async ({ page }) => {
    await page.route(/youtube\.com|ytimg\.com|googlevideo\.com/, (route) => route.abort());
    await withPhoneFixture(page);
    await page.goto(seed.compliance_page_url);
    await page.waitForFunction(() => window.__swaps === 1); // relaxed: marketing granted
  });

  /** Lets the MutationObserver see the last DOM change. */
  const settle = (page) => page.evaluate(() => new Promise((r) => setTimeout(r, 30)));

  test('a sibling removed before the swap does not lose the slot', async ({ page }) => {
    await page.evaluate(() => document.getElementById('cmp-icon').remove());
    await settle(page);
    await page.evaluate(() => {
      const p = document.getElementById('cmp-icon-wrap');
      p.replaceChild(document.createTextNode('Office: (555) 999-1111'), p.firstChild);
    });
    await settle(page);
    await page.evaluate(() => window.AnchorConsent.reject());
    await expect(page.locator('#cmp-icon-wrap')).toHaveText('Office: (555) 222-3333');
  });

  test('a link replaced whole gets its href and its text back', async ({ page }) => {
    await page.evaluate(() => {
      const old = document.getElementById('cmp-tel2');
      const a = document.createElement('a');
      a.id = 'cmp-tel2';
      a.href = 'tel:+15550001111';
      a.textContent = '(555) 000-1111';
      old.parentNode.replaceChild(a, old);
    });
    await settle(page);
    await page.evaluate(() => window.AnchorConsent.reject());
    await expect(page.locator('#cmp-tel2')).toHaveText('(555) 666-7777');
    await expect(page.locator('#cmp-tel2')).toHaveAttribute('href', 'tel:+15556667777');
  });

  test('only the number is restored; other text in the node keeps its change', async ({ page }) => {
    await page.evaluate(() => {
      document.getElementById('cmp-total').firstChild.nodeValue = 'Total: $20. Call (555) 999-8888';
    });
    await settle(page);
    await page.evaluate(() => window.AnchorConsent.reject());
    await expect(page.locator('#cmp-total')).toHaveText('Total: $20. Call (555) 444-5555');
  });

  test('numbers in subtrees that left the page are forgotten', async ({ page }) => {
    const before = await page.evaluate(() => window.AnchorComplianceNumbers.size());
    for (let round = 0; round < 5; round++) {
      await page.evaluate(() => {
        const box = document.createElement('div');
        box.className = 'cmp-rerender';
        for (let i = 0; i < 20; i++) {
          const p = document.createElement('p');
          p.textContent = `Line ${i}: (555) 300-${String(1000 + i)}`;
          box.appendChild(p);
        }
        document.querySelectorAll('.cmp-rerender').forEach((el) => el.remove());
        document.body.appendChild(box);
      });
      await settle(page);
    }
    // Only the last render's 20 numbers are still on the page.
    expect(await page.evaluate(() => window.AnchorComplianceNumbers.size())).toBe(before + 20);
  });
});

test.describe('preferences open while the region is unknown', () => {
  test.use({ timezoneId: 'Europe/Berlin', extraHTTPHeaders: { 'CF-IPCountry': 'US' } });

  test('a late relax updates the toggles the visitor did not touch', async ({ page }) => {
    await page.route(/youtube\.com|ytimg\.com|googlevideo\.com/, (route) => route.abort());
    const release = await holdPosture(page);
    const answered = page.waitForResponse((r) => POSTURE_ENDPOINT.test(r.url()));
    await page.goto(seed.compliance_page_url);
    await page.click('.anchor-cmp-link[data-anchor-action="open-preferences"]');
    await expect(page.locator('#anchor-cmp-prefs')).toBeVisible();

    const toggle = (cat) => `#anchor-cmp-prefs [data-anchor-category="${cat}"]`;
    // The visitor turns analytics on and off again: touched, now off.
    await page.evaluate((sel) => { const el = document.querySelector(sel); el.click(); el.click(); }, toggle('analytics'));

    release();
    await answered;
    await page.waitForFunction(() => window.AnchorConsent.has('marketing'));
    expect(await page.locator(toggle('marketing')).isChecked()).toBe(true);
    expect(await page.locator(toggle('functional')).isChecked()).toBe(true);
    expect(await page.locator(toggle('analytics')).isChecked(), 'An edited toggle keeps its value.').toBe(false);
  });
});

test.describe('the timezone relax is announced too', () => {
  // No country header: the server answers "unknown" and the timezone tier
  // relaxes this New York visitor.
  test.use({ timezoneId: 'America/New_York' });

  test('fires the change event for the relax', async ({ page }) => {
    await page.route(/youtube\.com|ytimg\.com|googlevideo\.com/, (route) => route.abort());
    await recordEvents(page);
    await page.goto(seed.compliance_page_url);
    await page.waitForFunction(() => window.AnchorConsent && window.AnchorConsent.has('marketing'));
    const changes = (await page.evaluate(() => window.__events)).filter((e) => e.type === 'change');
    expect(changes).toEqual([{ type: 'change', marketing: true, consentId: null, posture: 'optout', has: true }]);
  });
});
