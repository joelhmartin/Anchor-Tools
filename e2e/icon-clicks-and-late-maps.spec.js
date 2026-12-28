// @ts-check
const path = require('path');
const { test, expect } = require('@playwright/test');

/**
 * Two front-end contracts, tested on a bare page with the real source files (no seed, no network):
 *
 * - a close button works when the click lands on the SVG icon inside it;
 * - a Google map starts when Maps arrives after the script that needs it, which is what
 *   Anchor Compliance causes by holding the Maps script until consent is known.
 */

const asset = (file) => path.join(__dirname, '..', file);
const ICON = '<svg width="20" height="20" viewBox="0 0 20 20"><path d="M0 0h20v20H0z"/></svg>';

/** Loads a stub Google Maps the way the consent runtime does: a script tag added later. */
async function maps(page) {
  await page.route('https://maps.test/js', (route) => route.fulfill({
    contentType: 'text/javascript',
    body: `(function(){
      function Any(){ return new Proxy(function(){}, { get: function(t, k){ return k === 'getZoom' ? function(){ return 10; } : function(){}; } }); }
      window.mapsMade = 0;
      window.google = { maps: { Map: function(){ window.mapsMade++; return Any(); }, InfoWindow: Any, Geocoder: Any, Marker: Any, LatLngBounds: Any, Data: Any } };
    })();`,
  }));
  await page.evaluate(() => new Promise((resolve) => {
    const s = document.createElement('script');
    s.src = 'https://maps.test/js';
    s.onload = resolve;
    document.head.appendChild(s);
  }));
}

test('popup closes when the X icon itself is clicked', async ({ page }) => {
  await page.setContent('<button class="open-me">Open</button>');
  await page.evaluate((icon) => {
    window.AnchorIcons = { xmark: icon };
    window.UP_SNIPPETS = [{ id: 1, mode: 'html', html: '<p>Hello</p>', css: '', js: '', trigger: { type: 'class', value: 'open-me' }, frequency: { mode: 'always', cooldownMinutes: 0 } }];
  }, ICON);
  await page.addStyleTag({ path: asset('anchor-universal-popups/assets/frontend.css') });
  await page.addScriptTag({ path: asset('anchor-universal-popups/assets/frontend.js') });
  await page.evaluate(() => document.dispatchEvent(new Event('DOMContentLoaded'))); // popups are built on it
  await page.click('.open-me');
  const modal = page.locator('.up-modal');
  await expect(modal).toBeVisible({ timeout: 3000 });
  await page.waitForTimeout(100); // clicks within 50 ms of opening are ignored on purpose
  await modal.locator('.up-modal__close svg').click();
  await expect(modal).toBeHidden({ timeout: 3000 });
});

test('store finder starts when Google Maps arrives late', async ({ page }) => {
  await page.setContent('<div data-anchor-store-locator><input data-anchor-store-search><div data-anchor-store-map></div><div data-anchor-store-results></div></div>');
  await page.evaluate(() => {
    window.ANCHOR_STORE_LOCATOR = { locations: [{ id: 1, title: 'Near', lat: 32.7, lng: -96.8 }], defaultLat: 32.7, defaultLng: -96.8, radiusMiles: 100 };
  });
  await page.addScriptTag({ path: asset('assets/anchor-maps-ready.js') });
  await page.addScriptTag({ path: asset('anchor-store-locator/assets/frontend.js') });
  await expect(page.locator('.anchor-store-card')).toHaveCount(0);
  await maps(page);
  await expect(page.locator('.anchor-store-card')).toHaveCount(1, { timeout: 3000 });
  expect(await page.evaluate(() => window.mapsMade)).toBe(1);
});

test('location map starts when Google Maps arrives late', async ({ page }) => {
  await page.setContent('<div><div class="al-map" data-al-map=\'{"markers":[]}\'></div></div>');
  await page.addScriptTag({ path: asset('assets/anchor-maps-ready.js') });
  await page.addScriptTag({ path: asset('anchor-locations/assets/frontend.js') });
  await maps(page);
  await expect.poll(() => page.evaluate(() => window.mapsMade), { timeout: 3000 }).toBe(1);
});
