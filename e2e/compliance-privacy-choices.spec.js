// @ts-check
const fs = require('fs');
const path = require('path');
const { execSync } = require('child_process');
const { test, expect } = require('@playwright/test');

/**
 * Anchor Compliance — "Your Privacy Choices" (3.54.2).
 *
 * Opt-out regions (US): the banner carries Customize + Accept All only; the
 * sale/share opt-out is in the preference center, in the statutory wording;
 * after a choice (or a dismissal) the re-open pill is the labelled "Your
 * Privacy Choices" button with the CPPA icon, on every page. Strict regions
 * keep Customize + Reject All + Accept All and the icon-only pill.
 *
 * Posture as in compliance-banner.spec.js: America/Chicago relaxes the
 * shared strict page (wp-env sends no country header), Europe/Berlin keeps
 * it strict. A CF-IPCountry header exercises the Kinsta path.
 */

const SEED_PATH = path.join(__dirname, '.seed.json');
const COOKIE_NAME = 'anchor_consent';
const OPTION = 'anchor_compliance_options';

/** @type {{ compliance_page_url: string }} */
let seed;

test.beforeAll(() => {
  if (!fs.existsSync(SEED_PATH)) {
    throw new Error('Missing e2e/.seed.json — run `npm run env:seed` first.');
  }
  seed = JSON.parse(fs.readFileSync(SEED_PATH, 'utf8'));
});

function decodeConsentValue(value) {
  const b64 = value.replace(/-/g, '+').replace(/_/g, '/');
  return JSON.parse(Buffer.from(b64, 'base64').toString('utf8'));
}

async function readConsentCookie(context) {
  const hit = (await context.cookies()).find((c) => c.name === COOKIE_NAME);
  return hit ? decodeConsentValue(hit.value) : null;
}

function wpCli(args) {
  return execSync(`npx wp-env run cli wp ${args}`, { cwd: path.join(__dirname, '..'), stdio: 'pipe' }).toString();
}

const PILL = '.anchor-cmp-pill[data-anchor-action="open-preferences"]';

async function expectChoicesPill(page) {
  const pill = page.locator(PILL);
  await expect(pill).toBeVisible();
  await expect(pill).toHaveClass(/anchor-cmp-pill--choices/);
  await expect(pill).toHaveText('Your Privacy Choices');
  await expect(pill).toHaveAccessibleName('Your Privacy Choices');
  const icon = pill.locator('svg.anchor-cmp-choices-icon');
  await expect(icon).toHaveAttribute('aria-hidden', 'true');
  const box = await icon.boundingBox();
  expect(Math.round(box.width)).toBe(30);
  expect(Math.round(box.height)).toBe(14);
}

for (const [name, opts] of [
  ['US visitor, no country header (timezone tier)', { timezoneId: 'America/Chicago' }],
  ['US visitor, CF-IPCountry header (Kinsta)', { timezoneId: 'America/Chicago', extraHTTPHeaders: { 'CF-IPCountry': 'US' } }],
]) {
  test.describe(name, () => {
    test.use(opts);

    test('banner shows Customize + Accept only; Customize reaches the opt-out', async ({ page, context }) => {
      await page.setViewportSize({ width: 1440, height: 900 });
      await page.goto(seed.compliance_page_url);
      await expect(page.locator('#anchor-cmp')).toHaveClass(/anchor-cmp--notice/);

      const banner = page.locator('#anchor-cmp-banner');
      await expect(banner).toBeVisible();
      await expect(banner.locator('[data-anchor-action="customize"]')).toBeVisible();
      await expect(banner.locator('[data-anchor-action="accept-all"]')).toBeVisible();
      await expect(banner.locator('[data-anchor-action="reject-all"]')).toBeHidden();
      await expect(banner).not.toContainText('Do Not Sell');
      // Not reachable by Tab either.
      const tabbable = await banner.locator('button:visible').allTextContents();
      expect(tabbable.map((t) => t.trim())).toEqual(['Customize', 'Accept All']);

      // While the banner shows, Customize is the path to the opt-out.
      await banner.locator('[data-anchor-action="customize"]').click();
      const optOut = page.locator('#anchor-cmp-prefs [data-anchor-action="reject-all"]');
      await expect(optOut).toBeVisible();
      await expect(optOut).toHaveText('Do Not Sell or Share My Personal Information');
      await optOut.click();

      const cookie = await readConsentCookie(context);
      expect(cookie.cats).toContain('necessary');
      expect(cookie.cats).not.toContain('analytics');
      expect(cookie.cats).not.toContain('marketing');

      // After the choice: the § 7015 link, and it reopens the panel.
      await expectChoicesPill(page);
      await page.click(PILL);
      await expect(page.locator('#anchor-cmp-prefs')).toBeVisible();
    });

    test('the Your Privacy Choices pill is there on every later page', async ({ page }) => {
      await page.setViewportSize({ width: 1440, height: 900 });
      await page.goto(seed.compliance_page_url);
      await page.click('#anchor-cmp-banner [data-anchor-action="accept-all"]');
      await expectChoicesPill(page);

      await page.goto(seed.compliance_page_url);
      await expect(page.locator('#anchor-cmp-banner')).toBeHidden();
      await expectChoicesPill(page);
    });
  });
}

