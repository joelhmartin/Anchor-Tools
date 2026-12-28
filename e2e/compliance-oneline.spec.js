// @ts-check
const { test, expect } = require('@playwright/test');
const { bannerAtRest } = require('./helpers/consent');

/**
 * Anchor Compliance — the one-line tab banner (3.54.3, owner reference
 * alaskadentalartsmuldoon.com). At desktop the opt-out strip is ONE row:
 * the short default text, Accept All, a Customize link; the X is a corner
 * control pinned top-right. On phones the X stays top-right, the text keeps
 * clear of it, and Accept All + Customize sit on the row below.
 *
 * The X (and Escape on the banner): Accept All in opt-out regions; in strict
 * regions necessary-only, the same record as Reject All — never consent.
 *
 * Fixture: the wp-env home page (Storefront, default options). Posture as in
 * compliance-banner.spec.js: America/Chicago = opt-out, Europe/Berlin = strict.
 */

const COOKIE_NAME = 'anchor_consent';

function decode(value) {
  return JSON.parse(Buffer.from(value.replace(/-/g, '+').replace(/_/g, '/'), 'base64').toString('utf8'));
}

async function consent(context) {
  const hit = (await context.cookies()).find((c) => c.name === COOKIE_NAME);
  return hit ? decode(hit.value) : null;
}

/** Banner, text (line boxes, not the padded element), visible buttons and the X. */
async function geometry(page) {
  await bannerAtRest(page);
  return page.evaluate(() => {
    const box = (r) => ({ left: r.left, right: r.right, top: r.top, bottom: r.bottom, width: r.width, height: r.height });
    const banner = document.getElementById('anchor-cmp-banner');
    const body = banner.querySelector('.anchor-cmp-body');
    const range = document.createRange();
    range.selectNodeContents(body);
    const lineTops = [];
    let text = null;
    for (const r of range.getClientRects()) {
      if (r.width < 1) { continue; }
      if (!lineTops.some((t) => Math.abs(t - r.top) < 4)) { lineTops.push(r.top); }
      text = text ? {
        left: Math.min(text.left, r.left), right: Math.max(text.right, r.right),
        top: Math.min(text.top, r.top), bottom: Math.max(text.bottom, r.bottom),
      } : { left: r.left, right: r.right, top: r.top, bottom: r.bottom };
    }
    const buttons = [...banner.querySelectorAll('.anchor-cmp-actions button')]
      .filter((b) => b.offsetParent !== null)
      .map((b) => ({ action: b.getAttribute('data-anchor-action'), ...box(b.getBoundingClientRect()) }));
    const x = banner.querySelector('[data-anchor-action="dismiss"]');
    return {
      banner: box(banner.getBoundingClientRect()),
      text,
      lines: lineTops.length,
      buttons,
      x: x ? box(x.getBoundingClientRect()) : null,
    };
  });
}

const meet = (a, b) => a.left < b.right && a.right > b.left && a.top < b.bottom && a.bottom > b.top;
const midY = (r) => (r.top + r.bottom) / 2;

/** The X: top-right corner of the strip, 44px, clear of the text and buttons. */
function expectCornerX(g) {
  expect(g.x).not.toBeNull();
  expect(Math.round(g.x.width)).toBe(44);
  expect(Math.round(g.x.height)).toBe(44);
  expect(g.banner.right - g.x.right).toBeLessThanOrEqual(8);
  expect(g.banner.right - g.x.right).toBeGreaterThanOrEqual(0);
  expect(g.x.top - g.banner.top).toBeLessThanOrEqual(8);
  expect(g.x.top - g.banner.top).toBeGreaterThanOrEqual(0);
  expect(meet(g.x, g.text), 'X over the text').toBe(false);
  for (const b of g.buttons) {
    expect(meet(g.x, b), `X over ${b.action}`).toBe(false);
  }
}

