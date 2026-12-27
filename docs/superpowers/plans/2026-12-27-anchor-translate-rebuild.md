# Anchor Translate Rebuild Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Translated pages that maintain themselves from the English page, can rank in each language, and cannot break the site or overspend.

**Architecture:** Strip the language prefix before WordPress routes, render the real page in the same request, translate the buffered output by splicing whole-sentence translations into the original bytes. Phrases and spend live in custom tables. The self-HTTP fetch, DOMDocument, rewrite rules and render cache are deleted.

**Tech Stack:** PHP 8.1+, WordPress 6.5+ HTML API, Google Translation v2, PHPUnit 9, Playwright.

**Spec:** `docs/superpowers/specs/2026-12-27-anchor-translate-rebuild-design.md`

## Global Constraints
- Branch `feat/translate-single-request`, worktree `anchor-tools-wt-translate`. Stage explicit paths only.
- Files under 1,000 lines, functions under 150. Text domain `anchor-schema`. `update_option(..., false)`.
- Option key `anchor_translate_options`, both shortcodes and their `style` values stay compatible.
- Daily cap 20,000 characters (`Budget::limit()` filter) and the existing `WARM_ALLOWANCE` are unchanged.
- Google is always stubbed in tests. Paid calls happen only in Task 9.
- No native browser dialogs. Never commit `*.min.*`.
- Subagents: Sonnet minimum, Opus for the whole-branch review, `model` always explicit.
- PHPUnit needs its own MySQL database; the wp-env Docker disk is full, so use a private MariaDB, not `wordpress_test`.

## Review Focus
- A form response echoes the visitor's name or symptoms: nothing from it is sent to Google. (Task 5)
- WordPress in a subdirectory (`/site/es/about/`): routes and links work. (Tasks 1, 4)
- Google drops or reorders an inline tag: links and bold text survive, no placeholder is visible. (Task 3)
- Another plugin leaves its own output buffer open or calls `exit`: the page still arrives complete, once. (Task 5)
- WordPress older than 6.5: module stays off with an admin notice, English site unaffected. (Task 5)

---

## Release A (3.55.0): core

### Task 1: Request routing
**Files:** Create `anchor-translate/includes/class-request.php`, `tests/class-anchor-translate-testcase.php`, `tests/test-translate-request.php`; modify `class-language.php`.

**Interfaces, produces:**
- `Anchor_Translate_Request::parse( string $uri, string $home_path, array $codes ): ?array` returning `[ 'lang' => string, 'uri' => string ]`
- `Anchor_Translate_Request::boot( Anchor_Translate_Language $l ): void` rewrites `$_SERVER['REQUEST_URI']`, adjusts `PATH_INFO`
- `Anchor_Translate_Language::set_current( string $code ): void`; `get_current()` returns it, else the default
- Test case helpers `stub_google( callable $fn ): void`, `google_calls(): array`

- [ ] **Step 1: Failing tests**
```php
$c = [ 'es', 'pt-br' ];
$this->assertSame( ['lang'=>'es','uri'=>'/about/?a=1'], R::parse( '/es/about/?a=1', '/', $c ) );
$this->assertSame( ['lang'=>'es','uri'=>'/'], R::parse( '/es', '/', $c ) );
$this->assertSame( ['lang'=>'pt-br','uri'=>'/site/x/'], R::parse( '/site/pt-br/x/', '/site/', $c ) );
$this->assertNull( R::parse( '/essential-care/', '/', $c ) );
$this->assertNull( R::parse( '/about/es/', '/', $c ) );
$this->assertNull( R::parse( '/es/wp-login.php', '/', $c ) );
$this->assertNull( R::parse( '/es/wp-json/wp/v2/posts', '/', $c ) );
$this->assertNull( R::parse( '/es/xmlrpc.php', '/', $c ) );
```
Plus `test_boot_sets_language_without_rewrite_rules`: after `boot()`, `go_to()` of the stripped URI resolves the page and `get_current()` is `es`.
- [ ] **Step 2:** Run `vendor/bin/phpunit --filter Translate_Request`; expect class-not-found failures.
- [ ] **Step 3:** Implement. Encoded query strings must pass through byte-for-byte (`?s=AT%26T`).
- [ ] **Step 4:** Rerun; expect PASS. **Step 5:** Commit `feat(translate): route language prefixes without rewrite rules`.

