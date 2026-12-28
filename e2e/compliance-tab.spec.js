// @ts-check
const fs = require('fs');
const path = require('path');
const { execSync } = require('child_process');
const { test, expect } = require('@playwright/test');
const { bannerAtRest } = require('./helpers/consent');

/**
 * Anchor Compliance — the `tab` layout (3.54.1 default) and the placement
 * script that keeps the banner (and the opt-in floating re-open pill) off
 * other fixed widgets.
 *
 * FIXTURE: the "CMP E2E Consent" page from bin/e2e-seed.sh (see
 * compliance-banner.spec.js). The seed stores no compliance option, so the
 * page gets the default layout, which is now `tab`.
 *
 * Widgets are fakes injected at DOMContentLoaded (top frame only): a 60x60
 * "accessibility" button bottom-left and a 60x60 "chat" bubble bottom-right,
 * both 20px from the edges, like the Anchor accessibility launcher and
 * DearDoc.
 *
 * POSTURE: America/Chicago relaxes the shared strict page to the opt-out
 * notice (the US case); Europe/Berlin keeps it strict (see
 * compliance-banner.spec.js for why).
 */

const SEED_PATH = path.join(__dirname, '.seed.json');
const COOKIE_NAME = 'anchor_consent';

/** @type {{ compliance_page_url: string }} */
let seed;

test.beforeAll(() => {
  if (!fs.existsSync(SEED_PATH)) {
    throw new Error('Missing e2e/.seed.json — run `npm run env:seed` first.');
  }
  seed = JSON.parse(fs.readFileSync(SEED_PATH, 'utf8'));
});

const WIDGETS = `
  if (window.top === window) {
    document.addEventListener('DOMContentLoaded', function () {
      function add(id, side) {
        var el = document.createElement('button');
        el.id = id;
        el.type = 'button';
        el.textContent = id;
        el.style.cssText = 'position:fixed;bottom:20px;' + side + ':20px;width:60px;height:60px;' +
          'border-radius:50%;border:0;background:#1d4ed8;color:#fff;font-size:10px;z-index:99999';
        document.body.appendChild(el);
      }
      if (!window.__noA11y) { add('fake-a11y', 'left'); }
      if (!window.__noChat) { add('fake-chat', 'right'); }
    });
  }
`;

function wpCli(args) {
  return execSync(`npx wp-env run cli wp ${args}`, { cwd: path.join(__dirname, '..'), stdio: 'pipe' }).toString();
}

function decodeConsentValue(value) {
  const b64 = value.replace(/-/g, '+').replace(/_/g, '/');
  return JSON.parse(Buffer.from(b64, 'base64').toString('utf8'));
}

async function readConsentCookie(context) {
  const hit = (await context.cookies()).find((c) => c.name === COOKIE_NAME);
  return hit ? decodeConsentValue(hit.value) : null;
}

/** Rects of the banner/pill and both fakes, plus whether any pair overlaps. */
async function layout(page, ours) {
  return page.evaluate((sel) => {
    const rect = (q) => {
      const el = document.querySelector(q);
      if (!el) { return null; }
      const r = el.getBoundingClientRect();
      return { left: r.left, right: r.right, top: r.top, bottom: r.bottom, width: r.width, height: r.height };
    };
    const hit = (a, b) => !!(a && b) && a.left < b.right && a.right > b.left && a.top < b.bottom && a.bottom > b.top;
    const me = rect(sel);
    const a11y = rect('#fake-a11y');
    const chat = rect('#fake-chat');
    return {
      me, a11y, chat,
      vw: document.documentElement.clientWidth,
      vh: window.innerHeight,
      overlaps: hit(me, a11y) || hit(me, chat),
    };
  }, ours);
}

/** Wait until placement has settled (it re-runs at 1 s and 3 s). */
async function settled(page, sel) {
  await bannerAtRest(page, sel);
  await expect.poll(async () => (await layout(page, sel)).overlaps, { timeout: 6000 }).toBe(false);
  return layout(page, sel);
}

