# Anchor Translate: single-request rebuild (design)

## The promise
1. Staff edit the English page only. No translated posts exist in WordPress and nobody ever updates one.
2. Every public page has a real, server-rendered URL per language (`/es/about/`) that Google can index and rank.
3. An edit shows up in every language on the next visit. Only changed sentences are bought again.

## Why rebuild
The 2026-12-27 review reproduced these faults, all rooted in the site fetching its own page over HTTP: site-wide stalls, lost form posts, empty carts, wrong page on fetch failure, dropped headers, followed redirects. Separately: DOMDocument damages valid pages, `wp_cache_flush()` deletes bought translations under an object cache, and the daily cap leaks under parallel traffic (91,872 characters billed against 20,000).

## Design
**One request.** When the module boots, a `/es/` prefix is removed from `REQUEST_URI` and remembered. WordPress then routes and renders the English page normally: forms, sessions, status codes, headers and redirects all work. An outermost output buffer is translated on `shutdown`. Prototyped 2026-12-27: POST saved, 404 stayed 404, `X-Robots-Tag` survived, old-slug 301 went to `/es/about/`. No rewrite rules, so activation and language changes apply at once.

**Read, don't re-serialise.** A `WP_HTML_Tag_Processor` subclass finds text by byte offset and replacements are spliced in. Untouched markup stays byte-identical. Prototyped on conditional comments, `@click`, SVG, JSON-LD and a 3 MB script. Needs WordPress 6.5+.

**Whole sentences.** A segment is a run of text and inline tags inside one block. Inline tags are sent as bare numbered placeholders, so "Call <strong>today</strong> for a free visit" is translated as one sentence.

**No page cache of our own.** Parsing 3,000 rows took 0.05s and phrases load in one query. Dropping the render cache removes its invalidation, growth and cross-visitor leak risks. The host page cache still fronts everything.

**Phrases live in a table** and do not expire while in use. Unused for 180 days: deleted.

**Spending is reserved before each batch, atomically.** Daily cap (20,000) and one-time warm pool keep their current values. Batches bought before a refusal are kept, so a page larger than the cap completes over several days.

**What may reach Google.** Only anonymous GETs of public pages with no query args beyond tracking args and `page`/`paged`. Everything else (POST responses, logged-in visitors, visitors with a cart, searches, 404s, unknown query args) runs *cache-only*: stored phrases are used, anything else stays English. Clients are medical and dental; a name echoed by a form must never leave the site.

| Situation | Result |
|---|---|
| Buying blocked by cap, lock, time limit or breaker, under 90% of the text (characters of the original) stored | uncached 302 to the English URL |
| Buying blocked, 90% or more stored | translated page sent uncached, the rest in English |
| Cart, checkout, account, password-protected page (GET) | uncached 302 to the English URL |
| Not `text/html`, or status 5xx | passed through untouched |
| `/es/wp-*`, `/es/xmlrpc.php` | uncached 302 to the unprefixed URL (GET); not prefixed by us anywhere |

**SEO.** The SEO plugin's own canonical is localised when same-host and otherwise kept. One reciprocal hreflang cluster is printed on every language's page, never on 404 or search. A translated-URL sitemap is served and listed in robots.txt.

## Known limits
Content loaded later by JavaScript/AJAX stays English. URL slugs stay English. Machine translation is unreviewed; per-phrase manual corrections are out of scope.