### Task 2: Phrase store and spend ledger
**Files:** Create `includes/class-schema.php`, `includes/class-phrase-store.php`, `tests/test-translate-store.php`, `tests/test-translate-budget.php`; rewrite `includes/class-budget.php`; modify `uninstall.php`.

**Interfaces, produces:**
- Tables `{prefix}anchor_translate_phrases` (`lang varchar(20)`, `hash char(32)`, `translation longtext`, `last_used date`, PK `lang,hash`) and `{prefix}anchor_translate_ledger` (`bucket varchar(10)` PK holding `Y-m-d` or `warm`, `chars bigint unsigned`)
- `Phrase_Store::get_many( array $texts, string $lang ): array` (text => translation, one query per 500), `put_many( array $map, string $lang ): void`, `prune(): int`
- `Budget::reserve( int $chars ): ?string` (bucket charged, or null), `refund( int $chars, string $bucket ): void`, `spent_today(): int`, `warm_remaining(): int`, `grant_warm_allowance(): void`

- [ ] **Step 1: Failing tests**
  - reserve: cap 100, `reserve(60)` returns today, second `reserve(60)` returns null, `spent_today()` is 60
  - warm: cap 100, warm 50, spent 100: `reserve(50)` returns `'warm'`, then `reserve(1)` is null
  - cap filter returning 0 means nothing daily may be spent
  - refund restores the bucket and never goes below zero
  - `wp_cache_flush()` then `get_many()` still returns the phrase
  - prune removes a row last used 181 days ago and keeps one used today
  - race: 6 parallel PHP processes reserving 5,000 against 20,000 succeed exactly 4 times
- [ ] **Step 2:** Run; expect FAIL.
- [ ] **Step 3:** Implement. Reservation must be one conditional SQL write (`UPDATE … SET chars = chars + %d WHERE bucket = %s AND chars + %d <= %d` after `INSERT IGNORE` of a zero row); success is one affected row. `get_many` refreshes `last_used` only when older than 30 days. Prune daily by WP-Cron. Carry over the old option's warm balance and today's spend on first install.
- [ ] **Step 4:** PASS. **Step 5:** Commit `feat(translate): durable phrase table and atomic spend ledger`.

### Task 3: Buying translations
**Files:** Rewrite `includes/class-google-provider.php`; create `includes/class-segment.php`, `tests/test-translate-provider.php`, `tests/test-translate-segment.php`.

**Interfaces**
- Consumes: Task 2.
- Produces: `Segment::encode( string $html, array $preserve ): Segment` with `->wire`; `Segment::decode( string $translated ): ?string` (null when placeholders do not match); `Provider::translate( array $wire, string $lang, bool $cache_only ): array{found: array, missing: array, blocked: bool}`; `Provider::test_connection( string $source, string $target ): string|WP_Error`

- [ ] **Step 1: Failing segment tests**
  - `Call <strong class="x">today</strong> for a <a href="/x">free</a> visit.` has wire `Call <b id="1">today</b> for a <a id="2">free</a> visit.`
  - decode of a reordered `Una visita <a id="2">gratis</a>: llame <b id="1">hoy</b>.` restores the original tags and attributes
  - missing, duplicated or badly nested id: `null`
  - `<img onerror=…>` or `<script>` in the response comes out escaped
  - preserved phrase `Acme Corp` is wired as `<span translate="no" id="n">` and returns verbatim even if altered; nested phrases (`Token Plus`, `Token`) leave no marker
  - text without letters (`(480) 555-1234`) is never sent
- [ ] **Step 2: Failing provider tests**
  - second identical call sends nothing; duplicates are sent once
  - a batch stays within 100 strings and 90,000 bytes of body
  - `cache_only` never calls Google and lists the misses
  - ledger refusal midway: earlier batches are stored, `blocked` is true
  - HTTP 403 refunds; HTTP 500 does not; either opens the breaker, and the next call makes no request
  - `test_connection` always makes a real request and ignores stored phrases
- [ ] **Step 3:** Implement with `format=html`. Breaker: 5 minutes, doubling to 60, cleared by a success. When `decode()` is null, buy that segment's text runs separately and store the assembled result, so it is not retried on each view.
- [ ] **Step 4:** PASS. **Step 5:** Commit `feat(translate): sentence-level buying with circuit breaker`.

