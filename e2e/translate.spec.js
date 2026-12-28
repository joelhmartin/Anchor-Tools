// @ts-check
const { test, expect } = require('@playwright/test');
const { acceptConsentBanner } = require('./helpers/consent');

/**
 * Anchor Translate: translated pages rendered in the same request.
 *
 * FIXTURE: bin/e2e-translate-fixtures.php (run by bin/e2e-seed.sh) creates the translate-* pages and installs
 * an mu-plugin that answers for Google by upper-casing the text. Nothing here can reach the real API.
 */

// WordPress animates page changes with view transitions, which stall a headless browser mid-click.
test.use({ contextOptions: { reducedMotion: 'reduce' } });

// Raw requests: no redirect is followed unless a test says so.
const get = (request, url, options = {}) => request.get(url, { maxRedirects: 0, ...options });
const googleText = async (request) => JSON.stringify(await (await request.get('/?e2e_google_log=1')).json());

test('a page is translated, its links stay in the language and the English page is untouched', async ({ page, request }) => {
  const response = await page.goto('/es/translate-basic/');
  expect(response.status()).toBe(200);
  await expect(page.locator('html')).toHaveAttribute('lang', 'es');
  await expect(page.locator('#hello')).toHaveText('CALL TODAY FOR A FREE VISIT');
  await expect(page.locator('#hello strong')).toHaveText('TODAY');
  await expect(page.locator('#next')).toHaveAttribute('href', '/es/translate-form/');
  expect(await googleText(request)).toContain('for a free visit');

  await page.goto('/translate-basic/');
  await expect(page.locator('#hello')).toHaveText('Call today for a free visit');
  expect(await page.locator('link[hreflang="es"]').getAttribute('href')).toContain('/es/translate-basic/');
});

test('the switcher marks the current language and keeps the page', async ({ page }) => {
  await page.goto('/es/translate-basic/');
  await acceptConsentBanner(page);
  await expect(page.locator('.anchor-translate-link.active')).toHaveText('Español');
  await page.locator('.anchor-translate-link', { hasText: 'English' }).click();
  await expect(page).toHaveURL(/\/translate-basic\/$/);
  expect(page.url()).not.toContain('/es/');
  await expect(page.locator('.anchor-translate-link.active')).toHaveText('English');
});

test('a form on /es/ saves, says thank you, and the name never goes to Google', async ({ page, request }) => {
  const name = `Jane Doe ${Date.now()}`;
  await page.goto('/es/translate-form/');
  await acceptConsentBanner(page);
  await page.fill('[name="visitor_name"]', name);
  await page.locator('form button', { hasText: /send it/i }).click();
  await expect(page.locator('#thanks')).toHaveText(`Thank you, ${name}`);
  await expect(page).toHaveURL(/\/es\/translate-form\/$/);

  await page.goto('/translate-form/');
  await expect(page.locator('#last')).toHaveText(name);
  // This run's name: the log keeps earlier runs' requests.
  expect(await googleText(request)).not.toContain(name);
});

for (const form of ['by-cookie', 'by-session']) {
  test(`after a form that redirects (${form}), nothing about the visitor goes to Google`, async ({ page, context, request }) => {
    await page.goto('/es/translate-booking/');
    await acceptConsentBanner(page);
    await page.fill(`#${form} [name="visitor_name"]`, 'Maria Testperson');
    await page.locator(`#${form} button`).click();
    await expect(page.locator('#flash')).toHaveText('Thank you Maria Testperson, we booked your root canal');
    await expect(page).toHaveURL(/\/es\/translate-booking\/$/);
    expect(await googleText(request)).not.toContain('Maria');

    const cookie = (await context.cookies()).find(({ name }) => name === 'anchor_translate_private');
    expect(cookie).toMatchObject({ value: '1', httpOnly: true, sameSite: 'Lax' });
    if (form === 'by-session') {
      await context.clearCookies({ name: 'anchor_translate_private' });
      await page.reload();
      await expect(page.locator('#flash')).toContainText('Maria');
      expect(await googleText(request)).not.toContain('Maria');
    }
  });
}

test('a missing page stays a 404', async ({ request }) => {
  expect((await get(request, '/es/translate-no-such-page/')).status()).toBe(404);
});

test('an old slug redirects permanently to the new address in the same language', async ({ request }) => {
  const response = await get(request, '/es/translate-old-name/');
  expect(response.status()).toBe(301);
  expect(new URL(response.headers().location).pathname).toBe('/es/translate-new-name/');
});

test('an off-site redirect goes off-site, unchanged', async ({ request }) => {
  const response = await get(request, '/es/translate-offsite/');
  expect(response.status()).toBe(307);
  expect(response.headers().location).toBe('https://partner.example/landing/?from=us');
});

test('files, endpoints and shop pages lead to their only address', async ({ request }) => {
  for (const [from, to] of [
    ['/es/wp-login.php?x=1', '/wp-login.php?x=1'],
    ['/es/translate-basic/photo.jpg', '/translate-basic/photo.jpg'],
    ['/es/cart/', '/cart/'],
    ['/es/checkout/', '/checkout/'],
  ]) {
    const response = await get(request, from);
    expect(response.status(), from).toBe(302);
    const target = new URL(response.headers().location, 'http://x');
    expect(target.pathname + target.search, from).toBe(to);
    expect(response.headers()['cache-control'], from).toContain('no-cache');
  }
});

