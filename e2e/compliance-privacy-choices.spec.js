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
 * after a choice (or a dismissal) the re-open control is the labelled "Your
 * Privacy Choices" link with the CPPA icon, on every page: by default the
 * footer link (compliance-reopen.spec.js covers where it goes), or the page's
 * own [anchor_consent_link] when it has one, or the floating pill when a site
 * opts into it. Strict regions keep Customize + Reject All + Accept All and
 * the "Cookie Settings" wording.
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
const FOOTER_LINK = '#anchor-cmp-reopen [data-anchor-action="open-preferences"]';
const PAGE_LINK = '.anchor-cmp-link[data-anchor-action="open-preferences"]:not([data-acmp-own])';
const FLOATING = `option update ${OPTION} '{"_rev":3,"appearance":{"reopen":"floating"}}' --format=json`;
const FLOATING_NO_PILL = `option update ${OPTION} '{"_rev":3,"appearance":{"reopen":"floating","show_pill":false}}' --format=json`;

/** The § 7015 control: visible, labelled, with the 30x14 CPPA icon. */
async function expectChoices(page, selector) {
  const pill = page.locator(selector);
  await expect(pill).toBeVisible();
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
      // 3.54.3 tab order: Accept All, Customize, then the corner X.
      expect(tabbable.map((t) => t.trim())).toEqual(['Accept All', 'Customize', '']);
      await expect(banner.locator('[data-anchor-action="dismiss"]')).toHaveAccessibleName('Close');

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

      // After the choice: the page's own consent link is the § 7015 link
      // (so no footer link is added beside it), and it reopens the panel.
      await expectChoices(page, PAGE_LINK);
      await expect(page.locator('#anchor-cmp-reopen')).toBeHidden();
      await page.click(PAGE_LINK);
      await expect(page.locator('#anchor-cmp-prefs')).toBeVisible();
    });

    test('the Your Privacy Choices footer link is there on every later page', async ({ page }) => {
      await page.setViewportSize({ width: 1440, height: 900 });
      await page.goto('/');
      await page.click('#anchor-cmp-banner [data-anchor-action="accept-all"]');
      await expectChoices(page, FOOTER_LINK);

      await page.goto('/?p=1');
      await expect(page.locator('#anchor-cmp-banner')).toBeHidden();
      await expectChoices(page, FOOTER_LINK);
      await page.click(FOOTER_LINK);
      await expect(page.locator('#anchor-cmp-prefs')).toBeVisible();
    });
  });
}

test.describe('US visitor, shortcode link and dismissal', () => {
  test.use({ timezoneId: 'America/Chicago' });

  test('[anchor_consent_link] becomes Your Privacy Choices; after the X it is the way back', async ({ page, context }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto(seed.compliance_page_url);
    await expect(page.locator('#anchor-cmp-banner')).toBeVisible();

    const link = page.locator('.anchor-cmp-link[data-anchor-action="open-preferences"]:not([data-acmp-own])');
    await expect(link).toHaveText('Your Privacy Choices');
    await expect(link.locator('svg.anchor-cmp-choices-icon')).toHaveCount(1);
    // The Do Not Sell shortcode is untouched.
    await expect(page.locator('.anchor-cmp-link[data-anchor-action="do-not-sell"]'))
      .toHaveText('Do Not Sell or Share My Personal Information');

    await page.keyboard.press('Escape');
    await expect(page.locator('#anchor-cmp-banner')).toBeHidden();
    await expectChoices(page, PAGE_LINK);
    await expect(page.locator('#anchor-cmp-reopen')).toBeHidden();
    // Escape = the X = Accept All in an opt-out region (3.54.3).
    expect((await readConsentCookie(context)).cats).toContain('marketing');
  });

  test('floating button (opt-in) is the labelled Your Privacy Choices pill', async ({ page }) => {
    wpCli(FLOATING);
    try {
      await page.setViewportSize({ width: 1440, height: 900 });
      await page.goto(seed.compliance_page_url);
      await page.click('#anchor-cmp-banner [data-anchor-action="accept-all"]');
      await expectChoices(page, PILL);
      await expect(page.locator(PILL)).toHaveClass(/anchor-cmp-pill--choices/);
      await expect(page.locator('#anchor-cmp-reopen')).toHaveCount(0);
    } finally {
      wpCli(`option delete ${OPTION}`);
    }
  });

  test('floating button switched off for strict regions: opt-out visitors still get it', async ({ page }) => {
    wpCli(FLOATING_NO_PILL);
    try {
      await page.setViewportSize({ width: 1440, height: 900 });
      await page.goto(seed.compliance_page_url);
      await page.click('#anchor-cmp-banner [data-anchor-action="accept-all"]');
      await expectChoices(page, PILL);
    } finally {
      wpCli(`option delete ${OPTION}`);
    }
  });
});

test.describe('EU visitor (strict)', () => {
  test.use({ timezoneId: 'Europe/Berlin' });

  test('banner keeps Customize + Reject All + Accept All; the footer link keeps its strict label', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/');
    const banner = page.locator('#anchor-cmp-banner');
    await expect(banner.locator('[data-anchor-action="customize"]')).toBeVisible();
    await expect(banner.locator('[data-anchor-action="reject-all"]')).toHaveText('Reject All');
    await expect(banner.locator('[data-anchor-action="accept-all"]')).toBeVisible();

    await banner.locator('[data-anchor-action="accept-all"]').click();
    const link = page.locator(FOOTER_LINK);
    await expect(link).toBeVisible();
    await expect(link).toHaveText('Cookie Settings');
    await expect(link).not.toHaveClass(/anchor-cmp-link--choices/);
    await expect(link.locator('svg')).toHaveCount(0);
  });

  test('the page\'s own [anchor_consent_link] keeps its strict wording', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto(seed.compliance_page_url);
    await page.click('#anchor-cmp-banner [data-anchor-action="accept-all"]');
    await expect(page.locator(PAGE_LINK)).toHaveText('Cookie Preferences');
  });

  test('floating button (opt-in) keeps the icon-only strict pill', async ({ page }) => {
    wpCli(FLOATING);
    try {
      await page.setViewportSize({ width: 1440, height: 900 });
      await page.goto(seed.compliance_page_url);
      await page.click('#anchor-cmp-banner [data-anchor-action="accept-all"]');
      const pill = page.locator(PILL);
      await expect(pill).toBeVisible();
      await expect(pill).not.toHaveClass(/anchor-cmp-pill--choices/);
      await expect(pill).toHaveAccessibleName('Cookie Settings');
    } finally {
      wpCli(`option delete ${OPTION}`);
    }
  });

  test('floating button switched off for strict regions: strict visitors get no pill', async ({ page }) => {
    wpCli(FLOATING_NO_PILL);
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