### Task 4: Page translator and links
**Files:** Create `includes/class-html-reader.php` (Tag Processor subclass), `includes/class-page-translator.php`, `tests/test-translate-page.php`, `tests/test-translate-links.php`, `tests/fixtures/translate/*.html`; modify `class-language.php`.

**Interfaces**
- Consumes: Task 3.
- Produces: `Page_Translator::translate( string $html, string $lang, bool $cache_only ): array{html: string, missing: int, blocked: bool}`; `translate_fragment( string $html, string $lang, bool $cache_only ): string`; `Language::localize_url( string $url, string $lang, string $base = '' ): string`

- [ ] **Step 1: Failing damage tests.** With an identity stub and no URL changes, output is byte-identical to input apart from `<html lang>` for fixtures covering: IE conditional comment, commented-out script, `@click`/`:class`, inline SVG, JSON-LD, 3 MB inline script, UTF-8 text before the charset tag, Divi page, WooCommerce product page.
- [ ] **Step 2: Failing coverage tests.** Translated: block text, `title`, `alt`, `placeholder`, `aria-label`, submit/button `value`, `<option>` text (adding `value="original"` when it had none, so submitted data is unchanged), `<title>`, description, og and twitter title/description. Not translated: script, style, code, pre, textarea, svg, `.notranslate`, `.skiptranslate`, `translate="no"`, `exclude_selectors` (`class` and `id` only, not `data-class`). `ar`, `he`, `fa`, `ur` get `dir="rtl"`.
- [ ] **Step 3: Failing link tests** (base `/services/`, lang `es`): `/about/` and same-host absolute become `/es/about/`; `?page=2` becomes `/es/services/?page=2`; `team/` becomes `/es/services/team/`; `/es/about/` stays; unchanged: `sms:`, `skype:`, `whatsapp:`, `data:`, `tel:`, `#x`, other hosts, `/wp-login.php`, `/wp-comments-post.php`, `/wp-json/`, any path with a file extension, `.anchor-translate-link`. Repeat the first in a subdirectory install. Trailing slash follows the site's permalink structure.
- [ ] **Step 4:** Run; expect FAIL. **Step 5:** Implement: collect text and attributes, one provider call, set attributes through the public API, then splice text by offset.
- [ ] **Step 6:** PASS, and a 3,000-row page takes under 0.5s. **Step 7:** Commit `feat(translate): translate in place without re-serialising the page`.

### Task 5: Wire it together and delete the old path
**Files:** Create `includes/class-response.php`, `includes/class-cache-purger.php`, `tests/test-translate-response.php`, `e2e/translate.spec.js`; modify `anchor-translate.php`, `class-shortcode.php`, `anchor-tools.php` (registry description), `bin/e2e-seed.sh`; delete `class-response-translator.php`, `assets/anchor-translate.js`.

**Interfaces**
- Consumes: Tasks 1 to 4.
- Produces: `Response::cache_only(): bool`; `Response::decide( int $status, string $content_type, string $html ): array{action: 'pass'|'send'|'redirect', html: string}`

- [ ] **Step 1: Failing PHP tests**
  - `cache_only()` is true for POST, logged-in, `woocommerce_items_in_cart` cookie, search, 404, `?foo=1`; false for anonymous GET, `?utm_source=x`, `?paged=2`
  - a POST response containing `Jane Doe` produces no Google call
  - blocked with missing phrases redirects; blocked with everything stored sends the translation
  - `application/json`, `text/plain` and status 500 pass through unchanged
  - cart, checkout, account and password-protected GETs redirect; the same pages by POST do not
  - two simultaneous first views of one page: one buys, the other redirects
  - saving a post does not call `wp_cache_flush()`; `KinstaCache/purgeImmediate` gains that post's URL per language; a non-viewable post type purges nothing
  - WordPress below 6.5: nothing hooks, admin notice shown
- [ ] **Step 2: Failing browser tests** (Google stubbed by an mu-plugin in the seed): form on `/es/` saves and shows its thank-you; a 404 stays 404; an old slug 301s to its `/es/` URL; an off-site redirect goes off-site; the switcher marks Español active; adding `fr` routes at once; an unclosed third-party buffer and a template calling `exit` both give one complete page.
- [ ] **Step 3:** Implement. Buffer opens in `boot()`; translation runs on `shutdown` at priority -1000 after flushing inner buffers. Same-host `wp_redirect` targets are localised, off-site and `wp-*` are not. Per-page lock is MySQL `GET_LOCK` with zero wait. All redirects send `nocache_headers()`. Purge equivalents: `rocket_clean_files`, `w3tc_flush_url`, `litespeed_purge_url`. Settings changes still purge the whole page cache, but never the object cache. Delete old transients, rewrite option and rules once on upgrade. Staff viewing a partly translated page see "N phrases not translated yet" in the admin bar.
- [ ] **Step 4:** Run `composer test` and `npx playwright test e2e/translate.spec.js`; expect PASS. **Step 5:** `grep -rn 'X-Anchor-Translate-Internal\|DOMDocument\|wp_cache_flush' anchor-translate` prints nothing. **Step 6:** Commit `feat(translate): render translated pages in a single request`.