test.describe('US visitor, shortcode link and dismissal', () => {
  test.use({ timezoneId: 'America/Chicago' });

  test('[anchor_consent_link] becomes Your Privacy Choices; dismissing shows the pill', async ({ page, context }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto(seed.compliance_page_url);
    await expect(page.locator('#anchor-cmp-banner')).toBeVisible();

    const link = page.locator('.anchor-cmp-link[data-anchor-action="open-preferences"]');
    await expect(link).toHaveText('Your Privacy Choices');
    await expect(link.locator('svg.anchor-cmp-choices-icon')).toHaveCount(1);
    // The Do Not Sell shortcode is untouched.
    await expect(page.locator('.anchor-cmp-link[data-anchor-action="do-not-sell"]'))
      .toHaveText('Do Not Sell or Share My Personal Information');

    await page.keyboard.press('Escape');
    await expect(page.locator('#anchor-cmp-banner')).toBeHidden();
    await expectChoicesPill(page);
    expect(await readConsentCookie(context)).toBeNull();
  });

  test('with the pill switched off, opt-out visitors still get Your Privacy Choices', async ({ page }) => {
    wpCli(`option update ${OPTION} '{"_rev":2,"appearance":{"show_pill":false}}' --format=json`);
    try {
      await page.setViewportSize({ width: 1440, height: 900 });
      await page.goto(seed.compliance_page_url);
      await page.click('#anchor-cmp-banner [data-anchor-action="accept-all"]');
      await expectChoicesPill(page);
    } finally {
      wpCli(`option delete ${OPTION}`);
    }
  });
});

test.describe('EU visitor (strict)', () => {
  test.use({ timezoneId: 'Europe/Berlin' });

  test('banner keeps Customize + Reject All + Accept All; the pill keeps its strict label', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto(seed.compliance_page_url);
    const banner = page.locator('#anchor-cmp-banner');
    await expect(banner.locator('[data-anchor-action="customize"]')).toBeVisible();
    await expect(banner.locator('[data-anchor-action="reject-all"]')).toHaveText('Reject All');
    await expect(banner.locator('[data-anchor-action="accept-all"]')).toBeVisible();

    await banner.locator('[data-anchor-action="accept-all"]').click();
    const pill = page.locator(PILL);
    await expect(pill).toBeVisible();
    await expect(pill).not.toHaveClass(/anchor-cmp-pill--choices/);
    await expect(pill).toHaveAccessibleName('Cookie Settings');
    await expect(page.locator('.anchor-cmp-link[data-anchor-action="open-preferences"]')).toHaveText('Cookie Preferences');
  });

  test('with the pill switched off, strict visitors get no pill', async ({ page }) => {
    wpCli(`option update ${OPTION} '{"_rev":2,"appearance":{"show_pill":false}}' --format=json`);
    try {
      await page.setViewportSize({ width: 1440, height: 900 });
      await page.goto(seed.compliance_page_url);
      await page.click('#anchor-cmp-banner [data-anchor-action="accept-all"]');
      await expect(page.locator('#anchor-cmp-banner')).toBeHidden();
      await expect(page.locator(PILL)).toBeHidden();
      await expect(page.locator('#anchor-cmp')).toBeHidden();
    } finally {
      wpCli(`option delete ${OPTION}`);
    }
  });
});