test('a third-party buffer left open still gives one complete page', async ({ request }) => {
  const html = await (await get(request, '/es/translate-unclosed/')).text();
  expect(html.match(/STILL COMPLETE/g)).toHaveLength(1);
  expect(html).toContain('ADDED BY A PLUGIN');
  expect(html.match(/<\/html>/g)).toHaveLength(1);
});

test('a template that exits still gives one complete page', async ({ request }) => {
  const html = await (await get(request, '/es/translate-exit/')).text();
  expect(html).toBe('<!DOCTYPE html><html lang="es"><head><title>OWN TEMPLATE</title></head><body><p id="own">PRINTED BY A TEMPLATE THAT EXITS</p></body></html>');
});

for (const [language, path, popup, menu, prefix] of [
  ['Spanish', '/es/translate-snippets/', 'FREE CHECKUP TODAY WRITE TO US', 'DENTAL IMPLANTS', '/es'],
  ['English', '/translate-snippets/', 'Free checkup today Write to us', 'Dental implants', ''],
]) {
  test(`a popup and a mega menu open in ${language} on ${path}`, async ({ page }) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(path);
    await acceptConsentBanner(page);

    await page.locator('.e2e-translate-menu').hover();
    await expect(page.locator('#menu-text')).toBeVisible();
    await expect(page.locator('#menu-text')).toHaveText(menu);
    await expect(page.locator('#menu-text a')).toHaveAttribute('href', `${prefix}/translate-basic/`);

    await page.locator('.e2e-translate-popup').click();
    await expect(page.locator('#popup-text')).toBeVisible();
    await expect(page.locator('#popup-text')).toHaveText(popup);
    await expect(page.locator('#popup-text a')).toHaveAttribute('href', `${prefix}/translate-form/`);

    // Styles and code reach the page as they were written.
    const data = await page.evaluate(() => [...window.UP_SNIPPETS, ...window.MM_SNIPPETS].filter(({ title }) => title === 'E2E translate').map(({ css, js }) => ({ css, js })));
    const code = { css: '.free-checkup{color:#123456}', js: 'window.e2eSnippet = "Free checkup today";' };
    expect(data).toEqual([code, code]);
    expect(errors).toEqual([]);
  });
}

test('the sitemap lists translated pages, robots.txt names it, and noindex pages are left out', async ({ request }) => {
  const robots = await (await get(request, '/robots.txt')).text();
  const [, address] = robots.match(/^Sitemap: (\S*anchor-translate-sitemap\.xml)$/m);
  const index = await get(request, new URL(address).pathname);
  expect(index.status()).toBe(200);
  expect(index.headers()['content-type']).toContain('application/xml');

  let listed = '';
  for (const [, part] of (await index.text()).matchAll(/<loc>([^<]+)<\/loc>/g)) {
    const response = await get(request, new URL(part).pathname);
    expect(response.status(), part).toBe(200);
    const xml = await response.text();
    expect(xml.startsWith('<?xml ')).toBe(true);
    expect(xml.trimEnd().endsWith('</urlset>')).toBe(true);
    listed += xml;
  }
  expect(listed).toContain('/es/translate-basic/</loc>');
  expect(listed).not.toContain('translate-noindex');
  expect(listed).not.toContain('/es/cart/');
  expect(listed).not.toContain('/es/checkout/');
  expect((await get(request, '/anchor-translate-sitemap-999.xml')).status()).toBe(404);
});

const settings = '/wp-admin/options-general.php?page=anchor-schema&tab=translate';

const logIn = async (page, scripts = true) => {
  await page.goto('/wp-login.php');
  if (scripts) { // WordPress moves the focus there after 0.2 s, even in the middle of our typing.
    await expect(page.locator('#user_login')).toBeFocused();
  }
  await page.fill('#user_login', 'admin');
  await page.fill('#user_pass', 'password');
  await Promise.all([page.waitForURL(/wp-admin/), page.click('#wp-submit')]);
};

test('a language added in the settings routes at once', async ({ page, request }) => {
  const languages = page.locator('textarea[name="anchor_translate_options[languages]"]');
  const save = async (value) => {
    await page.goto(settings);
    await languages.fill(value);
    await Promise.all([page.waitForURL(/settings-updated/), page.locator('#submit').click()]);
  };

  expect((await get(request, '/fr/translate-basic/')).status()).not.toBe(200);
  await logIn(page);
  try {
    await save('en:English\nes:Español\nfr:Français');
    const response = await get(request, '/fr/translate-basic/');
    expect(response.status()).toBe(200);
    expect(await response.text()).toContain('<html lang="fr"');
  } finally {
    await save('en:English\nes:Español');
  }
});

const switchOn = async (page) => {
  await page.goto(settings);
  await page.check('input[name="anchor_translate_options[enabled]"]');
  await Promise.all([page.waitForURL(/settings-updated/), page.locator('#submit').click()]);
};