test.describe('opt-out (US) strip', () => {
  test.use({ timezoneId: 'America/Chicago' });

  for (const size of [{ width: 1440, height: 900 }, { width: 1280, height: 800 }]) {
    test(`one row at ${size.width}: one line of text, Accept All, Customize, X centred on it`, async ({ page }) => {
      await page.setViewportSize(size);
      await page.goto('/');
      await expect(page.locator('#anchor-cmp-banner')).toBeVisible();
      await expect(page.locator('#anchor-cmp-banner .anchor-cmp-body'))
        .toHaveText('We use cookies to run this site and measure our ads. You can opt out under Customize.');
      const g = await geometry(page);

      expect(g.lines).toBe(1);
      expect(g.buttons.map((b) => b.action)).toEqual(['accept-all', 'customize']);
      for (const b of g.buttons) {
        expect(Math.abs(midY(b) - midY(g.text)), `${b.action} on the text's row`).toBeLessThanOrEqual(4);
      }
      expect(Math.abs(midY(g.x) - midY(g.text)), 'X centred on the line').toBeLessThanOrEqual(4);
      // Text, then the buttons, left to right; the strip is centred.
      expect(g.buttons[0].left).toBeGreaterThan(g.text.right);
      expect(g.buttons[1].left).toBeGreaterThan(g.buttons[0].right);
      expect(Math.abs((g.banner.left + g.banner.right) / 2 - size.width / 2)).toBeLessThanOrEqual(2);
      expect(g.banner.width).toBeLessThanOrEqual(1100);
      expectCornerX(g);
    });
  }

  test('phone: X top-right, text clear of it, Accept All and Customize on the row below', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/');
    await expect(page.locator('#anchor-cmp-banner')).toBeVisible();
    const g = await geometry(page);
    expectCornerX(g);
    expect(g.buttons.map((b) => b.action)).toEqual(['accept-all', 'customize']);
    for (const b of g.buttons) {
      expect(b.top, `${b.action} below the text`).toBeGreaterThanOrEqual(g.text.bottom);
    }
    expect(Math.abs(midY(g.buttons[0]) - midY(g.buttons[1]))).toBeLessThanOrEqual(4);
  });

  test('the X is Accept All: banner closes, every category granted, footer link shows', async ({ page, context }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/');
    const x = page.locator('#anchor-cmp-banner [data-anchor-action="dismiss"]');
    await expect(x).toHaveAccessibleName('Close');
    await x.click();
    await expect(page.locator('#anchor-cmp-banner')).toBeHidden();
    expect((await consent(context)).cats).toEqual(expect.arrayContaining(['necessary', 'functional', 'analytics', 'marketing']));
    await expect(page.locator('#anchor-cmp-reopen .anchor-cmp-link')).toHaveText('Your Privacy Choices');
  });

  test('the X is reachable by keyboard with a visible focus ring; Escape does the same', async ({ page, context }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/');
    const x = page.locator('#anchor-cmp-banner [data-anchor-action="dismiss"]');
    await page.locator('#anchor-cmp-banner [data-anchor-action="customize"]').focus();
    await page.keyboard.press('Tab');
    await expect(x).toBeFocused();
    const ring = await x.evaluate((el) => getComputedStyle(el).outlineStyle);
    expect(ring).not.toBe('none');

    await page.keyboard.press('Escape');
    await expect(page.locator('#anchor-cmp-banner')).toBeHidden();
    expect((await consent(context)).cats).toContain('marketing');
  });
});

test.describe('strict (EU) strip', () => {
  test.use({ timezoneId: 'Europe/Berlin' });

  test('the X does NOT grant: it records necessary only, like Reject All', async ({ page, context }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/');
    const banner = page.locator('#anchor-cmp-banner');
    await expect(banner.locator('[data-anchor-action="reject-all"]')).toBeVisible();
    const g = await geometry(page);
    expect(g.buttons.map((b) => b.action)).toEqual(['accept-all', 'reject-all', 'customize']);
    expectCornerX(g);

    await banner.locator('[data-anchor-action="dismiss"]').click();
    await expect(banner).toBeHidden();
    expect((await consent(context)).cats).toEqual(['necessary']);
    await expect(page.locator('#anchor-cmp-reopen .anchor-cmp-link')).toHaveText('Cookie Settings');
  });

  test('Escape on the strict banner is the X: necessary only, never consent', async ({ page, context }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/');
    await expect(page.locator('#anchor-cmp-banner')).toBeVisible();
    expectCornerX(await geometry(page));
    await page.keyboard.press('Escape');
    await expect(page.locator('#anchor-cmp-banner')).toBeHidden();
    expect((await consent(context)).cats).toEqual(['necessary']);
  });
});

test.describe('stored text migration (rev 4)', () => {
  test.use({ timezoneId: 'America/Chicago' });
  const path = require('path');
  const { execSync } = require('child_process');
  const wpCli = (args) => execSync(`npx wp-env run cli wp ${args}`, { cwd: path.join(__dirname, '..'), stdio: 'pipe' }).toString();
  const OLD = 'We use cookies and similar technologies. You may opt out of the sale or sharing of your personal information.';

  test.afterEach(() => wpCli('option delete anchor_compliance_options'));

  test('a site that saved the old default gets the new one', async ({ page }) => {
    wpCli(`option update anchor_compliance_options '${JSON.stringify({ _rev: 3, content: { notice_body: OLD } })}' --format=json`);
    await page.goto('/');
    await expect(page.locator('#anchor-cmp-banner .anchor-cmp-body'))
      .toHaveText('We use cookies to run this site and measure our ads. You can opt out under Customize.');
    expect(JSON.parse(wpCli('option get anchor_compliance_options --format=json'))._rev).toBe(4);
  });

  test('a site with its own text keeps it', async ({ page }) => {
    wpCli(`option update anchor_compliance_options '${JSON.stringify({ _rev: 3, content: { notice_body: 'Our own cookie note.' } })}' --format=json`);
    await page.goto('/');
    await expect(page.locator('#anchor-cmp-banner .anchor-cmp-body')).toHaveText('Our own cookie note.');
  });
});
