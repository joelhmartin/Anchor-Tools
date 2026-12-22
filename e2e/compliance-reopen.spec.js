// @ts-check
const path = require('path');
const { execSync } = require('child_process');
const { test, expect } = require('@playwright/test');

/**
 * Anchor Compliance — the re-open control (3.54.2) and the 0-size chat
 * wrapper that placement.js used to miss.
 *
 * DEFAULT: after a choice the re-open control is an in-flow link at the end
 * of the site footer ("Cookie Settings", or "Your Privacy Choices" in opt-out
 * regions), never position:fixed, so no chat launcher can cover it. With no
 * footer it goes at the end of <body>. The fixture is the wp-env home page
 * (Storefront: footer#colophon.site-footer, no consent shortcode on it).
 *
 * DEARDOC (smilesofcary.com, Dec 2026): the page-level hit for the chat
 * launcher is an empty, non-fixed box. On the live site that is a 0x0
 * position:absolute shadow host (div#ddc-sc) whose OPEN shadow root holds
 * the fixed 58x58 launcher, so document.elementsFromPoint() never returns a
 * fixed element there. The fixtures rebuild both shapes — that shadow host,
 * and a 0x0 position:fixed wrapper holding an absolutely placed 60x60
 * button — each with an accessibility button bottom-left; neither the
 * banner strip nor the (opt-in) floating pill may touch either.
 */

const OPTION = 'anchor_compliance_options';

function wpCli(args) {
  return execSync(`npx wp-env run cli wp ${args}`, { cwd: path.join(__dirname, '..'), stdio: 'pipe' }).toString();
}

const deardoc = (shape) => `
  if (window.top === window) {
    document.addEventListener('DOMContentLoaded', function () {
      var wrap = document.createElement('div');
      wrap.id = 'fake-ddc-root';
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.textContent = 'CHAT';
      var look = 'width:60px;height:60px;border:0;border-radius:50%;background:#0a7;color:#fff;font-size:10px;';
      if ('${shape}' === 'shadow') {
        wrap.style.cssText = 'position:absolute;left:0;top:0;width:0;height:0';
        btn.style.cssText = 'position:fixed;right:20px;bottom:20px;z-index:99999;' + look;
        wrap.attachShadow({ mode: 'open' }).appendChild(btn);
      } else {
        wrap.style.cssText = 'position:fixed;bottom:20px;right:20px;width:0;height:0;z-index:99999';
        btn.style.cssText = 'position:absolute;right:0;bottom:0;' + look;
        wrap.appendChild(btn);
      }
      window.__fakeChat = btn;
      document.body.appendChild(wrap);

      var a11y = document.createElement('button');
      a11y.id = 'fake-a11y';
      a11y.type = 'button';
      a11y.textContent = 'a11y';
      a11y.style.cssText = 'position:fixed;bottom:20px;left:20px;width:60px;height:60px;border:0;' +
        'border-radius:50%;background:#1d4ed8;color:#fff;font-size:10px;z-index:99999';
      document.body.appendChild(a11y);
    });
  }
`;

/** Does `sel` (ours) intersect the DearDoc button or the a11y button? */
async function hits(page, sel) {
  return page.evaluate((q) => {
    const r = (el) => (el ? el.getBoundingClientRect() : null);
    const me = r(document.querySelector(q));
    const meet = (a, b) => !!(a && b) && a.left < b.right && a.right > b.left && a.top < b.bottom && a.bottom > b.top;
    return {
      me: me && { left: me.left, right: me.right, top: me.top, bottom: me.bottom },
      chat: meet(me, r(window.__fakeChat)),
      a11y: meet(me, r(document.getElementById('fake-a11y'))),
    };
  }, sel);
}

async function expectClear(page, sel) {
  await expect(page.locator(sel)).toBeVisible();
  // placement re-runs at load, 1 s and 3 s; wait past the last pass.
  await page.waitForTimeout(3300);
  const h = await hits(page, sel);
  expect(h, JSON.stringify(h)).toMatchObject({ chat: false, a11y: false });
}

/** Every element of ours that is position:fixed and visible on screen. */
async function fixedOfOurs(page) {
  return page.evaluate(() => {
    const out = [];
    document.querySelectorAll('[id^="anchor-cmp"], [class*="anchor-cmp"]').forEach((el) => {
      const cs = getComputedStyle(el);
      const r = el.getBoundingClientRect();
      if (cs.position === 'fixed' && cs.display !== 'none' && cs.visibility !== 'hidden' &&
        r.width > 0 && r.height > 0 && r.bottom > 0 && r.top < innerHeight) {
        out.push(el.id || el.className);
      }
    });
    return out;
  });
}