test.describe('tab layout, US visitor (opt-out notice)', () => {
  test.use({ timezoneId: 'America/Chicago' });

  test('renders centred and compact at 1440x900', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.addInitScript(WIDGETS);
    await page.goto(seed.compliance_page_url);

    const root = page.locator('#anchor-cmp');
    await expect(root).toHaveClass(/anchor-cmp--tab/);
    await expect(root).toHaveClass(/anchor-cmp--notice/);

    const l = await settled(page, '#anchor-cmp-banner');
    const centre = (l.me.left + l.me.right) / 2;
    expect(Math.abs(centre - l.vw / 2)).toBeLessThanOrEqual(2);
    expect(l.me.width).toBeLessThanOrEqual(740);
    expect(l.me.height).toBeLessThanOrEqual(72);
    const gap = l.vh - l.me.bottom;
    expect(gap).toBeGreaterThanOrEqual(10);
    expect(gap).toBeLessThanOrEqual(20);

    // No backdrop: nothing of ours paints over the page in opt-out posture.
    const scrim = await page.evaluate(() => getComputedStyle(document.getElementById('anchor-cmp'), '::before').content);
    expect(['none', 'normal']).toContain(scrim);

    // 3.54.2: Customize + Accept only; the opt-out is in the preference
    // center (see compliance-privacy-choices.spec.js).
    await expect(page.locator('#anchor-cmp-banner [data-anchor-action="reject-all"]')).toBeHidden();
    await expect(page.locator('#anchor-cmp-banner [data-anchor-action="customize"]')).toBeVisible();
    await expect(page.locator('#anchor-cmp-banner [data-anchor-action="accept-all"]')).toBeVisible();

    // The heading is hidden visually but still names the dialog.
    await expect(page.locator('#anchor-cmp-banner')).toHaveAttribute('aria-labelledby', 'anchor-cmp-heading');
    expect(await page.locator('#anchor-cmp-heading').textContent()).toBeTruthy();
  });

  test('stays off widgets at 1440 and is lifted above them at 390x844', async ({ page }) => {
    await page.addInitScript(WIDGETS);

    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto(seed.compliance_page_url);
    await settled(page, '#anchor-cmp-banner');

    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(seed.compliance_page_url);
    const l = await settled(page, '#anchor-cmp-banner');
    expect(l.me.bottom).toBeLessThanOrEqual(Math.min(l.a11y.top, l.chat.top) - 11);
    expect(l.me.left).toBeGreaterThanOrEqual(11);
    expect(l.vw - l.me.right).toBeGreaterThanOrEqual(11);
    expect(l.me.height).toBeLessThanOrEqual(120);
  });

  test('a narrow desktop insets the strip between the corner widgets', async ({ page }) => {
    await page.setViewportSize({ width: 860, height: 700 });
    await page.addInitScript(WIDGETS);
    await page.goto(seed.compliance_page_url);
    const l = await settled(page, '#anchor-cmp-banner');
    // Sideways, not up: it still sits at the bottom edge.
    expect(l.vh - l.me.bottom).toBeLessThanOrEqual(20);
    expect(l.me.left).toBeGreaterThanOrEqual(l.a11y.right + 11);
    expect(l.me.right).toBeLessThanOrEqual(l.chat.left - 11);
  });

  test('the page outside the strip stays clickable while the banner shows', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.addInitScript(`
      if (window.top === window) {
        document.addEventListener('DOMContentLoaded', function () {
          var b = document.createElement('button');
          b.id = 'page-target';
          b.textContent = 'page button';
          b.style.cssText = 'position:fixed;left:40px;bottom:120px;z-index:1';
          b.addEventListener('click', function () { window.__pageClicks = (window.__pageClicks || 0) + 1; });
          document.body.appendChild(b);
        });
      }
    `);
    await page.goto(seed.compliance_page_url);
    await expect(page.locator('#anchor-cmp-banner')).toBeVisible();

    const box = await page.locator('#page-target').boundingBox();
    // A real pointer click at the button's coordinates: nothing of ours may
    // sit on top of it.
    await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2);
    expect(await page.evaluate(() => window.__pageClicks)).toBe(1);

    // And a click right beside the strip hits the page, not our root.
    await bannerAtRest(page);
    const strip = await page.locator('#anchor-cmp-banner').boundingBox();
    const hitId = await page.evaluate(([x, y]) => {
      const el = document.elementFromPoint(x, y);
      return el && el.closest('#anchor-cmp') ? 'ours' : 'page';
    }, [strip.x - 30, strip.y + strip.height / 2]);
    expect(hitId).toBe('page');
  });

  test('Customize, Do Not Sell (in the preference center) and Accept all still work', async ({ page, context }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto(seed.compliance_page_url);

    // Customize opens the preference center; closing returns to the tab.
    await page.click('#anchor-cmp-banner [data-anchor-action="customize"]');
    await expect(page.locator('#anchor-cmp-prefs')).toBeVisible();
    await page.locator('#anchor-cmp-prefs [data-anchor-action="close"]').click();
    await expect(page.locator('#anchor-cmp-banner')).toBeVisible();

    // Do Not Sell, from the preference center: no analytics/marketing.
    await page.click('#anchor-cmp-banner [data-anchor-action="customize"]');
    await page.click('#anchor-cmp-prefs [data-anchor-action="reject-all"]');
    await expect(page.locator('#anchor-cmp-banner')).toBeHidden();
    let cookie = await readConsentCookie(context);
    expect(cookie).not.toBeNull();
    expect(cookie.cats).not.toContain('marketing');

    // Accept from the re-opened preference center grants everything (the
    // fixture's own consent link is the re-open control on this page).
    await page.click('.anchor-cmp-link[data-anchor-action="open-preferences"]:not([data-acmp-own])');
    await page.click('#anchor-cmp-prefs [data-anchor-action="accept-all"]');
    await expect(page.locator('#anchor-cmp-prefs')).toBeHidden();
    cookie = await readConsentCookie(context);
    expect(cookie.cats).toEqual(expect.arrayContaining(['necessary', 'functional', 'analytics', 'marketing']));
  });
});