### Task 6: Canonical and hreflang
**Files:** Create `includes/class-seo.php`, `tests/test-translate-seo.php`; modify `anchor-translate.php`.

**Interfaces, produces:** `Seo::print_hreflang(): void`, `Seo::localize_head( string $html, string $lang ): string`

- [ ] **Step 1: Failing tests:** `/about/` and `/es/about/` print the same en, es, x-default set; none on 404, search, feed or preview; same-host canonical is localised even when it points at a different page; off-site canonical is untouched; exactly one canonical remains; tracking args never appear; `og:url` is localised and `og:locale` is `es_ES`; non-slash permalinks match the real URL.
- [ ] **Step 2:** FAIL, implement, PASS. **Step 3:** Commit `fix(translate): reciprocal hreflang, respect source canonical`.

### Task 7: Settings screen
**Files:** Create `includes/class-admin.php` (moved from `anchor-translate.php`), `tests/test-translate-admin.php`.

- [ ] **Step 1: Failing tests:** first-ever save grants the warm pool; `en:English\n!!:Bad` keeps `en` and reports `!!`; a language code equal to an existing top-level page slug warns; the default language must be in the list; "Test Translation API" fails with a rejected key; every action needs `manage_options` and its nonce.
- [ ] **Step 2:** FAIL, implement, PASS. Show spend today, warm pool left, stored phrases, and breaker state with its retry time in site time. Replace `confirm()` with a two-click button ("Click again to deactivate", 5 seconds).
- [ ] **Step 3:** Commit `feat(translate): honest settings screen`.

**Gate A:** full `composer test` and Playwright, Opus whole-branch review, PR with CodeRabbit on (schema and money paths). Owner approves the merge and the 3.55.0 tag.

## Release B (3.56.0): ranking and coverage

### Task 8: Sitemap, popups and menus
**Files:** Create `includes/class-sitemap.php`, `tests/test-translate-sitemap.php`; modify `anchor-universal-popups/anchor-universal-popups.php` (~1363), `anchor-mega-menu/anchor-mega-menu.php` (~338).

**Interfaces, produces:** `/anchor-translate-sitemap.xml` (index, 1,000 URLs per part); filter `anchor_tools_snippet_html( string $html, string $module ): string`

- [ ] **Step 1: Failing tests:** lists each public post's URL per language with hreflang alternates; excludes drafts, password-protected, Yoast and Rank Math noindex, cart/checkout/account; `robots.txt` gains one `Sitemap:` line; empty when the module is off; popup and menu HTML is translated on `/es/` and untouched on English pages; their `css` and `js` never change.
- [ ] **Step 2:** FAIL, implement, PASS. **Step 3:** Commit `feat(translate): sitemap plus popup and menu translation`.

### Task 9: Real-world check and rollout
- [ ] **Step 1:** Translate three saved sample pages through real Google (under $1). Confirm inline tags and preserved names survive and sentences read naturally. Report the actual character count and cost.
- [ ] **Step 2:** List sites with Translate on (read-only WP-CLI), with their WordPress version and object cache status.
- [ ] **Step 3:** On one Kinsta staging copy: form post, cart, switcher, edit-to-Spanish refresh time, `X-Kinsta-Cache` headers, and 20 parallel uncached `/es/` hits while timing an English page.
- [ ] **Step 4:** With the owner's yes, release one live site, watch spend for 48 hours, then the rest. Submit the new sitemap in Search Console.

**Cost note:** sentence-level phrases replace the stored fragments, so each live site is bought once more. The one measured site was 145,000 characters, about $3.
**Rollback:** the existing Activate switch turns every `/es/` URL off. The previous version can be reinstalled: its settings are kept, but its warm pool starts at zero, so it is limited to the daily cap.