test('saving a bad language line names it and keeps the good ones', async ({ page }) => {
  await logIn(page);
  await page.goto(settings);
  const languages = page.locator('textarea[name="anchor_translate_options[languages]"]');
  await languages.fill('en:English\nes:Español\n!!:Bad');
  await Promise.all([page.waitForURL(/settings-updated/), page.locator('#submit').click()]);
  await expect(page.locator('.notice-error', { hasText: '!!:Bad' })).toHaveCount(1);
  await expect(languages).toHaveValue('en:English\nes:Español');
});

test('testing the API shows the result on the screen', async ({ page }) => {
  await logIn(page);
  await page.goto(settings);
  await page.getByRole('button', { name: 'Test Translation API' }).click();
  await expect(page.locator('.at-result.notice-success')).toContainText('It works');
  await page.reload();
  await expect(page.locator('.at-result')).toHaveCount(0);
});

test('deactivating takes two clicks, and the first one wears off', async ({ page, request }) => {
  await logIn(page);
  await page.goto(settings);
  const button = page.locator('.at-action button', { hasText: /deactivate/i });
  try {
    await button.focus();
    await page.keyboard.press('Enter');
    await expect(button).toHaveText('Click again to deactivate');
    await expect(page.locator('[aria-live]', { hasText: 'Click again to deactivate' })).toHaveCount(1);
    await expect(button).toHaveText('Deactivate & Clean Up', { timeout: 7000 });
    expect((await get(request, '/es/translate-basic/')).status()).toBe(200);

    await button.click();
    await page.waitForTimeout(700); // Sooner than this is a double-click.
    await button.click();
    await expect(page.locator('.at-result.notice-success')).toContainText('Translation is off');
    await expect(page.locator('input[name="anchor_translate_options[enabled]"]')).not.toBeChecked();
  } finally {
    await switchOn(page);
  }
});

for (const [what, gesture] of [
  ['a double-click', async (page, button) => button.dblclick()],
  ['two quick clicks', async (page, button) => { await button.click(); await button.click(); }],
  ['a held-down Enter key', async (page, button) => {
    await button.focus();
    await page.keyboard.down('Enter');
    await page.waitForTimeout(700);
    await page.keyboard.down('Enter'); // A second "down" without "up" is auto-repeat.
    await page.keyboard.down('Enter');
    await page.keyboard.up('Enter');
  }],
]) {
  test(`${what} only arms the button`, async ({ page }) => {
    await logIn(page);
    await page.goto(settings);
    let posted = false;
    page.on('request', (sent) => { posted = posted || sent.url().includes('admin-post.php'); });
    const button = page.locator('.at-action button', { hasText: /deactivate/i });
    await gesture(page, button);
    await page.waitForTimeout(1000);
    expect(posted).toBe(false);
    await expect(button).toHaveText('Click again to deactivate');
  });
}

test('Enter arms and Space confirms', async ({ page }) => {
  await logIn(page);
  await page.goto(settings);
  const button = page.locator('.at-action button', { hasText: /deactivate/i });
  try {
    await button.focus();
    await page.keyboard.press('Enter');
    await page.waitForTimeout(700);
    await page.keyboard.press('Space');
    await expect(page.locator('.at-result.notice-success')).toContainText('Translation is off');
  } finally {
    await switchOn(page);
  }
});

test('without JavaScript the first click only asks', async ({ browser }) => {
  const context = await browser.newContext({ javaScriptEnabled: false });
  const page = await context.newPage();
  await logIn(page, false);
  await page.goto(settings);
  await page.getByRole('button', { name: 'Deactivate & Clean Up' }).click();
  await expect(page.locator('.at-result')).toContainText('Are you sure?');
  await expect(page.locator('input[name="anchor_translate_options[enabled]"]')).toBeChecked();
  await expect(page.getByRole('button', { name: 'Yes, deactivate and delete translations' })).toBeVisible();
  await context.close();
});

test('the English page and its Spanish copy offer the same hreflang set and each its own canonical', async ({ request }) => {
  const head = async (path) => {
    const html = await (await get(request, path)).text();
    return {
      hreflang: [...html.matchAll(/<link rel="alternate" hreflang="([^"]+)" href="([^"]+)"/g)].map(([, code, href]) => [code, href]),
      canonical: [...html.matchAll(/<link rel="canonical" href="([^"]+)"/g)].map(([, href]) => new URL(href).pathname),
    };
  };
  const english = await head('/translate-basic/?utm_source=ad');
  const spanish = await head('/es/translate-basic/?utm_source=ad');

  expect(english.hreflang.map(([code]) => code)).toEqual(['en', 'es', 'x-default']);
  expect(english.hreflang.map(([, href]) => new URL(href).pathname)).toEqual(['/translate-basic/', '/es/translate-basic/', '/translate-basic/']);
  expect(spanish.hreflang).toEqual(english.hreflang);
  expect(JSON.stringify(english.hreflang)).not.toContain('utm_');
  expect(english.canonical).toEqual(['/translate-basic/']);
  expect(spanish.canonical).toEqual(['/es/translate-basic/']);
});