test.describe('tab layout, EU visitor (strict)', () => {
  test.use({ timezoneId: 'Europe/Berlin' });

  test('Reject and Accept keep identical geometry, and Reject records necessary only', async ({ page, context }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto(seed.compliance_page_url);
    await expect(page.locator('#anchor-cmp')).toHaveClass(/anchor-cmp--gate/);

    await bannerAtRest(page);
    const reject = await page.locator('#anchor-cmp-banner [data-anchor-action="reject-all"]').boundingBox();
    const accept = await page.locator('#anchor-cmp-banner [data-anchor-action="accept-all"]').boundingBox();
    expect(Math.abs(reject.height - accept.height)).toBeLessThanOrEqual(1);
    expect(Math.abs(reject.y - accept.y)).toBeLessThanOrEqual(1);
    const style = (a) => page.locator(`#anchor-cmp-banner [data-anchor-action="${a}"]`).evaluate((el) => {
      const cs = getComputedStyle(el);
      return [cs.fontSize, cs.fontWeight, cs.paddingTop, cs.borderTopWidth, cs.borderTopLeftRadius].join('|');
    });
    expect(await style('reject-all')).toBe(await style('accept-all'));

    // The gate traps focus inside the banner as before.
    await expect(page.locator('#anchor-cmp-heading')).toBeFocused();

    await page.click('#anchor-cmp-banner [data-anchor-action="reject-all"]');
    await expect(page.locator('#anchor-cmp-banner')).toBeHidden();
    const cookie = await readConsentCookie(context);
    expect(cookie.cats).toContain('necessary');
    expect(cookie.cats).not.toContain('analytics');
    expect(cookie.cats).not.toContain('marketing');
  });
});

test.describe('re-open floating button (opt-in)', () => {
  test.use({ timezoneId: 'America/Chicago' });
  test.beforeAll(() => wpCli(`option update anchor_compliance_options '{"_rev":3,"appearance":{"reopen":"floating"}}' --format=json`));
  test.afterAll(() => wpCli('option delete anchor_compliance_options'));

  test('moves to the other corner when the accessibility button holds its own', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.addInitScript('window.__noChat = true;' + WIDGETS);
    await page.goto(seed.compliance_page_url);
    await page.click('#anchor-cmp-banner [data-anchor-action="accept-all"]');

    const l = await settled(page, '.anchor-cmp-pill');
    expect(l.me.left).toBeGreaterThan(l.vw / 2);
  });

  test('is lifted above the widget when both corners are taken', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.addInitScript(WIDGETS);
    await page.goto(seed.compliance_page_url);
    await page.click('#anchor-cmp-banner [data-anchor-action="accept-all"]');

    const l = await settled(page, '.anchor-cmp-pill');
    expect(l.me.bottom).toBeLessThanOrEqual(l.a11y.top - 11);
  });
});