for (const [label, size, shape] of [
  ['1440x900', { width: 1440, height: 900 }, 'shadow'],
  ['390x844', { width: 390, height: 844 }, 'shadow'],
  ['1440x900', { width: 1440, height: 900 }, 'wrapper'],
  ['390x844', { width: 390, height: 844 }, 'wrapper'],
]) {
  const DEARDOC = deardoc(shape);
  test.describe(`DearDoc-shaped launcher (${shape}) at ${label}`, () => {
    test.use({ timezoneId: 'America/Chicago', viewport: size });

    test('the banner strip touches neither the chat button nor the a11y button', async ({ page }) => {
      await page.addInitScript(DEARDOC);
      await page.goto('/');
      await expectClear(page, '#anchor-cmp-banner');
    });

    test('after Accept nothing of ours is fixed on screen; the footer link is clear of both', async ({ page }) => {
      await page.addInitScript(DEARDOC);
      await page.goto('/');
      await page.click('#anchor-cmp-banner [data-anchor-action="accept-all"]');
      await expect(page.locator('#anchor-cmp-toast')).toBeHidden({ timeout: 10000 });
      expect(await fixedOfOurs(page)).toEqual([]);

      await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
      const h = await hits(page, '#anchor-cmp-reopen .anchor-cmp-link');
      expect(h, JSON.stringify(h)).toMatchObject({ chat: false, a11y: false });
    });

    test('the opt-in floating pill touches neither', async ({ page }) => {
      wpCli(`option update ${OPTION} '{"_rev":3,"appearance":{"reopen":"floating"}}' --format=json`);
      try {
        await page.addInitScript(DEARDOC);
        await page.goto('/');
        await page.click('#anchor-cmp-banner [data-anchor-action="accept-all"]');
        await expectClear(page, '.anchor-cmp-pill');
      } finally {
        wpCli(`option delete ${OPTION}`);
      }
    });
  });
}

test.describe('footer link', () => {
  test.use({ timezoneId: 'America/Chicago', viewport: { width: 1440, height: 900 } });

  test('exists exactly once, inside the site footer, in flow, and opens the panel by keyboard', async ({ page }) => {
    await page.goto('/');
    const reopen = page.locator('#anchor-cmp-reopen');
    await expect(reopen).toBeHidden();
    await page.click('#anchor-cmp-banner [data-anchor-action="accept-all"]');

    const links = page.locator('.anchor-cmp-link[data-anchor-action="open-preferences"]:visible');
    await expect(links).toHaveCount(1);
    const link = page.locator('#anchor-cmp-reopen .anchor-cmp-link');
    await expect(link).toBeVisible();
    await expect(link).toHaveAccessibleName('Your Privacy Choices');
    expect(await page.evaluate(() => {
      const el = document.getElementById('anchor-cmp-reopen');
      return {
        inFooter: !!el.closest('footer#colophon'),
        last: el.parentElement.lastElementChild === el,
        position: getComputedStyle(el).position,
      };
    })).toEqual({ inFooter: true, last: true, position: 'static' });

    await link.focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('#anchor-cmp-prefs')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.locator('#anchor-cmp-prefs')).toBeHidden();
    await expect(link).toBeFocused();
  });

  test('without a footer it goes at the end of <body>, in flow', async ({ page }) => {
    await page.route((url) => url.pathname === '/', async (route) => {
      const res = await route.fetch();
      const html = (await res.text()).replace(/<footer[\s\S]*?<\/footer>/g, '');
      await route.fulfill({ response: res, body: html });
    });
    await page.goto('/');
    expect(await page.locator('footer').count()).toBe(0);
    await page.click('#anchor-cmp-banner [data-anchor-action="accept-all"]');

    const link = page.locator('#anchor-cmp-reopen .anchor-cmp-link');
    await expect(link).toBeVisible();
    expect(await page.evaluate(() => {
      const el = document.getElementById('anchor-cmp-reopen');
      return {
        placed: el.getAttribute('data-acmp-placed'),
        parent: el.parentElement.tagName,
        position: getComputedStyle(el).position,
      };
    })).toEqual({ placed: 'body', parent: 'BODY', position: 'static' });
    await link.click();
    await expect(page.locator('#anchor-cmp-prefs')).toBeVisible();
  });

  test('a page that carries [anchor_consent_link] gets no second link', async ({ page }) => {
    const seed = require('./.seed.json');
    await page.goto(seed.compliance_page_url);
    await page.click('#anchor-cmp-banner [data-anchor-action="accept-all"]');
    await expect(page.locator('#anchor-cmp-reopen')).toBeHidden();
    await expect(page.locator('.anchor-cmp-link[data-anchor-action="open-preferences"]:visible')).toHaveCount(1);
  });
});
