/**
 * Anchor Compliance — front-end consent runtime.
 *
 * Vanilla JS. No jQuery, no ES modules, no build step. This file is enqueued
 * in the footer and runs before jQuery is registered, so nothing here may
 * assume a library, a polyfill, or module scope.
 *
 * Syntax target is deliberately conservative (ES5: `var`, `function`, no
 * arrow functions, no optional chaining, no nullish coalescing) because a
 * parse error in this file does not degrade gracefully — it would leave every
 * blocked tracker permanently blocked and the banner permanently unclickable
 * on every page of the site.
 *
 * Contracts this file implements (all verified against the task reports):
 *   - Task 9 — `window.AnchorComplianceData` payload, banner DOM ids/classes,
 *     `data-anchor-action` values, `data-anchor-category` toggles, the
 *     `#anchor-cmp-live` region, and the five `--acmp-*` custom properties.
 *   - Task 6 — neutralized-tag shape: `type="text/plain"`,
 *     `data-anchor-consent="CATEGORY"`, `data-anchor-src="URL"`, and the
 *     `<span class="anchor-cmp-placeholder">` / `[data-anchor-accept]`
 *     placeholder that precedes a blocked `<iframe>`.
 *   - Task 8 — `POST {restUrl}` with `{consent_id, categories, method}`,
 *     no nonce, fire-and-forget, any 200 is success.
 *
 * Execution order in this file matters and is documented section by section.
 */
(function () {
	'use strict';

	/* ===================================================================
	 * SECTION -1 — Re-execution guard.
	 *
	 * A concatenating optimizer, a double enqueue, or a page builder that
	 * prints the footer twice can run this IIFE a second time. Without a
	 * guard the second run rebinds the document-level click/keydown
	 * listeners (every action fires twice), replaces window.AnchorConsent
	 * (dropping every subscriber the first instance collected), and spins
	 * up a second MutationObserver. The version check means a FUTURE build
	 * with a different API shape is still allowed to take over from a
	 * stale copy; an identical build never runs twice.
	 * =================================================================== */
	var API_VERSION = 2; // see the contract above `var api` (SECTION 17)
	if (window.AnchorConsent && window.AnchorConsent.version === API_VERSION) {
		return;
	}

	/* ===================================================================
	 * SECTION 0 — First-touch attribution capture.
	 *
	 * This MUST be the very first statement that runs. `document.referrer`
	 * and the landing URL are only trustworthy before any other script has
	 * had a chance to navigate, history.replaceState() the query string
	 * away, or strip UTM parameters. Several common WordPress plugins do
	 * exactly that on DOMContentLoaded.
	 *
	 * It is captured into a plain in-memory variable and NOTHING ELSE.
	 * No cookie, no localStorage, no sessionStorage — no storage at all —
	 * until a consent decision exists that covers CallTrackingMetrics'
	 * category. Reading `document.referrer` into a variable is not
	 * "storing information on the terminal equipment of a subscriber", so
	 * ePrivacy Art. 5(3) is simply not engaged by this section.
	 * =================================================================== */
	var firstTouch = {
		referrer: document.referrer || '',
		landing: location.href,
		query: location.search || ''
	};

	/**
	 * ACCEPTED LIMITATION — first-touch loss in strict regions.
	 *
	 * In a strict (consent-required) region we may not write `firstTouch`
	 * anywhere until the visitor consents. A visitor who lands on /pricing
	 * from a Google Ads click, browses to /about and /contact, and only then
	 * clicks "Accept All" will have `firstTouch` reflect /contact — the page
	 * they were on when they consented — not /pricing. The original referrer
	 * and gclid are gone, because the only lawful place to have kept them
	 * across those navigations was storage we were not allowed to use.
	 *
	 * This is deliberate and is not a bug to be "fixed" by writing the
	 * snapshot earlier. Losing attribution costs money; writing identifiers
	 * before consent costs a regulatory finding. A same-page consent (the
	 * overwhelmingly common case, since the banner is shown on the landing
	 * page) gives CTM attribution identical to an unblocked load.
	 */
	var FIRST_TOUCH_KEY = 'anchor_cmp_ft';

	/* ===================================================================
	 * SECTION 1 — Payload bootstrap.
	 * =================================================================== */

	var D = window.AnchorComplianceData;

	// Bail silently. The module can be disabled, or an aggressive HTML
	// optimizer can strip the inline payload; either way there is nothing
	// to do and throwing here would break unrelated footer scripts.
	if (!D || typeof D !== 'object') {
		return;
	}

	var ALL_CATEGORIES = ['necessary', 'functional', 'analytics', 'marketing'];
	// Mirrors Anchor_Compliance_Consent_Log::VALID_METHODS. 'do_not_sell'
	// records the [anchor_do_not_sell] opt-out and 'placeholder' the
	// per-embed "Accept & Load" button, so the audit log can distinguish
	// them from a full preference-center save.
	var VALID_METHODS = ['banner', 'preference_center', 'gpc', 'api', 'do_not_sell', 'placeholder'];

	// Normalize the numeric payload fields once; they arrive as ints but a
	// hand-edited filter could hand us strings.
	var POLICY_VERSION = parseInt(D.policyVersion, 10);
	var LIFETIME_DAYS = parseInt(D.lifetimeDays, 10);
	if (isNaN(POLICY_VERSION)) { POLICY_VERSION = 0; }
	if (isNaN(LIFETIME_DAYS) || LIFETIME_DAYS <= 0) { LIFETIME_DAYS = 365; }

	var COOKIE_NAME = D.cookieName || 'anchor_consent';
	var COOKIE_PATTERNS = (D.cookiePatterns && typeof D.cookiePatterns === 'object') ? D.cookiePatterns : {};
	var STORAGE_PATTERNS = (D.storagePatterns && typeof D.storagePatterns === 'object') ? D.storagePatterns : {};
	var SIGNAL_MAP = (D.signalMap && typeof D.signalMap === 'object') ? D.signalMap : {};
	var I18N = (D.i18n && typeof D.i18n === 'object') ? D.i18n : {};
	var CTM = (D.ctm && typeof D.ctm === 'object') ? D.ctm : { enabled: false, category: 'marketing' };

	/* ===================================================================
	 * SECTION 2 — Tiny DOM / language helpers.
	 *
	 * Deliberately hand-rolled rather than relying on NodeList.prototype
	 * .forEach, Element.prototype.closest, Array.from or ChildNode.remove,
	 * all of which are missing from Safari versions still in the wild on
	 * older iPads that clients' customers genuinely use.
	 * =================================================================== */

	function each(list, fn) {
		if (!list) { return; }
		for (var i = 0; i < list.length; i++) {
			fn(list[i], i);
		}
	}

	function qsa(selector, context) {
		try {
			return (context || document).querySelectorAll(selector);
		} catch (e) {
			return [];
		}
	}

	function qs(selector, context) {
		try {
			return (context || document).querySelector(selector);
		} catch (e) {
			return null;
		}
	}

	function inArray(needle, haystack) {
		if (!haystack) { return false; }
		for (var i = 0; i < haystack.length; i++) {
			if (haystack[i] === needle) { return true; }
		}
		return false;
	}

	function hasOwn(obj, key) {
		return Object.prototype.hasOwnProperty.call(obj, key);
	}

	function detach(node) {
		if (node && node.parentNode) {
			node.parentNode.removeChild(node);
		}
	}

	/** Element.closest() with a manual walk-up fallback. */
	function closest(node, selector) {
		var el = node;
		// A click can land on a text node (Firefox) or on an SVG icon inside
		// a button; start from the nearest element either way.
		while (el && el.nodeType !== 1) { el = el.parentNode; }
		while (el && el.nodeType === 1) {
			if (el.closest) {
				try { return el.closest(selector); } catch (e) { /* fall through */ }
			}
			var matches = el.matches || el.msMatchesSelector || el.webkitMatchesSelector;
			if (matches) {
				try {
					if (matches.call(el, selector)) { return el; }
				} catch (e) { /* ignore */ }
			}
			el = el.parentNode;
		}
		return null;
	}

	/**
	 * Decode HTML entities in a string destined for `textContent`.
	 *
	 * Every `content.*` setting is stored through `wp_kses_post()`, which
	 * entity-encodes bare specials — the `placeholder_button` default
	 * "Accept & Load" comes back as "Accept &amp; Load" the first time the
	 * settings form posts that field. Strings we inject as trusted markup
	 * (notice_body, dns_label, via innerHTML) are decoded by the HTML parser
	 * for free; strings we assign to `textContent` are NOT, so "&amp;" would
	 * render literally to the visitor.
	 *
	 * A detached <textarea> is the decoder because its content model is
	 * RCDATA: markup inside is parsed as text, so no element is ever
	 * constructed and no handler can fire. Assigning the same string to a
	 * <div>'s innerHTML would be an XSS primitive; this is not.
	 */
	var entityDecoder = null;
	function decodeEntities(str) {
		var s = String(str);
		if (s.indexOf('&') === -1) { return s; }
		try {
			if (!entityDecoder) { entityDecoder = document.createElement('textarea'); }
			entityDecoder.innerHTML = s;
			return entityDecoder.value;
		} catch (e) {
			// Explicit fallback for the five specials wp_kses_post produces.
			return s.replace(/&lt;/g, '<').replace(/&gt;/g, '>')
				.replace(/&quot;/g, '"').replace(/&#0?39;/g, "'")
				.replace(/&amp;/g, '&');
		}
	}

	/** A `content.*` string, entity-decoded, ready for textContent. */
	function i18nText(key, fallback) {
		var raw = (I18N && I18N[key]) ? String(I18N[key]) : '';
		return raw ? decodeEntities(raw) : fallback;
	}

	function setHidden(el, hidden) {
		if (!el) { return; }
		if (hidden) {
			el.setAttribute('hidden', 'hidden');
		} else {
			el.removeAttribute('hidden');
		}
	}

	/* ===================================================================
	 * SECTION 3 — Cookie read / write, and the base64url codec.
	 *
	 * The encoding mirrors Anchor_Compliance_Consent_State::encode/decode
	 * exactly: JSON, base64, `+/` swapped for `-_`, trailing `=` removed.
	 * PHP's base64_decode() in strict mode accepts unpadded input, so the
	 * padding-free form round-trips both directions.
	 * =================================================================== */

	function readRawCookie(name) {
		var target = name + '=';
		var parts = document.cookie ? document.cookie.split(';') : [];
		for (var i = 0; i < parts.length; i++) {
			var part = parts[i];
			while (part.charAt(0) === ' ') { part = part.substring(1); }
			if (part.indexOf(target) === 0) {
				return part.substring(target.length);
			}
		}
		return '';
	}

	/** UTF-8 safe: percent-encode, then map each escape to a byte. */
	function utf8ToBinary(str) {
		return encodeURIComponent(str).replace(/%([0-9A-F]{2})/gi, function (_, hex) {
			return String.fromCharCode(parseInt(hex, 16));
		});
	}

	/** Inverse of utf8ToBinary. Falls back to the raw bytes if not valid UTF-8. */
	function binaryToUtf8(bin) {
		var out = '';
		for (var i = 0; i < bin.length; i++) {
			var code = bin.charCodeAt(i);
			out += '%' + (code < 16 ? '0' : '') + code.toString(16);
		}
		try {
			return decodeURIComponent(out);
		} catch (e) {
			return bin;
		}
	}

	function base64UrlEncode(str) {
		try {
			return window.btoa(utf8ToBinary(str))
				.replace(/\+/g, '-')
				.replace(/\//g, '_')
				.replace(/=+$/, '');
		} catch (e) {
			return '';
		}
	}

	function base64UrlDecode(str) {
		var b64 = String(str).replace(/-/g, '+').replace(/_/g, '/');
		while (b64.length % 4 !== 0) { b64 += '='; }
		try {
			return binaryToUtf8(window.atob(b64));
		} catch (e) {
			return null;
		}
	}

	/**
	 * Mirror of Anchor_Compliance_Consent_State::decode() plus the version
	 * and age validation from ::stored().
	 *
	 * Reading the cookie client-side is not redundant with the server's
	 * `D.hasConsent` / `D.categories`: on a full-page-cached site the payload
	 * baked into the HTML belongs to whichever visitor warmed the cache. The
	 * cookie is the only per-visitor truth available at runtime, so it wins.
	 *
	 * @return {object|null} {id, ts, v, cats:[]} or null.
	 */
	function readStoredConsent() {
		var raw = readRawCookie(COOKIE_NAME);
		if (!raw) { return null; }

		var json = base64UrlDecode(raw);
		if (null === json) { return null; }

		var data;
		try {
			data = JSON.parse(json);
		} catch (e) {
			return null;
		}

		if (!data || typeof data !== 'object' || Object.prototype.toString.call(data.cats) !== '[object Array]') {
			return null;
		}
		if (parseInt(data.v, 10) !== POLICY_VERSION) {
			return null;
		}

		// A missing or non-numeric `ts` is INVALID, not "ageless". PHP casts it
		// with (int), so an absent timestamp becomes 0 and the record is always
		// older than the lifetime — i.e. the server rejects it. Skipping the
		// expiry check on NaN would have the client honor a cookie the server
		// throws away, which shows as a visitor whose banner never reappears
		// while every server-side decision treats them as unconsented.
		var ts = parseInt(data.ts, 10);
		if (isNaN(ts)) {
			return null;
		}

		var age = Math.floor(Date.now() / 1000) - ts;
		// Mirrors PHP: only a POSITIVE age beyond the lifetime expires the
		// record. A negative age means clock skew, not expiry — treating it
		// as expired would silently re-prompt visitors whose clock is fast.
		if (age > LIFETIME_DAYS * 86400) {
			return null;
		}

		return data;
	}

	function writeConsentCookie(id, categories) {
		var payload = {
			id: id,
			ts: Math.floor(Date.now() / 1000),
			v: POLICY_VERSION,
			cats: categories
		};
		var value = base64UrlEncode(JSON.stringify(payload));
		if (!value) { return false; }

		var parts = [
			COOKIE_NAME + '=' + value,
			'path=/',
			'max-age=' + (LIFETIME_DAYS * 86400),
			'SameSite=Lax'
		];
		if ('https:' === location.protocol) {
			parts.push('Secure');
		}
		document.cookie = parts.join('; ');
		return true;
	}

	/**
	 * Did the write actually stick? A document.cookie assignment is not an
	 * API with a return value — with cookies blocked (browser setting, an
	 * extension, some embedded webviews) the assignment is silently
	 * discarded. Without this readback the UI would announce "saved", and
	 * the banner would quietly return on the next page. The id comparison
	 * (not mere presence) also catches a stale earlier record surviving a
	 * write that was dropped.
	 *
	 * @param {string} id The consent_id just written.
	 * @return {boolean}
	 */
	function consentCookiePersisted(id) {
		var stored = readStoredConsent();
		return !!(stored && stored.id === id);
	}

	/* ===================================================================
	 * SECTION 4 — Cookie deletion on withdrawal.
	 * =================================================================== */

	/** Patterns ending in `*` are prefix matches; everything else is exact. */
	function matchesAny(name, patterns) {
		if (!patterns) { return false; }
		for (var i = 0; i < patterns.length; i++) {
			var p = String(patterns[i]);
			if ('*' === p.charAt(p.length - 1)) {
				if (0 === name.indexOf(p.substring(0, p.length - 1))) { return true; }
			} else if (name === p) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Every domain scope a third party could have written the cookie at.
	 *
	 * A tag loaded from a third party sets its cookies on whatever domain
	 * the page is served from, but analytics libraries in particular write
	 * to the registrable parent (`.example.com`) so the value is shared with
	 * subdomains. Deleting only on `location.hostname` leaves the parent-scoped
	 * copy alive and the visitor stays tracked after withdrawing consent —
	 * which is the exact failure a regulator would look for.
	 *
	 * RESIDUAL LIMITATION (accepted, not fixable from here): expiring a
	 * cookie requires reproducing its exact Domain AND Path attributes, and
	 * document.cookie exposes neither. The sweep covers every domain scope
	 * above plus path=/ and every ancestor segment of the CURRENT pathname
	 * (see deletionPaths()). A cookie written host-only on a sibling
	 * subdomain, or with a Path outside the page the visitor withdrew on
	 * (e.g. Path=/shop while withdrawing on /about), survives until the
	 * visitor next loads a page under that scope — at which point the sweep
	 * on that page reaps it. Mainstream trackers (every registry entry) set
	 * Path=/, so in practice this only affects hand-rolled cookies.
	 */
	function deletionDomains() {
		var host = location.hostname;
		var parts = host.split('.');
		var domains = [host, '.' + host];
		if (parts.length > 2) {
			// e.g. www.example.com -> .example.com. For a public-suffix host
			// such as example.co.uk this produces `.co.uk`, which every
			// browser rejects outright — a harmless no-op, not a leak.
			domains.push('.' + parts.slice(-2).join('.'));
		}
		return domains;
	}

	/**
	 * Every Path attribute a cookie reachable from THIS page could carry:
	 * the root, plus each ancestor segment of the current pathname, with and
	 * without a trailing slash (both spellings are seen in the wild and Path
	 * matching in an expiry must be byte-exact). For /blog/post/ that is
	 * ['/', '/blog', '/blog/', '/blog/post', '/blog/post/'].
	 */
	function deletionPaths() {
		var paths = ['/'];
		var segments = (location.pathname || '/').split('/');
		var acc = '';
		for (var i = 0; i < segments.length; i++) {
			if (!segments[i]) { continue; }
			acc += '/' + segments[i];
			paths.push(acc);
			paths.push(acc + '/');
		}
		return paths;
	}

	/**
	 * Delete every cookie belonging to a currently-denied category.
	 *
	 * Only iterates the keys `D.cookiePatterns` actually contains. Task 9
	 * guarantees `necessary` is structurally absent from that object rather
	 * than present-and-empty, so iterating it can never reach a strictly
	 * necessary cookie. The module's own consent cookie is excluded by name
	 * as a second, explicit guard — withdrawing consent must not erase the
	 * record of the withdrawal.
	 */
	function sweepDeniedCookies() {
		var denied = [];
		var granted = [];
		var cat;

		for (cat in COOKIE_PATTERNS) {
			if (!hasOwn(COOKIE_PATTERNS, cat)) { continue; }
			if ('necessary' === cat) { continue; }
			var list = COOKIE_PATTERNS[cat] || [];
			if (state[cat]) {
				granted = granted.concat(list);
			} else {
				denied = denied.concat(list);
			}
		}

		if (!denied.length) { return 0; }

		var domains = deletionDomains();
		var paths = deletionPaths();
		var removed = 0;
		var raw = document.cookie ? document.cookie.split(';') : [];

		for (var i = 0; i < raw.length; i++) {
			var name = raw[i].split('=')[0];
			name = name ? name.replace(/^\s+|\s+$/g, '') : '';
			if (!name) { continue; }
			if (name === COOKIE_NAME) { continue; }
			if (!matchesAny(name, denied)) { continue; }
			// A pattern shared by a still-granted category must survive.
			if (matchesAny(name, granted)) { continue; }

			for (var p = 0; p < paths.length; p++) {
				for (var d = 0; d < domains.length; d++) {
					document.cookie = name + '=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=' + paths[p] + '; domain=' + domains[d];
				}
				// Host-only cookies carry no Domain attribute at all and are
				// only matched by an expiry that likewise omits it.
				document.cookie = name + '=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=' + paths[p];
			}
			removed++;
		}

		return removed;
	}

	/**
	 * Remove every Web Storage key (localStorage AND sessionStorage) that a
	 * registry service of a currently-denied category declared under
	 * `storage`. Both stores are swept because a script may fall back from
	 * one to the other (Anchor Call Tracking keeps its session in
	 * localStorage, else sessionStorage). The module's own keys
	 * (`anchor_cmp_*`) are never touched, as a second guard beside the
	 * registry never listing them.
	 *
	 * @return {number} keys removed.
	 */
	function sweepDeniedStorage() {
		var denied = [];
		var granted = [];
		for (var cat in STORAGE_PATTERNS) {
			if (!hasOwn(STORAGE_PATTERNS, cat) || 'necessary' === cat) { continue; }
			if (state[cat]) {
				granted = granted.concat(STORAGE_PATTERNS[cat] || []);
			} else {
				denied = denied.concat(STORAGE_PATTERNS[cat] || []);
			}
		}
		if (!denied.length) { return 0; }

		var removed = 0;
		var stores = ['localStorage', 'sessionStorage'];
		for (var s = 0; s < stores.length; s++) {
			var store = null;
			try { store = window[stores[s]]; } catch (e) { store = null; } // blocked storage throws
			if (!store) { continue; }
			try {
				// Collect first: removing while indexing shifts the keys.
				var doomed = [];
				for (var i = 0; i < store.length; i++) {
					var key = store.key(i);
					if (!key || 0 === key.indexOf('anchor_cmp_')) { continue; }
					if (matchesAny(key, denied) && !matchesAny(key, granted)) { doomed.push(key); }
				}
				for (var k = 0; k < doomed.length; k++) {
					store.removeItem(doomed[k]);
					removed++;
				}
			} catch (e) { /* storage fault: nothing more to do */ }
		}
		return removed;
	}

	/* ===================================================================
	 * SECTION 5 — Consent state.
	 * =================================================================== */

	/** @type {Object<string,boolean>} the live grant map. */
	var state = {};

	function blankState() {
		var map = {};
		for (var i = 0; i < ALL_CATEGORIES.length; i++) {
			map[ALL_CATEGORIES[i]] = ('necessary' === ALL_CATEGORIES[i]);
		}
		return map;
	}

	/** Mirror of Anchor_Compliance_Consent_State::categories(). */
	function mapFromList(list, defaultGrant) {
		var map = blankState();
		var i;

		if (Object.prototype.toString.call(list) === '[object Array]' && list.length) {
			for (i = 0; i < list.length; i++) {
				if (inArray(list[i], ALL_CATEGORIES)) {
					map[list[i]] = true;
				}
			}
		} else if (defaultGrant) {
			for (i = 0; i < ALL_CATEGORIES.length; i++) {
				map[ALL_CATEGORIES[i]] = true;
			}
		}

		return map;
	}

	function cloneState() {
		var out = {};
		for (var i = 0; i < ALL_CATEGORIES.length; i++) {
			out[ALL_CATEGORIES[i]] = !!state[ALL_CATEGORIES[i]];
		}
		return out;
	}

	function grantedList() {
		var out = [];
		for (var i = 0; i < ALL_CATEGORIES.length; i++) {
			if (state[ALL_CATEGORIES[i]]) { out.push(ALL_CATEGORIES[i]); }
		}
		return out;
	}

	/* ===================================================================
	 * SECTION 6 — Global Privacy Control.
	 *
	 * The server sets `D.gpc` from the `Sec-GPC` request header. The browser
	 * property is the same signal read locally, and it is the one that still
	 * works when the page came out of a full-page cache that was warmed by a
	 * request without the header.
	 *
	 * GPC is a sale/share opt-out: it revokes analytics and marketing and
	 * leaves functional alone, exactly as the PHP does.
	 * =================================================================== */

	var gpcFromBrowser = (true === navigator.globalPrivacyControl);
	var gpcActive = (true === D.gpc) || gpcFromBrowser;
	var gpcClientOnly = gpcFromBrowser && (true !== D.gpc);

	function applyGpc(map) {
		if (gpcActive) {
			map.analytics = false;
			map.marketing = false;
		}
		return map;
	}

	/**
	 * THE one sale/share opt-out grant set, shared by every opt-out-shaped
	 * entry point: the [anchor_do_not_sell] link and both GPC branches.
	 *
	 * An opt-out REVOKES analytics and marketing; it never GRANTS anything.
	 * Whatever the visitor decided about `functional` is carried through
	 * untouched — a visitor who rejected functional and then clicks "Do Not
	 * Sell" must not come out of it with functional granted (that would turn
	 * a withdrawal signal into a grant the visitor never gave), and a
	 * visitor who granted it must not lose it.
	 *
	 * Deliberately NOT used by the banner's reject-all: "Reject All" is
	 * a REJECT (keep necessary, drop everything else), not a sale/share
	 * opt-out — collapsing the two would silently re-grant functional to a
	 * visitor who pressed a button that promised to reject everything.
	 */
	function dnsGrantSet() {
		var keep = ['necessary'];
		if (state.functional) { keep.push('functional'); }
		return keep;
	}

	/* ===================================================================
	 * SECTION 7 — The relax tier (tier 3 of the geo ladder).
	 *
	 * Tier 1 is a CDN country header, tier 2 is a server-side lookup. When
	 * both are unavailable the server falls back to the STRICTEST posture,
	 * which is correct but shows a blocking consent wall to (for example)
	 * every visitor in Texas. This tier lets the browser's own IANA time
	 * zone rule that possibility out.
	 * =================================================================== */

	/**
	 * IANA time zone -> ISO 3166-1 alpha-2 country, for the zones we are
	 * willing to make a relaxation decision about.
	 *
	 * Keyed by country and space-joined (rather than one flat tz->cc object
	 * literal) purely to keep the table reviewable; buildTzCountryMap()
	 * inverts it once, lazily. Legacy aliases browsers still return
	 * (Asia/Calcutta, Asia/Saigon, Europe/Kiev, America/Montreal) are listed
	 * alongside their modern names.
	 *
	 * EU-law-applies territories deliberately resolve to their member state
	 * (America/Martinique -> FR, Africa/Ceuta -> ES, Atlantic/Canary -> ES,
	 * Europe/Jersey -> GB) so the strictCountries membership test below
	 * gates them exactly like the mainland. Where a territory's status is
	 * murkier (Curaçao, Faroe, French Pacific) it also maps to the parent
	 * state: the only cost of that conservatism is a notice instead of a
	 * default grant.
	 *
	 * A zone that is NOT in this table resolves to null, and null NEVER
	 * relaxes — coverage gaps fail toward the strict wall, not toward
	 * tracking.
	 */
	var TZ_COUNTRY_GROUPS = {
		US: 'America/New_York America/Detroit America/Chicago America/Denver America/Phoenix America/Boise America/Los_Angeles America/Anchorage America/Juneau America/Sitka America/Metlakatla America/Yakutat America/Nome America/Adak America/Menominee Pacific/Honolulu Pacific/Guam Pacific/Saipan Pacific/Pago_Pago',
		CA: 'America/St_Johns America/Halifax America/Glace_Bay America/Moncton America/Goose_Bay America/Toronto America/Montreal America/Nipigon America/Thunder_Bay America/Iqaluit America/Pangnirtung America/Winnipeg America/Rainy_River America/Resolute America/Rankin_Inlet America/Regina America/Swift_Current America/Edmonton America/Cambridge_Bay America/Yellowknife America/Inuvik America/Whitehorse America/Dawson America/Vancouver America/Fort_Nelson America/Creston America/Dawson_Creek America/Blanc-Sablon America/Atikokan',
		MX: 'America/Mexico_City America/Cancun America/Merida America/Monterrey America/Matamoros America/Mazatlan America/Chihuahua America/Ojinaga America/Hermosillo America/Tijuana America/Bahia_Banderas',
		BR: 'America/Sao_Paulo America/Noronha America/Belem America/Fortaleza America/Recife America/Araguaina America/Maceio America/Bahia America/Campo_Grande America/Cuiaba America/Santarem America/Porto_Velho America/Boa_Vista America/Manaus America/Eirunepe America/Rio_Branco',
		CO: 'America/Bogota', PE: 'America/Lima', CL: 'America/Santiago America/Punta_Arenas Pacific/Easter',
		VE: 'America/Caracas', EC: 'America/Guayaquil Pacific/Galapagos', BO: 'America/La_Paz',
		PY: 'America/Asuncion', UY: 'America/Montevideo', PA: 'America/Panama', CR: 'America/Costa_Rica',
		GT: 'America/Guatemala', SV: 'America/El_Salvador', HN: 'America/Tegucigalpa', NI: 'America/Managua',
		BZ: 'America/Belize', JM: 'America/Jamaica', CU: 'America/Havana', DO: 'America/Santo_Domingo',
		PR: 'America/Puerto_Rico', HT: 'America/Port-au-Prince', BS: 'America/Nassau', BB: 'America/Barbados',
		TT: 'America/Port_of_Spain', GY: 'America/Guyana', SR: 'America/Paramaribo',
		FR: 'Europe/Paris America/Martinique America/Guadeloupe America/Cayenne America/Miquelon Indian/Reunion Indian/Mayotte Pacific/Noumea Pacific/Tahiti Pacific/Marquesas Pacific/Gambier Pacific/Wallis',
		NL: 'Europe/Amsterdam America/Curacao America/Aruba America/Kralendijk America/Lower_Princes',
		GB: 'Europe/London Europe/Gibraltar Europe/Isle_of_Man Europe/Jersey Europe/Guernsey Atlantic/Bermuda Atlantic/Stanley Atlantic/St_Helena',
		IE: 'Europe/Dublin', PT: 'Europe/Lisbon Atlantic/Madeira Atlantic/Azores',
		ES: 'Europe/Madrid Atlantic/Canary Africa/Ceuta', BE: 'Europe/Brussels', LU: 'Europe/Luxembourg',
		DE: 'Europe/Berlin Europe/Busingen', CH: 'Europe/Zurich', AT: 'Europe/Vienna',
		IT: 'Europe/Rome', MT: 'Europe/Malta', DK: 'Europe/Copenhagen Atlantic/Faroe',
		NO: 'Europe/Oslo Arctic/Longyearbyen', SE: 'Europe/Stockholm', FI: 'Europe/Helsinki',
		IS: 'Atlantic/Reykjavik', PL: 'Europe/Warsaw', CZ: 'Europe/Prague', SK: 'Europe/Bratislava',
		HU: 'Europe/Budapest', SI: 'Europe/Ljubljana', HR: 'Europe/Zagreb', GR: 'Europe/Athens',
		BG: 'Europe/Sofia', RO: 'Europe/Bucharest', EE: 'Europe/Tallinn', LV: 'Europe/Riga',
		LT: 'Europe/Vilnius', CY: 'Asia/Nicosia Asia/Famagusta', LI: 'Europe/Vaduz',
		AD: 'Europe/Andorra', MC: 'Europe/Monaco', SM: 'Europe/San_Marino', VA: 'Europe/Vatican',
		RS: 'Europe/Belgrade', BA: 'Europe/Sarajevo', MK: 'Europe/Skopje', ME: 'Europe/Podgorica',
		AL: 'Europe/Tirane', MD: 'Europe/Chisinau', UA: 'Europe/Kiev Europe/Kyiv Europe/Uzhgorod Europe/Zaporozhye Europe/Simferopol',
		BY: 'Europe/Minsk', TR: 'Europe/Istanbul Asia/Istanbul',
		RU: 'Europe/Moscow Europe/Kaliningrad Europe/Samara Europe/Volgograd Europe/Saratov Europe/Kirov Europe/Astrakhan Europe/Ulyanovsk Asia/Yekaterinburg Asia/Omsk Asia/Novosibirsk Asia/Barnaul Asia/Tomsk Asia/Novokuznetsk Asia/Krasnoyarsk Asia/Irkutsk Asia/Chita Asia/Yakutsk Asia/Khandyga Asia/Vladivostok Asia/Ust-Nera Asia/Magadan Asia/Sakhalin Asia/Srednekolymsk Asia/Kamchatka Asia/Anadyr',
		JP: 'Asia/Tokyo', KR: 'Asia/Seoul', CN: 'Asia/Shanghai Asia/Urumqi', HK: 'Asia/Hong_Kong',
		MO: 'Asia/Macau', TW: 'Asia/Taipei', SG: 'Asia/Singapore', MY: 'Asia/Kuala_Lumpur Asia/Kuching',
		TH: 'Asia/Bangkok', ID: 'Asia/Jakarta Asia/Pontianak Asia/Makassar Asia/Jayapura',
		PH: 'Asia/Manila', VN: 'Asia/Ho_Chi_Minh Asia/Saigon', KH: 'Asia/Phnom_Penh', LA: 'Asia/Vientiane',
		MM: 'Asia/Yangon Asia/Rangoon', IN: 'Asia/Kolkata Asia/Calcutta', LK: 'Asia/Colombo',
		BD: 'Asia/Dhaka', NP: 'Asia/Kathmandu', PK: 'Asia/Karachi', AF: 'Asia/Kabul',
		UZ: 'Asia/Tashkent Asia/Samarkand', KZ: 'Asia/Almaty Asia/Qostanay Asia/Aqtobe Asia/Aqtau Asia/Atyrau Asia/Oral Asia/Qyzylorda',
		AE: 'Asia/Dubai', SA: 'Asia/Riyadh', KW: 'Asia/Kuwait', QA: 'Asia/Qatar', BH: 'Asia/Bahrain',
		OM: 'Asia/Muscat', IR: 'Asia/Tehran', IQ: 'Asia/Baghdad', JO: 'Asia/Amman', LB: 'Asia/Beirut',
		SY: 'Asia/Damascus', IL: 'Asia/Jerusalem Asia/Tel_Aviv', GE: 'Asia/Tbilisi', AM: 'Asia/Yerevan',
		AZ: 'Asia/Baku',
		EG: 'Africa/Cairo', NG: 'Africa/Lagos', ZA: 'Africa/Johannesburg', KE: 'Africa/Nairobi',
		MA: 'Africa/Casablanca Africa/El_Aaiun', DZ: 'Africa/Algiers', TN: 'Africa/Tunis',
		LY: 'Africa/Tripoli', GH: 'Africa/Accra', CI: 'Africa/Abidjan', SN: 'Africa/Dakar',
		ET: 'Africa/Addis_Ababa', SD: 'Africa/Khartoum', UG: 'Africa/Kampala', TZ: 'Africa/Dar_es_Salaam',
		ZM: 'Africa/Lusaka', ZW: 'Africa/Harare', MZ: 'Africa/Maputo', NA: 'Africa/Windhoek',
		BW: 'Africa/Gaborone', CD: 'Africa/Kinshasa Africa/Lubumbashi', AO: 'Africa/Luanda',
		CM: 'Africa/Douala', ML: 'Africa/Bamako',
		MU: 'Indian/Mauritius', MV: 'Indian/Maldives', MG: 'Indian/Antananarivo',
		NZ: 'Pacific/Auckland Pacific/Chatham', FJ: 'Pacific/Fiji', PG: 'Pacific/Port_Moresby',
		AQ: 'Antarctica/'
	};

	var tzCountryMap = null;

	/** @return {string|null} ISO country code, or null when unresolvable. */
	function tzCountry(tz) {
		// Multi-zone subtrees first; every zone under them shares a country.
		if (tz.indexOf('America/Argentina/') === 0) { return 'AR'; }
		if (tz.indexOf('America/Indiana/') === 0) { return 'US'; }
		if (tz.indexOf('America/Kentucky/') === 0) { return 'US'; }
		if (tz.indexOf('America/North_Dakota/') === 0) { return 'US'; }
		if (tz.indexOf('Australia/') === 0) { return 'AU'; }
		if (tz.indexOf('Antarctica/') === 0) { return 'AQ'; }

		if (!tzCountryMap) {
			tzCountryMap = {};
			for (var cc in TZ_COUNTRY_GROUPS) {
				if (!hasOwn(TZ_COUNTRY_GROUPS, cc)) { continue; }
				var zones = TZ_COUNTRY_GROUPS[cc].split(' ');
				for (var i = 0; i < zones.length; i++) {
					tzCountryMap[zones[i]] = cc;
				}
			}
		}
		return hasOwn(tzCountryMap, tz) ? tzCountryMap[tz] : null;
	}

	/**
	 * @return {boolean|null} true = in (or possibly in) the strict set,
	 *                        false = conclusively outside the strict set,
	 *                        null  = unknown, make no inference.
	 */
	function clientCountryIsStrict() {
		var tz = '';
		try {
			tz = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
		} catch (e) {
			// No Intl, no resolvedOptions, or a browser that returns
			// undefined for timeZone. Unknown, never "safe to relax".
			return null;
		}
		if (!tz) { return null; }

		// The server's CONFIGURED strict list is the authority — the payload
		// key exists precisely so this tier tracks admin edits (adding JP,
		// removing BR, ...) instead of a hardcoded snapshot of the default.
		// The time zone is only the heuristic that resolves a candidate
		// country to test for membership; when it cannot resolve one, the
		// answer is unknown and unknown never relaxes.
		if (isArray(D.strictCountries)) {
			var cc = tzCountry(tz);
			if (null === cc) { return null; }
			return inArray(cc, D.strictCountries);
		}

		// Legacy heuristic — payload predates the strictCountries key, so the
		// built-in default list is the best knowledge available. Coarse
		// continent buckets, biased strict.
		var region = tz.split('/')[0];
		if (region === 'Europe' || region === 'Atlantic' || tz === 'America/Sao_Paulo' ||
			tz.indexOf('America/Argentina') === 0 || region === 'Arctic') {
			return true;
		}
		if (region === 'America' || region === 'Pacific' || region === 'Asia' ||
			region === 'Africa' || region === 'Australia' || region === 'Indian' || region === 'Antarctica') {
			return false;
		}
		return null; // unknown -> do not relax
	}

	/* ===================================================================
	 * SECTION 8 — Script and iframe activation.
	 * =================================================================== */

	/**
	 * Bring blocked tags back to life for the given categories.
	 *
	 * Scripts are REPLACED, never mutated. Rewriting `type` on a script the
	 * parser has already seen does not make the browser execute it — the
	 * "already started" flag is set on the element for its whole lifetime.
	 * Only a freshly constructed element that enters the document with an
	 * executable type will run. Mutating in place is the single most common
	 * way a consent runtime silently fails to fire any tags at all.
	 *
	 * @param {Array<string>} categories category slugs now granted.
	 */
	function activate(categories) {
		if (!categories || !categories.length) { return; }

		each(qsa('script[data-anchor-consent]'), function (el) {
			if (!inArray(el.getAttribute('data-anchor-consent'), categories)) { return; }
			if (!el.parentNode) { return; }

			var fresh = document.createElement('script');

			// Copy every attribute in source order, skipping our own markers
			// and the neutralized type. Source order is preserved because
			// el.attributes is itself in document order; some third-party
			// snippets (notably older GTM containers) read their own
			// attributes back off document.currentScript.
			for (var i = 0; i < el.attributes.length; i++) {
				var a = el.attributes[i];
				var n = a.name.toLowerCase();
				if (n === 'type' || n === 'data-anchor-consent' || n === 'data-anchor-src' || n === 'data-anchor-type') { continue; }
				try {
					fresh.setAttribute(a.name, a.value);
				} catch (e) { /* an invalid attribute name must not abort the rest */ }
			}

			// The server stashes the original executable type (only "module" —
			// classic types all restore identically) in data-anchor-type.
			// Without restoring it, an ES module snippet came back as a CLASSIC
			// script and its import statements were a guaranteed SyntaxError —
			// consent granted, tag dead. Absent attribute = classic, as before.
			var restoredType = el.getAttribute('data-anchor-type');
			if (restoredType) {
				try { fresh.type = restoredType; } catch (e) { /* ignore */ }
			}

			// A CSP nonce is hidden from getAttribute() by browsers that
			// implement nonce hiding; only the IDL attribute still carries it.
			// Without this, activation is blocked outright on CSP'd sites.
			if (el.nonce) {
				try { fresh.nonce = el.nonce; } catch (e) { /* ignore */ }
			}

			var src = el.getAttribute('data-anchor-src');
			if (src) {
				// Dynamically inserted scripts default to async, which would
				// reorder tags the page author wrote in a dependency order.
				// Only opt into async when the original actually asked for it.
				if (!el.hasAttribute('async')) {
					fresh.async = false;
				}
				fresh.src = src;
			} else {
				fresh.textContent = el.textContent;
			}

			el.parentNode.replaceChild(fresh, el);
		});

		each(qsa('iframe[data-anchor-consent]'), function (el) {
			if (!inArray(el.getAttribute('data-anchor-consent'), categories)) { return; }

			var src = el.getAttribute('data-anchor-src');
			// Guard against a second activation pass: once restored the
			// deferred attribute is gone, and assigning a null src would
			// navigate the frame to the literal string "null".
			if (!src) { return; }

			el.removeAttribute('data-anchor-src');
			el.src = src;
			el.style.display = '';
			el.removeAttribute('aria-hidden');
		});

		// Blocked tracking pixels: the server strips src into data-anchor-src
		// (no placeholder — a 1x1 pixel has nothing to stand in for).
		// Restoring src fires the request, which is the point of consent.
		each(qsa('img[data-anchor-consent]'), function (el) {
			if (!inArray(el.getAttribute('data-anchor-consent'), categories)) { return; }

			var src = el.getAttribute('data-anchor-src');
			// Same second-pass guard as iframes: once restored the deferred
			// attribute is gone.
			if (!src) { return; }

			el.removeAttribute('data-anchor-src');
			el.src = src;
		});

		// Blocked resource hints (<link rel="preconnect|dns-prefetch|preload">
		// pointing at a gated host): href was moved to data-anchor-href.
		// Restoring href makes the browser act on the hint — best-effort by
		// nature, since a hint this late in the page's life saves less than
		// one present at parse time, but the tag the hint was FOR is being
		// activated in this same pass, so the connection is still useful.
		each(qsa('link[data-anchor-consent]'), function (el) {
			if (!inArray(el.getAttribute('data-anchor-consent'), categories)) { return; }

			var href = el.getAttribute('data-anchor-href');
			if (!href) { return; }

			el.removeAttribute('data-anchor-href');
			el.href = href;
		});

		// Placeholders are matched by class, not tag name — Task 6 already
		// changed them from <div>/<p> to <span> once.
		each(qsa('.anchor-cmp-placeholder[data-anchor-consent]'), function (ph) {
			if (inArray(ph.getAttribute('data-anchor-consent'), categories)) {
				detach(ph);
			}
		});
	}

	/* ===================================================================
	 * SECTION 9 — Google Consent Mode v2.
	 * =================================================================== */

	function ensureGtag() {
		window.dataLayer = window.dataLayer || [];
		if (typeof window.gtag !== 'function') {
			// The server normally defines this alongside the denied defaults.
			// It can be missing when Consent Mode defaults were emitted after
			// this file (ordering), or stripped by an HTML optimizer. Pushing
			// onto dataLayer ourselves keeps the update from being lost.
			window.gtag = function () {
				window.dataLayer.push(arguments);
			};
		}
	}

	function pushConsentMode() {
		if (!D.consentMode) { return; }

		var payload = {};
		var found = false;
		for (var signal in SIGNAL_MAP) {
			if (!hasOwn(SIGNAL_MAP, signal)) { continue; }
			payload[signal] = state[SIGNAL_MAP[signal]] ? 'granted' : 'denied';
			found = true;
		}
		if (!found) { return; }

		ensureGtag();
		try {
			window.gtag('consent', 'update', payload);
		} catch (e) { /* never let a tag manager fault break the UI */ }
	}

	/* ===================================================================
	 * SECTION 10 — CallTrackingMetrics attribution replay.
	 * =================================================================== */

	function ctmGranted() {
		return !!(CTM && CTM.enabled && state[CTM.category || 'marketing']);
	}

	/**
	 * Persist the in-memory first-touch snapshot. Only ever called once
	 * consent covering CTM's category exists (or in an opt-out posture,
	 * where storage is lawful on first paint).
	 *
	 * An already-stored snapshot always wins: it was captured on an earlier
	 * page of this session and is therefore closer to the true first touch
	 * than whatever the current URL says.
	 */
	function persistFirstTouch() {
		if (!CTM || !CTM.enabled) { return null; }
		var store;
		try {
			store = window.sessionStorage;
			if (!store) { return null; }
		} catch (e) {
			// Safari private mode and cookie-blocked iframes throw on access.
			return null;
		}

		try {
			var existing = store.getItem(FIRST_TOUCH_KEY);
			if (existing) {
				return JSON.parse(existing);
			}
			store.setItem(FIRST_TOUCH_KEY, JSON.stringify(firstTouch));
		} catch (e) {
			return null;
		}
		return firstTouch;
	}

	/* ===================================================================
	 * SECTION 11 — REST audit record.
	 * =================================================================== */

	function uuidv4() {
		var c = window.crypto || window.msCrypto;

		if (c && typeof c.randomUUID === 'function') {
			try { return c.randomUUID(); } catch (e) { /* insecure context */ }
		}

		var bytes = new Array(16);
		var i;
		if (c && typeof c.getRandomValues === 'function' && window.Uint8Array) {
			var buf = new window.Uint8Array(16);
			c.getRandomValues(buf);
			for (i = 0; i < 16; i++) { bytes[i] = buf[i]; }
		} else {
			for (i = 0; i < 16; i++) { bytes[i] = Math.floor(Math.random() * 256); }
		}

		bytes[6] = (bytes[6] & 0x0f) | 0x40; // version 4
		bytes[8] = (bytes[8] & 0x3f) | 0x80; // variant 10xx

		var hex = [];
		for (i = 0; i < 16; i++) {
			hex.push((bytes[i] + 0x100).toString(16).substring(1));
		}
		return hex.slice(0, 4).join('') + '-' + hex.slice(4, 6).join('') + '-' +
			hex.slice(6, 8).join('') + '-' + hex.slice(8, 10).join('') + '-' +
			hex.slice(10, 16).join('');
	}

	/**
	 * Fire-and-forget. Task 8's endpoint is public (no nonce), returns 200
	 * for both `logged:true` and `logged:false`, and 400 for anything it
	 * rejects. A 400 is never worth retrying — the same body would fail the
	 * same validator — and a failure here must never gate the visitor's
	 * choice taking effect on the page.
	 */
	function postRecord(consentId, categories, method) {
		if (!D.restUrl) { return; }
		if (!inArray(method, VALID_METHODS)) { method = 'banner'; }

		var body;
		try {
			var payload = {
				consent_id: consentId,
				categories: categories,
				method: method,
				// The posture this page actually showed the visitor (strict,
				// or optout after a relax), for the audit row. On a cached
				// page the server cannot know it from the request.
				posture: ('optout' === posture) ? 'optout' : 'strict'
			};
			// The policy version this choice was made against (payload
			// `policyVersion`, normalized in Section 1). On a full-page-
			// cached site the server cannot infer it from the request, and
			// an audit row without it cannot prove WHICH policy text the
			// visitor saw. When it is UNKNOWN (a stale-cache payload
			// normalized to 0) the key is omitted entirely and the server
			// stamps the row with its current settings version — a known-bad
			// value must never cost the audit record itself.
			if (POLICY_VERSION) {
				payload.policy_version = POLICY_VERSION;
			}
			body = JSON.stringify(payload);
		} catch (e) {
			return;
		}

		try {
			if (window.fetch) {
				var p = window.fetch(D.restUrl, {
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					body: body,
					credentials: 'same-origin',
					keepalive: true
				});
				// Bracket access: `catch` is a reserved word as a bare
				// property name in ES3 parsers.
				if (p && p['catch']) { p['catch'](function () {}); }
			} else if (window.XMLHttpRequest) {
				var xhr = new window.XMLHttpRequest();
				xhr.open('POST', D.restUrl, true);
				xhr.setRequestHeader('Content-Type', 'application/json');
				xhr.onerror = function () {};
				xhr.send(body);
			}
		} catch (e) { /* offline, blocked by an extension, CSP connect-src */ }
	}

	/* ===================================================================
	 * SECTION 12 — Subscribers and the public change event.
	 * =================================================================== */

	var listeners = { change: [] };

	function changeDetail(consentId) {
		return { categories: cloneState(), consentId: consentId, posture: posture };
	}

	function dispatch(name, detail) {
		var evt;
		try {
			evt = new window.CustomEvent(name, { bubbles: true, cancelable: false, detail: detail });
		} catch (e) {
			evt = document.createEvent('CustomEvent');
			evt.initCustomEvent(name, true, false, detail);
		}
		document.dispatchEvent(evt);
	}

	/**
	 * Every change of EFFECTIVE consent goes through here: a recorded choice
	 * (consentId set) and the provisional strict -> opt-out relax
	 * (consentId null). Subscribers, the document event, and the
	 * phone-number guard all see the same state.
	 */
	function notifyChange(consentId) {
		guardNumbers();

		var subscribers = listeners.change.slice();
		for (var i = 0; i < subscribers.length; i++) {
			try {
				subscribers[i](changeDetail(consentId));
			} catch (e) { /* one bad subscriber must not stop the others */ }
		}

		dispatch('anchor-consent-change', changeDetail(consentId));
	}

	/* --- Original phone numbers (assets/numbers.js) --------------------- */

	var NUMBERS_CATEGORY = 'marketing';
	var numbersGranted = null; // marketing grant the guard last saw

	function numbers() {
		var n = window.AnchorComplianceNumbers;
		return (n && typeof n.restore === 'function' && typeof n.guard === 'function') ? n : null;
	}

	/**
	 * A transition to marketing DENIED puts the page's original numbers back
	 * and keeps them there (a swap script already running on this page would
	 * re-swap); a grant stops that. A page that starts denied needs nothing:
	 * the swap scripts are blocked there, so nothing was swapped.
	 */
	function guardNumbers() {
		var granted = !!state[NUMBERS_CATEGORY];
		var n = numbers();
		if (n && null !== numbersGranted && granted !== numbersGranted) {
			n.guard(!granted);
		}
		numbersGranted = granted;
	}

	/* ===================================================================
	 * SECTION 13 — DOM references and UI state.
	 * =================================================================== */

	var root = null;
	var banner = null;
	var prefs = null;
	var pill = null;
	var reopen = null;       // the in-flow footer link wrapper (default re-open control)
	var live = null;
	var pillInsideRoot = false;

	var lastFocused = null;
	var openDialog = null;   // the element currently trapping focus, if any
	var hasChoice = false;   // a consent cookie exists for this policy version
	var posture = 'strict';  // effective posture after the relax tier
	var relaxed = false;
	var awaitingPosture = false; // cache-friendly page, real posture not known yet
	var domReady = false;        // boot() has run
	var presented = false;       // present() has run
	var POSTURE_UI_WAIT_MS = 1500; // how long the banner waits for a pending posture answer

	/**
	 * The visitor made a choice on THIS pageview, whether or not the cookie
	 * persisted (cookies blocked leaves hasChoice false). Shared with the
	 * head bootstrap (assets/posture.js defines it first) through one window
	 * flag, so a posture answer that lands after the visitor rejected can
	 * never grant what they just refused: neither the head's early Consent
	 * Mode update nor the runtime's late relax.
	 */
	var CHOICE_FLAG = 'AnchorComplianceChoiceMade';

	function markChoiceMade() {
		try { window[CHOICE_FLAG] = true; } catch (e) { /* ignore */ }
	}

	function choiceMade() {
		return hasChoice || true === window[CHOICE_FLAG];
	}

	/** Is the preference panel the thing the visitor is looking at? */
	function prefsOpen() {
		return !!(prefs && !prefs.hasAttribute('hidden'));
	}

	function cacheDom() {
		root = document.getElementById('anchor-cmp');
		banner = document.getElementById('anchor-cmp-banner');
		prefs = document.getElementById('anchor-cmp-prefs');
		live = document.getElementById('anchor-cmp-live');
		pill = qs('.anchor-cmp-pill');
		reopen = document.getElementById('anchor-cmp-reopen');
		pillInsideRoot = !!(pill && root && root.contains && root.contains(pill));
	}

	function announce(message) {
		if (!live || !message) { return; }
		// Clearing first forces a re-announcement when the same string is
		// written twice (e.g. saving preferences without changing anything).
		live.textContent = '';
		window.setTimeout(function () {
			if (live) { live.textContent = message; }
		}, 50);
	}

	var toastTimer = null;

	/**
	 * Visible confirmation for actions whose only feedback used to be the
	 * screen-reader live region — most importantly the do-not-sell opt-out,
	 * which closes the panel and otherwise "doesn't seem to do anything".
	 *
	 * ALWAYS pair this with announce(): the toast is aria-hidden so
	 * screen-reader users are not told twice. Appended to <body>, not to
	 * #anchor-cmp — after a decision the runtime may hide the whole root,
	 * which would take the toast down with it. Shown ~5s, then removed;
	 * frontend.css owns the fade and disables it under
	 * prefers-reduced-motion.
	 */
	function showToast(message) {
		if (!message || !document.body) { return; }

		var toast = document.getElementById('anchor-cmp-toast');
		if (!toast) {
			toast = document.createElement('div');
			toast.id = 'anchor-cmp-toast';
			toast.className = 'anchor-cmp-toast';
			toast.setAttribute('aria-hidden', 'true');
			document.body.appendChild(toast);
		}

		// Mirror a forced scheme so the toast matches the banner's look; the
		// 'auto' case carries no attribute and prefers-color-scheme decides.
		var scheme = (root && root.getAttribute) ? root.getAttribute('data-acmp-scheme') : null;
		if (scheme) {
			toast.setAttribute('data-acmp-scheme', scheme);
		} else {
			toast.removeAttribute('data-acmp-scheme');
		}

		toast.textContent = message;
		if (toast.classList) {
			toast.classList.remove('anchor-cmp-toast--show');
			void toast.offsetWidth; // restart the transition on repeat calls
			toast.classList.add('anchor-cmp-toast--show');
		}

		if (toastTimer) { window.clearTimeout(toastTimer); }
		toastTimer = window.setTimeout(function () {
			toastTimer = null;
			if (toast.classList) { toast.classList.remove('anchor-cmp-toast--show'); }
			window.setTimeout(function () {
				// A newer toast restarts the timer; only remove when idle.
				if (!toastTimer && toast.parentNode) {
					toast.parentNode.removeChild(toast);
				}
			}, 300);
		}, 5000);
	}

	function showBanner() {
		if (!root) { return; }
		setHidden(root, false);
		setHidden(banner, false);
		setHidden(prefs, true);
		if (pill) { setHidden(pill, true); }
		if (root.classList) { root.classList.remove('anchor-cmp--pill-only'); }
	}

	function showPrefs() {
		if (!root) { return; }
		setHidden(root, false);
		setHidden(prefs, false);
		// The banner is hidden beneath rather than removed — Task 9 requires
		// #anchor-cmp-banner to stay in the DOM.
		setHidden(banner, true);
		if (pill) { setHidden(pill, true); }
		if (root.classList) { root.classList.remove('anchor-cmp--pill-only'); }
	}

	/**
	 * Close every panel. The root stays in the layout only when it is the
	 * pill's own parent, otherwise an empty full-viewport container could sit
	 * over the page swallowing clicks.
	 */
	/**
	 * F008 — make strict-posture modality REAL for every preset. The strict
	 * banner claims aria-modal and traps Tab; without a scrim and a scroll
	 * lock, bar/floating/corner presets left the page fully
	 * pointer-interactive underneath — a hard wall for keyboard and
	 * screen-reader users that mouse users could simply ignore. The gate
	 * class drives the scrim (frontend.css section 3, same token-driven
	 * scrim the modal preset already uses); the html-level class carries the
	 * scroll lock. Both are torn down by closePanels(), which in strict
	 * posture is only reachable once a decision exists.
	 */
	function setStrictGate(on) {
		if (root && root.classList) {
			root.classList[on ? 'add' : 'remove']('anchor-cmp--gate');
		}
		var docEl = document.documentElement;
		if (docEl && docEl.classList) {
			docEl.classList[on ? 'add' : 'remove']('anchor-cmp-scroll-lock');
		}
	}

	function closePanels() {
		if (!root) { return; }
		setStrictGate(false);
		setHidden(banner, true);
		setHidden(prefs, true);
		applyChoicesLabel();
		var showPill = pillWanted();
		if (pill) { setHidden(pill, !showPill); }
		showReopenLink();

		var keepRoot = !!(showPill && pillInsideRoot);
		setHidden(root, !keepRoot);
		if (root.classList) {
			if (keepRoot) {
				root.classList.add('anchor-cmp--pill-only');
			} else {
				root.classList.remove('anchor-cmp--pill-only');
			}
		}
	}

	/* --- Focus management ------------------------------------------- */

	var FOCUSABLE = 'a[href], area[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), ' +
		'select:not([disabled]), textarea:not([disabled]), summary, iframe, object, embed, ' +
		'[tabindex]:not([tabindex="-1"]), [contenteditable="true"]';

	function focusableWithin(container) {
		var all = qsa(FOCUSABLE, container);
		var out = [];
		each(all, function (el) {
			if (el.disabled) { return; }
			if (el.getAttribute('aria-hidden') === 'true') { return; }
			if (el.hasAttribute('hidden')) { return; }
			if (closest(el, '[hidden]')) { return; }
			// offsetParent is null for display:none subtrees (and for
			// position:fixed elements, hence the getClientRects fallback).
			if (el.offsetParent === null && (!el.getClientRects || !el.getClientRects().length)) { return; }
			out.push(el);
		});

		// If layout reports nothing visible at all — a zero-layout engine, a
		// print context, an element measured before first paint — fall back
		// to the unfiltered list. A trap that silently lets focus escape is a
		// worse failure than one that includes an off-screen control.
		if (!out.length) {
			each(all, function (el) {
				if (!el.disabled && !el.hasAttribute('hidden')) { out.push(el); }
			});
		}
		return out;
	}

	function openWithFocus(dialog, headingId) {
		if (!dialog) { return; }
		if (!openDialog) {
			// Only remember the pre-dialog focus on the FIRST open, so that
			// banner -> customize -> close returns to the page, not to a
			// button that is now hidden.
			lastFocused = document.activeElement;
		}
		openDialog = dialog;

		var heading = headingId ? document.getElementById(headingId) : null;
		var target = heading || dialog;
		try {
			if (!target.hasAttribute('tabindex')) {
				target.setAttribute('tabindex', '-1');
			}
			target.focus();
		} catch (e) { /* ignore */ }
	}

	function releaseFocus() {
		openDialog = null;
		if (lastFocused && lastFocused.focus && document.contains && document.contains(lastFocused)) {
			try { lastFocused.focus(); } catch (e) { /* ignore */ }
		}
		lastFocused = null;
	}

	function handleKeydown(e) {
		var key = e.key || '';
		var isEscape = (key === 'Escape' || key === 'Esc' || e.keyCode === 27);

		/**
		 * Opt-out posture, no focus trap active.
		 *
		 * This case has to be handled AHEAD of the `!openDialog` guard. In
		 * opt-out posture the banner is a notice, not a gate, so boot()
		 * deliberately does not call openWithFocus() — stealing the caret on
		 * every landing page would be worse for accessibility than leaving it
		 * alone. That means `openDialog` is null on a fresh load, and the
		 * trap-scoped Escape handling below is unreachable. Since the notice
		 * has no close button either, an opt-out visitor would have no way to
		 * dismiss it short of making a choice they were never required to make.
		 *
		 * Dismissing here writes NO cookie, fires NO REST call, and changes NO
		 * category — it only hides the notice for this pageview. It returns on
		 * the next load, exactly as an un-actioned notice should.
		 */
		if (isEscape && !openDialog && 'optout' === posture &&
			banner && !banner.hasAttribute('hidden')) {
			e.preventDefault();
			// 3.54.3: a banner with an X (the tab layout) treats Escape as
			// the X. See dismissBanner() for what that records.
			if (bannerHasX()) {
				dismissBanner();
			} else {
				closePanels();
			}
			return;
		}

		if (!openDialog) { return; }

		if (key === 'Tab' || e.keyCode === 9) {
			var items = focusableWithin(openDialog);
			if (!items.length) { return; }
			var first = items[0];
			var last = items[items.length - 1];
			var active = document.activeElement;
			var inside = !!(active && openDialog.contains && openDialog.contains(active));

			if (!inside) {
				// Focus escaped the dialog (browser chrome, an extension, a
				// programmatic focus() elsewhere). Pull it straight back.
				e.preventDefault();
				(e.shiftKey ? last : first).focus();
			} else if (e.shiftKey) {
				if (active === first || active === openDialog) {
					e.preventDefault();
					last.focus();
				}
			} else if (active === last) {
				e.preventDefault();
				first.focus();
			}
			return;
		}

		if (isEscape) {
			/**
			 * ESCAPE MUST NEVER GRANT CONSENT. This is deliberate, and it is
			 * the single easiest thing for a future maintainer to "fix" into
			 * a compliance bug, so it is spelled out:
			 *
			 *   - Strict posture, no choice yet: Escape is INERT. There is no
			 *     lawful default in a consent-required region, so dismissing
			 *     the dialog cannot stand in for either an accept or a
			 *     reject. The dialog stays; the visitor must choose.
			 *   - Opt-out posture: the banner is a notice, not a gate.
			 *     Escape dismisses it WITHOUT writing a cookie and without
			 *     changing a single category — nothing is granted, nothing is
			 *     recorded, and the notice returns on the next page load.
			 *   - A choice already exists (preference centre re-opened via
			 *     the pill): Escape is a plain cancel. It closes the panel
			 *     and leaves the stored choice exactly as it was.
			 *
			 * Under no branch does Escape call setConsent() — EXCEPT the
			 * 3.54.3 owner decision for banners that carry an X (the tab
			 * layout): there Escape on the banner is the X (dismissBanner()).
			 * In strict posture that records necessary-only, the same as
			 * Reject All, so it still never grants anything there. In
			 * opt-out posture the X equals Accept All (owner, 3.54.3).
			 */
			if (openDialog === prefs && hasChoice) {
				e.preventDefault();
				closePanels();
				releaseFocus();
				return;
			}
			if (openDialog === prefs && !hasChoice) {
				// Cancel back to the banner, which is still an open question.
				// Same posture split as the 'close' action: the strict banner
				// is a modal and takes focus back; the opt-out notice is not a
				// trap, so the prefs trap is released and a further Escape
				// falls through to the no-trap notice-dismiss branch above.
				e.preventDefault();
				showBanner();
				if ('strict' === posture) {
					openWithFocus(banner, 'anchor-cmp-heading');
				} else {
					releaseFocus();
				}
				return;
			}
			if (openDialog === banner && bannerHasX()) {
				e.preventDefault();
				dismissBanner();
				return;
			}
			if ('optout' === posture) {
				e.preventDefault();
				closePanels();
				releaseFocus();
			}
			// Strict + no choice, banner without an X: intentionally no
			// branch. Inert.
		}
	}

	/** Whether the banner carries the X (tab layout, 3.54.3). */
	function bannerHasX() {
		return !!(banner && qs('[data-anchor-action="dismiss"]', banner));
	}

	/**
	 * The banner's X (and Escape on a banner that has one), owner decision
	 * 3.54.3. Opt-out regions: the same as Accept All. Strict regions: it
	 * must NOT count as consent, so it records necessary-only, exactly what
	 * Reject All records — the strict defaults stay in force.
	 */
	function dismissBanner() {
		if ('optout' === posture) {
			setConsent(ALL_CATEGORIES.slice(), 'banner');
		} else {
			setConsent(['necessary'], 'banner');
		}
	}

	/* ===================================================================
	 * SECTION 14 — Recording a choice.
	 * =================================================================== */

	function normalizeCategories(list) {
		var out = ['necessary'];
		if (Object.prototype.toString.call(list) === '[object Array]') {
			for (var i = 0; i < list.length; i++) {
				if (inArray(list[i], ALL_CATEGORIES) && !inArray(list[i], out)) {
					out.push(list[i]);
				}
			}
		}
		return out;
	}

	/**
	 * Apply and persist a consent decision.
	 *
	 * @param {Array<string>} categories categories the visitor granted.
	 * @param {string}        method     banner|preference_center|gpc|api.
	 * @param {object}        opts       {silent:bool, keepOpen:bool, cookie:bool}
	 */
	/**
	 * Re-entrancy guard. A double-click on Accept All used to run setConsent()
	 * twice, minting two distinct UUIDs and writing two rows to the consent
	 * log — Task 8's dedupe keys on `consent_id`, so it cannot collapse them.
	 * The window is deliberately time-based rather than a plain boolean that a
	 * later call clears: setConsent() is fully synchronous apart from the
	 * fire-and-forget POST, so a flag toggled at the end would be clear again
	 * before the second click of a double-click ever arrives.
	 *
	 * 700 ms comfortably covers a double-click (and an over-eager listener
	 * bound twice) without blocking a visitor who genuinely reopens the
	 * preference centre and saves a different choice.
	 */
	var lastConsentAt = 0;
	var lastConsentKey = '';
	var lastConsentResult = true; // outcome of the attempt behind lastConsentKey
	var CONSENT_DEBOUNCE_MS = 700;

	function setConsent(categories, method, opts) {
		opts = opts || {};
		var chosen = normalizeCategories(categories);
		markChoiceMade();

		// Identical decision, same instant: collapse it to a single record.
		// A DIFFERENT decision inside the window is always honored — a visitor
		// who rejects and immediately accepts must get both applied.
		var key = method + ':' + chosen.join(',');
		var now = (new Date()).getTime();
		if (key === lastConsentKey && (now - lastConsentAt) < CONSENT_DEBOUNCE_MS) {
			// The DECISION is a duplicate; the CLICK is not. `accept-all` and
			// `reject-all` exist in BOTH the banner and the preference panel
			// under the same `method`, so the key collides across them and a
			// visitor can legitimately trigger the identical decision from a
			// second, still-open dialog.
			//
			// Suppress the RECORD, never the UI response — but report the
			// REMEMBERED outcome, not a hardcoded success. If the deduped
			// attempt failed to persist (cookies blocked), a rapid second
			// do-not-sell/placeholder click must not convert that failure
			// into a success announcement. On a remembered failure the panel
			// (showing the save warning) also stays open, exactly as the
			// original attempt left it.
			if (lastConsentResult && !opts.keepOpen) {
				closePanels();
				releaseFocus();
			}
			return lastConsentResult;
		}
		lastConsentKey = key;
		lastConsentAt = now;
		lastConsentResult = true;

		var consentId = uuidv4();

		// The cookie records what the visitor CHOSE; the live state is that
		// choice with GPC applied on top. This matches the PHP exactly:
		// Consent_State::categories() reads `cats` from the cookie and then
		// force-denies analytics/marketing when GPC is present.
		state = applyGpc(mapFromList(chosen, false));

		var persisted = true;
		if (false !== opts.cookie) {
			writeConsentCookie(consentId, chosen);
			// Verify, don't assume — see consentCookiePersisted(). hasChoice
			// only flips on a PROVEN write: with cookies blocked the banner
			// WILL return next page, so pretending a choice exists for this
			// one would just make the UI lie about it.
			persisted = consentCookiePersisted(consentId);
			hasChoice = persisted || hasChoice;
		}

		// Persist first-touch BEFORE activating, so the CTM tag finds the
		// snapshot already in sessionStorage the moment it boots.
		if (ctmGranted()) {
			persistFirstTouch();
		}

		activate(grantedList());
		sweepDeniedCookies();
		sweepDeniedStorage();
		pushConsentMode();
		postRecord(consentId, chosen, method);
		notifyChange(consentId);
		refreshCheckboxes();
		syncObserver();

		if (!persisted) {
			// The choice took full effect for THIS pageview (activation,
			// sweep, Consent Mode, audit record all ran above) — what failed
			// is only persistence. So: no "saved" announcement, and any open
			// panel stays open with an honest inline notice instead of
			// closing as if the save succeeded and letting the banner
			// silently reappear on the next page. Remember the failure so a
			// deduped repeat of this same decision reports it too.
			lastConsentResult = false;
			showSaveWarning();
			return false;
		}

		if (!opts.keepOpen) {
			closePanels();
			releaseFocus();
		}
		if (!opts.silent) {
			var savedMessage = i18nText('saved_message', 'Your privacy preferences have been saved.');
			announce(savedMessage);
			showToast(savedMessage);
		}
		return true;
	}

	function saveErrorText() {
		// 'save_error' rides in payload i18n once class-settings.php ships a
		// content default for it; until then this built-in string serves.
		return i18nText('save_error', 'Your choice was applied to this page, but could not be saved — your browser appears to be blocking cookies, so you may be asked again.');
	}

	/**
	 * F010 — the honest failure surface for a consent cookie that provably
	 * did not persist. Announces for screen readers and, when a panel is on
	 * screen, shows a visible inline notice in it (banner: the GPC notice's
	 * slot after the body copy; prefs: just above the action row). With no
	 * panel open (e.g. the [anchor_do_not_sell] footer link) the live-region
	 * announcement is the only sensible surface — unhiding the whole banner
	 * to deliver an error would punish the visitor for our storage failing.
	 */
	function showSaveWarning() {
		announce(saveErrorText());

		var panel = null;
		if (prefs && !prefs.hasAttribute('hidden')) {
			panel = prefs;
		} else if (banner && !banner.hasAttribute('hidden')) {
			panel = banner;
		}
		if (!panel) { return; }

		var existing = qs('.anchor-cmp-save-warning', panel);
		if (existing) {
			setHidden(existing, false);
			return;
		}

		var notice = document.createElement('p');
		notice.className = 'anchor-cmp-save-warning';
		// textContent — a status message, never markup.
		notice.textContent = saveErrorText();

		if (panel === banner) {
			var body = qs('.anchor-cmp-body', banner);
			var actions = qs('.anchor-cmp-actions', banner);
			if (body && body.parentNode) {
				body.parentNode.insertBefore(notice, body.nextSibling);
			} else if (actions && actions.parentNode) {
				actions.parentNode.insertBefore(notice, actions);
			} else {
				banner.appendChild(notice);
			}
		} else {
			var prefsActions = qs('.anchor-cmp-prefs-actions', prefs);
			if (prefsActions && prefsActions.parentNode) {
				prefsActions.parentNode.insertBefore(notice, prefsActions);
			} else {
				panel.appendChild(notice);
			}
		}
	}

	/**
	 * Sync the category toggles with the live state. A full refresh (opening
	 * the panel, after a choice) also forgets which toggles the visitor
	 * edited. `untouchedOnly` is for a state change the visitor did not make
	 * (the late strict -> opt-out relax while the panel is open): toggles
	 * the visitor already flipped keep their value.
	 *
	 * @param {boolean} untouchedOnly
	 */
	function refreshCheckboxes(untouchedOnly) {
		each(qsa('[data-anchor-category]'), function (input) {
			var cat = input.getAttribute('data-anchor-category');
			if (!inArray(cat, ALL_CATEGORIES)) { return; }
			if ('necessary' === cat) { return; } // locked on, never touched
			if (untouchedOnly && true === input.__anchorTouched) { return; }
			input.__anchorTouched = false;
			input.checked = !!state[cat];
		});
	}

	/** Remembers which category toggles the visitor changed by hand. */
	function onToggleChange(e) {
		var input = e && e.target;
		if (input && input.getAttribute && null !== input.getAttribute('data-anchor-category')) {
			input.__anchorTouched = true;
		}
	}

	function readCheckboxes() {
		var out = ['necessary'];
		each(qsa('#anchor-cmp-prefs [data-anchor-category]'), function (input) {
			var cat = input.getAttribute('data-anchor-category');
			if (!inArray(cat, ALL_CATEGORIES)) { return; }
			if (input.checked && !inArray(cat, out)) { out.push(cat); }
		});
		return out;
	}

	/* ===================================================================
	 * SECTION 15 — Client-side iframe guard (MutationObserver).
	 *
	 * WHY THIS EXISTS. The server-side blocker in Task 6 rewrites the HTML
	 * response, so it can only see markup that was in the response. Three
	 * sibling modules build their YouTube/Vimeo iframes in the browser
	 * instead and therefore bypass it entirely:
	 *
	 *   anchor-gallery/assets/anchor-video-slider.js:15
	 *   anchor-social-feed/assets/anchor-social-feed.js:12
	 *   anchor-universal-popups/assets/frontend.js:163
	 *
	 * Those files are NOT modified here. This observer neutralizes what they
	 * insert, using exactly the shape Task 6's PHP emits, so the same
	 * activation path and the same "Accept & Load" placeholder button work
	 * for both. The proper long-term fix is for those modules to call
	 * window.AnchorConsent.has() before building the frame and to subscribe
	 * to `anchor-consent-change`; this is the safety net until they do.
	 *
	 * KNOWN LIMITATION: MutationObserver callbacks are delivered as a
	 * microtask after the current task completes. An iframe that is created,
	 * given a src, and appended within a single tick may already have started
	 * its network request by the time we see it. Removing the src stops the
	 * frame rendering and stops all subsequent requests, but that first
	 * request can escape. Only a same-tick interception (which would mean
	 * patching createElement, i.e. exactly the fragile monkey-patching this
	 * avoids) could close it, and the sibling modules cooperating removes the
	 * need entirely.
	 *
	 * COST PROFILE: the observer is never created at all when every gated
	 * category is already granted (the common case for a consenting visitor
	 * and for every visitor in an opt-out region who has not opted out), and
	 * it disconnects the moment the last gated category is granted. While
	 * active it watches childList+subtree on <body> only — no attributes, no
	 * characterData, so text edits and class toggles produce no records. Per
	 * record it touches only `addedNodes`; per added element it does one
	 * tagName compare and, for containers, one getElementsByTagName('iframe')
	 * which is a live-collection lookup, not a selector parse. Per candidate
	 * iframe the work is at most `rules.length` (six by default) substring
	 * scans of the src.
	 * =================================================================== */

	/**
	 * FALLBACK ONLY — used when `D.iframeRules` is absent (a payload from an
	 * older build). The live list comes from the server registry; see
	 * iframeRules() below. Do not extend this array to add a service: add it
	 * to Anchor_Compliance_Service_Registry so the blocker and the observer
	 * stay in agreement.
	 */
	var DEFAULT_IFRAME_RULES = [
		{ pattern: 'youtube.com/embed', category: 'marketing' },
		{ pattern: 'youtube-nocookie.com/embed', category: 'marketing' },
		{ pattern: 'youtube.com/iframe_api', category: 'marketing' },
		{ pattern: 'youtube.com/watch', category: 'marketing' },
		{ pattern: 'youtu.be/', category: 'marketing' },
		{ pattern: 'player.vimeo.com', category: 'marketing' },
		{ pattern: 'vimeo.com/api', category: 'marketing' },
		// Trailing slash is load-bearing: bare `vimeo.com/video` also matches
		// api.vimeo.com/videoS/ and vimeo.com/videoSCHOOL, and the same
		// patterns are matched against inline SCRIPT BODIES by the server-side
		// blocker — so the bare form neutralized any inline script that merely
		// mentioned the Vimeo REST API (anchor-webinars builds exactly such a
		// URL). Mirrors Anchor_Compliance_Service_Registry; keep them in step.
		{ pattern: 'vimeo.com/video/', category: 'marketing' },
		// The registry gates Google Maps under `functional`; a fallback that
		// omitted it left client-built map embeds unguarded on older payloads
		// while every other layer blocked them.
		{ pattern: 'maps.googleapis.com', category: 'functional' },
		{ pattern: 'maps.google.com/maps/embed', category: 'functional' }
	];

	function isArray(v) {
		return Object.prototype.toString.call(v) === '[object Array]';
	}

	/**
	 * The gating rules the observer matches an iframe src against.
	 *
	 * `D.iframeRules` is authoritative: it is the server's own
	 * Anchor_Compliance_Service_Registry::active_rules(), reduced to
	 * pattern+category, so it already reflects every admin override, custom
	 * rule and re-categorisation. When it is present the built-in list is not
	 * consulted at all — a second, hardcoded copy of the same knowledge is
	 * exactly the drift this key exists to remove.
	 *
	 * DEFAULT_IFRAME_RULES survives only as a fallback for a payload built by
	 * an older Anchor_Compliance_Banner that predates the key. An EMPTY array
	 * from the server is honored as "nothing is gated", not treated as absent
	 * — that is a legitimate configuration (every service disabled, or all of
	 * them governed by Consent Mode).
	 *
	 * `window.AnchorComplianceIframeRules` is always appended on top, so a
	 * theme or sibling module can register an embed host the registry does not
	 * know about without waiting on a plugin release.
	 */
	function iframeRules() {
		var rules = [];
		var i, r;

		if (isArray(D.iframeRules)) {
			for (i = 0; i < D.iframeRules.length; i++) {
				r = D.iframeRules[i];
				if (r && r.pattern && inArray(r.category, ALL_CATEGORIES)) {
					rules.push({ pattern: String(r.pattern), category: r.category });
				}
			}
		} else {
			rules = DEFAULT_IFRAME_RULES.slice();
		}

		if (isArray(window.AnchorComplianceIframeRules)) {
			for (i = 0; i < window.AnchorComplianceIframeRules.length; i++) {
				r = window.AnchorComplianceIframeRules[i];
				if (r && r.pattern && inArray(r.category, ALL_CATEGORIES)) {
					rules.push({ pattern: String(r.pattern), category: r.category });
				}
			}
		}

		return rules;
	}

	/**
	 * The gating rules for client-injected <script src> tags — the server's
	 * rules_for_context('src') set, shipped as `D.scriptRules`. Same
	 * authority model as iframeRules(): the payload wins when present; the
	 * built-in list (whose patterns are all URL-shaped, so they are valid in
	 * this context too) survives only for a payload from an older build. An
	 * empty array from the server means "no script is gated" and is honored.
	 */
	function scriptRulesList() {
		var rules = [];
		var i, r;

		if (isArray(D.scriptRules)) {
			for (i = 0; i < D.scriptRules.length; i++) {
				r = D.scriptRules[i];
				if (r && r.pattern && inArray(r.category, ALL_CATEGORIES)) {
					rules.push({ pattern: String(r.pattern), category: r.category });
				}
			}
			return rules;
		}
		return DEFAULT_IFRAME_RULES.slice();
	}

	var EXEMPT_ATTR = 'data-anchor-consent-exempt'; // = Anchor_Compliance_Script_Blocker::EXEMPT_ATTR
	var RULES = [];        // iframe-context rules
	var SCRIPT_RULES = []; // script-src-context rules

	var observer = null;

	function gatedCategories() {
		var out = [];
		var all = RULES.concat(SCRIPT_RULES);
		for (var i = 0; i < all.length; i++) {
			if (!state[all[i].category] && !inArray(all[i].category, out)) {
				out.push(all[i].category);
			}
		}
		return out;
	}

	function ruleIn(rules, src) {
		if (!src) { return null; }
		var lower = src.toLowerCase();
		for (var i = 0; i < rules.length; i++) {
			if (lower.indexOf(rules[i].pattern.toLowerCase()) !== -1) { return rules[i]; }
		}
		return null;
	}

	function ruleForSrc(src) {
		return ruleIn(RULES, src);
	}

	function scriptRuleForSrc(src) {
		return ruleIn(SCRIPT_RULES, src);
	}

	/** Reuse the server's own translated placeholder copy when it is on the page. */
	function placeholderCopy() {
		var text = qs('.anchor-cmp-placeholder__text');
		var btn = qs('.anchor-cmp-placeholder__btn');
		return {
			// A server-rendered placeholder already on the page wins: its text
			// went through the PHP translation layer for this exact request.
			// Its textContent is already entity-decoded by the HTML parser.
			text: (text && text.textContent) ? text.textContent : i18nText('placeholder_text', 'This content is blocked until you accept the related cookies.'),
			button: (btn && btn.textContent) ? btn.textContent : i18nText('placeholder_button', 'Accept & Load')
		};
	}

	/** Neutralize one client-built iframe into Task 6's exact blocked shape. */
	function neutralizeIframe(frame) {
		if (!frame || frame.getAttribute('data-anchor-consent')) { return; }
		// Per-element opt-out shared with the PHP rewrite (Script_Blocker::EXEMPT_ATTR).
		if (frame.hasAttribute(EXEMPT_ATTR)) { return; }

		var src = frame.getAttribute('src');
		if (!src || src === 'about:blank') { return; }

		var rule = ruleForSrc(src);
		if (!rule || state[rule.category]) { return; }

		frame.setAttribute('data-anchor-consent', rule.category);
		frame.setAttribute('data-anchor-src', src);
		frame.removeAttribute('src');
		frame.style.display = 'none';
		frame.setAttribute('aria-hidden', 'true');

		if (!frame.parentNode) { return; }

		var copy = placeholderCopy();
		var wrap = document.createElement('span');
		wrap.className = 'anchor-cmp-placeholder';
		wrap.style.display = 'block';
		wrap.setAttribute('data-anchor-consent', rule.category);

		var label = document.createElement('span');
		label.className = 'anchor-cmp-placeholder__text';
		label.style.display = 'block';
		label.textContent = copy.text;

		var button = document.createElement('button');
		button.type = 'button';
		button.className = 'anchor-cmp-placeholder__btn';
		button.setAttribute('data-anchor-accept', rule.category);
		button.textContent = copy.button;

		wrap.appendChild(label);
		wrap.appendChild(button);
		frame.parentNode.insertBefore(wrap, frame);
	}

	/**
	 * Neutralize one client-injected <script src> into Task 6's exact
	 * blocked shape, so the standard activate() path restores it on consent.
	 *
	 * BEST-EFFORT, AND HONESTLY SO. A dynamically-inserted script starts its
	 * fetch the moment it enters the document; this observer runs as a
	 * microtask after that same tick. In practice the network round-trip is
	 * far slower than the microtask queue, so replacing the element before
	 * its response arrives prevents execution (a non-parser-inserted script
	 * that has been replaced/removed does not run its load handler against
	 * the document) — but the REQUEST itself may already be in flight, and
	 * on a primed HTTP cache a very fast response could execute before we
	 * run. Same residual window as the iframe guard's KNOWN LIMITATION
	 * above; only the sibling modules calling AnchorConsent.has() first
	 * closes it completely.
	 *
	 * Inline scripts (no src) are deliberately not handled: a dynamically
	 * inserted inline script has already executed, synchronously, before any
	 * observer callback can run — neutralizing its corpse would only make
	 * activate() run it a SECOND time later.
	 */
	function neutralizeScript(el) {
		if (!el || el.getAttribute('data-anchor-consent')) { return; }
		if (el.hasAttribute(EXEMPT_ATTR)) { return; }
		if (!el.parentNode) { return; }

		var src = el.getAttribute('src');
		if (!src) { return; }

		var rule = scriptRuleForSrc(src);
		if (!rule || state[rule.category]) { return; }

		// A fresh neutralized element, not an in-place mutation: the
		// "already started" flag lives on the element, so activate()'s
		// replace-with-fresh dance needs a node that never started.
		var blocked = document.createElement('script');
		blocked.type = 'text/plain';
		blocked.setAttribute('data-anchor-consent', rule.category);
		blocked.setAttribute('data-anchor-src', src);
		// Mirror the server's data-anchor-type contract (see activate()): a
		// client-injected ES module must not be restored as a classic script.
		var origType = (el.getAttribute('type') || '').split(';')[0]
			.replace(/^\s+|\s+$/g, '').toLowerCase();
		if (origType === 'module') {
			blocked.setAttribute('data-anchor-type', 'module');
		}
		for (var i = 0; i < el.attributes.length; i++) {
			var a = el.attributes[i];
			var n = a.name.toLowerCase();
			if (n === 'src' || n === 'type' || n === 'data-anchor-consent' || n === 'data-anchor-src' || n === 'data-anchor-type') { continue; }
			try {
				blocked.setAttribute(a.name, a.value);
			} catch (e) { /* an invalid attribute name must not abort the rest */ }
		}

		el.parentNode.replaceChild(blocked, el);
	}

	function scanForIframes(node) {
		if (!node || node.nodeType !== 1) { return; }
		if (node.tagName && 'IFRAME' === node.tagName.toUpperCase()) {
			neutralizeIframe(node);
			return;
		}
		if (!node.getElementsByTagName) { return; }
		var frames = node.getElementsByTagName('iframe');
		// Live HTMLCollection: snapshot the length, and walk backwards so
		// inserting a placeholder sibling cannot shift the cursor.
		for (var i = frames.length - 1; i >= 0; i--) {
			neutralizeIframe(frames[i]);
		}
	}

	/**
	 * Script twin of scanForIframes — but ONLY ever fed mutation-delivered
	 * nodes, never the one-time boot sweep. A script already sitting in the
	 * DOM un-neutralized at boot has already executed; wrapping it would
	 * make a later activate() execute it a second time. Freshly-added nodes
	 * are the only ones whose execution can still be prevented.
	 */
	function scanForScripts(node) {
		if (!node || node.nodeType !== 1) { return; }
		if (node.tagName && 'SCRIPT' === node.tagName.toUpperCase()) {
			neutralizeScript(node);
			return;
		}
		if (!node.getElementsByTagName) { return; }
		var scripts = node.getElementsByTagName('script');
		for (var i = scripts.length - 1; i >= 0; i--) {
			neutralizeScript(scripts[i]);
		}
	}

	function onMutations(records) {
		for (var i = 0; i < records.length; i++) {
			var record = records[i];

			// An element appended src-less and given its src later (a common
			// lazy-embed pattern) is invisible to childList; the attribute
			// pass catches the assignment itself.
			if ('attributes' === record.type) {
				var target = record.target;
				if (target && target.tagName) {
					var tag = target.tagName.toUpperCase();
					if ('IFRAME' === tag) {
						neutralizeIframe(target);
					} else if ('SCRIPT' === tag) {
						// Setting src on an already-inserted script starts a
						// fetch for the new URL; same best-effort window as
						// neutralizeScript() documents.
						neutralizeScript(target);
					}
				}
				continue;
			}

			var added = record.addedNodes;
			if (!added || !added.length) { continue; }
			for (var j = 0; j < added.length; j++) {
				scanForIframes(added[j]);
				scanForScripts(added[j]);
			}
		}
	}

	/** Start when something is gated, stop as soon as nothing is. */
	function syncObserver() {
		var gated = gatedCategories().length > 0;

		if (!gated) {
			if (observer) {
				observer.disconnect();
				observer = null;
			}
			return;
		}
		if (observer || !window.MutationObserver || !document.body) { return; }

		observer = new window.MutationObserver(onMutations);
		// attributeFilter keeps the attribute stream to src assignments only
		// — class toggles, style writes and data-* churn produce no records.
		observer.observe(document.body, {
			childList: true,
			subtree: true,
			attributes: true,
			attributeFilter: ['src']
		});

		// One-time sweep for anything a faster script already inserted.
		// Iframes only — see scanForScripts() for why scripts must not be
		// swept retroactively.
		scanForIframes(document.body);
	}

	/* ===================================================================
	 * SECTION 16 — UI wiring.
	 * =================================================================== */

	function onClick(e) {
		if (e.defaultPrevented || (e.button && e.button !== 0)) { return; }

		var target = closest(e.target, '[data-anchor-action],[data-anchor-accept]');
		if (!target) { return; }

		var accept = target.getAttribute('data-anchor-accept');
		if (accept) {
			e.preventDefault();
			if (!inArray(accept, ALL_CATEGORIES)) { return; }
			// Grant only the category this embed needs; every other choice
			// the visitor already made is carried through unchanged. Recorded
			// as method 'placeholder' (the server whitelists it) so the audit
			// log shows a per-embed unblock, not a preference-center save.
			var next = grantedList();
			if (!inArray(accept, next)) { next.push(accept); }
			if (setConsent(next, 'placeholder', { silent: true })) {
				// Its own string, not saved_message: this action unblocks one
				// embed, it does not save a set of preferences. Suppressed on
				// persistence failure — setConsent already announced that.
				announce(i18nText('unblocked_message', 'Content unblocked.'));
			}
			return;
		}

		var action = target.getAttribute('data-anchor-action');
		if (!action) { return; }
		e.preventDefault();

		switch (action) {
			case 'accept-all':
				setConsent(ALL_CATEGORIES.slice(), 'banner');
				break;

			case 'dismiss':
				dismissBanner();
				break;

			case 'reject-all':
				// A REJECT, not a sale/share opt-out: "Reject All" keeps
				// necessary and drops everything else, including functional.
				// Deliberately NOT dnsGrantSet() — see that helper's doc for
				// why the two vocabularies must not be merged.
				setConsent(['necessary'], 'banner');
				break;

			case 'save-preferences':
				setConsent(readCheckboxes(), 'preference_center');
				break;

			case 'customize':
			case 'open-preferences':
				refreshCheckboxes();
				showPrefs();
				openWithFocus(prefs, 'anchor-cmp-prefs-heading');
				break;

			case 'do-not-sell':
				// A CCPA/CPRA sale-or-share opt-out: analytics and marketing
				// off, the visitor's existing functional choice preserved —
				// the exact grant set GPC produces, via the same helper.
				// Recorded as its own method so the log can prove the opt-out
				// link was honored, distinct from a preference-center save.
				if (setConsent(dnsGrantSet(), 'do_not_sell', { silent: true })) {
					// Both halves of the confirmation: the ARIA live region
					// for screen readers, the aria-hidden toast for sighted
					// users — without the toast this action "doesn't seem to
					// do anything but close the widget".
					var dnsMessage = i18nText('dns_confirmation', 'You have opted out of the sale or sharing of your personal information.');
					announce(dnsMessage);
					showToast(dnsMessage);
				}
				break;

			case 'close':
				// A cancel, never a decision. No cookie, no category change.
				//
				// Gate on hasChoice ONLY — never on posture. Closing the
				// preference panel is a cancel of "Customize", so an UNDECIDED
				// visitor goes back to the banner, which is still an open
				// question, in EVERY posture. The old `|| 'optout' === posture`
				// shortcut dismissed an undecided visitor straight to the pill
				// — a "decided" UI state with no decision behind it — and on a
				// server-strict page relaxed client-side (tier 3) that is
				// exactly the staging bug: Customize → toggle → ✕ collapsed
				// everything to the pill with no cookie written. Dismissing the
				// opt-out NOTICE without a choice stays possible, but through
				// its own affordance: Escape with no dialog open (see
				// handleKeydown), which dismisses the notice itself rather than
				// cancelling the preference panel.
				if (hasChoice) {
					closePanels();
					releaseFocus();
				} else {
					showBanner();
					if ('strict' === posture) {
						// The banner is a genuine modal here; the gate set at
						// boot is still up, so focus goes back into it.
						openWithFocus(banner, 'anchor-cmp-heading');
					} else {
						// Opt-out: the banner is a notice, not a focus trap
						// (boot never traps it), so drop the prefs trap and
						// hand focus back to the page. A further Escape now
						// dismisses the notice via the no-trap branch.
						releaseFocus();
					}
				}
				break;

			default:
				break;
		}
	}

	/**
	 * Swap the banner's blocking copy for the opt-out notice copy.
	 *
	 * Used only by the relax tier. The server rendered strict copy because
	 * the server believed the visitor was in a strict region; the payload
	 * carries the opt-out strings too, so the swap needs no round trip.
	 * Every lookup is defensive — if the markup does not expose a body
	 * element we simply keep the strict copy, which reads correctly either
	 * way and is never a compliance problem.
	 */
	function applyNoticeCopy() {
		if (!banner) { return; }
		if (root && root.classList) { root.classList.add('anchor-cmp--notice'); }

		// The notice is informational, not a gate; announcing it as a modal
		// would trap screen-reader users in something they need not answer.
		banner.setAttribute('aria-modal', 'false');

		var body = qs('.anchor-cmp-body, .anchor-cmp-text, .anchor-cmp-copy', banner);
		if (body && I18N.notice_body) {
			// The server appends a "Cookie Policy" link to the body when a
			// policy URL is configured; the notice copy must not eat it.
			// The element reference stays valid after the innerHTML wipe
			// (it is simply detached), so it can be re-appended as-is.
			var policyLink = qs('.anchor-cmp-cookie-policy-link', body);
			// Payload i18n strings are wp_kses_post()-sanitized server-side
			// (Task 9) and are therefore trusted markup, not plain text.
			body.innerHTML = I18N.notice_body;
			if (policyLink) {
				body.appendChild(document.createTextNode(' '));
				body.appendChild(policyLink);
			}
		}

		// 3.54.2 (owner): the opt-out banner carries Customize + Accept
		// only. The sale/share opt-out lives in the preference center
		// (Customize), labelled with the statutory wording, and after a
		// choice behind the "Your Privacy Choices" button. Hidden, not
		// removed: the element contract of the banner stays the same.
		var reject = qs('[data-anchor-action="reject-all"]', banner);
		if (reject) {
			setHidden(reject, true);
		}

		// The preference center's opt-out button: a cached strict page
		// was rendered with the strict "Reject All" label; give it the
		// statutory wording a server-rendered opt-out page already has.
		var prefsReject = prefs ? qs('.anchor-cmp-prefs-actions [data-anchor-action="reject-all"]', prefs) : null;
		if (prefsReject && I18N.dns_label) {
			prefsReject.innerHTML = I18N.dns_label;
		}
	}

	/* --- "Your Privacy Choices" (opt-out regions, 3.54.2) --------------- */

	/**
	 * The CPPA opt-out icon (Cal. Code Regs. tit. 11 § 7015(b)): a blue
	 * toggle, white side with a blue check, blue side with a white X. Drawn
	 * inline at its 30x14 proportions; the official colours are kept on
	 * purpose (it is a recognised mark, not a themed glyph).
	 */
	var CHOICES_ICON = '<svg class="anchor-cmp-choices-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 30 14" ' +
		'width="30" height="14" aria-hidden="true" focusable="false">' +
		'<rect x=".5" y=".5" width="29" height="13" rx="6.5" fill="#fff" stroke="#06f"/>' +
		'<path d="M17.6 .5H23a6.5 6.5 0 0 1 0 13h-9.4z" fill="#06f"/>' +
		'<path d="M5.4 7.3l2.2 2.2 4.2-4.8" fill="none" stroke="#06f" stroke-width="1.6" ' +
		'stroke-linecap="round" stroke-linejoin="round"/>' +
		'<path d="M20 4.6l4.6 4.8M24.6 4.6L20 9.4" stroke="#fff" stroke-width="1.6" stroke-linecap="round"/>' +
		'</svg>';

	/**
	 * Is this visitor in an opt-out region, for the LABEL of the re-open
	 * button? The effective posture decides it. One extra case: a visitor
	 * who chose on an earlier page gets the server's geo posture, which on
	 * a host that passes no country header is the strict fallback; there
	 * the timezone tier decides the label only. Nothing is granted by it.
	 */
	function choicesRegion() {
		if ('optout' === posture) { return true; }
		return hasChoice && !!D.allowClientRelax && false === clientCountryIsStrict();
	}

	function choicesLabelHtml() {
		var label = document.createElement('span');
		label.className = 'anchor-cmp-choices-label';
		label.textContent = i18nText('choices_label', 'Your Privacy Choices');
		return CHOICES_ICON + label.outerHTML;
	}

	/**
	 * Opt-out regions: the re-open pill and any [anchor_consent_link] still
	 * carrying the shipped wording become "Your Privacy Choices" with the
	 * CPPA icon — the § 7015 alternative opt-out link. Idempotent.
	 */
	function applyChoicesLabel() {
		if (!choicesRegion()) { return; }
		if (pill && pill.classList && !pill.classList.contains('anchor-cmp-pill--choices')) {
			pill.classList.add('anchor-cmp-pill--choices');
			// The visible text names the button now (WCAG 2.5.3).
			pill.removeAttribute('aria-label');
			pill.innerHTML = choicesLabelHtml();
		}
		each(qsa('.anchor-cmp-link[data-acmp-choices="1"]'), function (link) {
			if (link.classList && !link.classList.contains('anchor-cmp-link--choices')) {
				link.classList.add('anchor-cmp-link--choices');
				link.innerHTML = choicesLabelHtml();
			}
		});
	}

	/**
	 * Where the footer link goes: the end of the site's last footer, tried
	 * from the most specific theme hooks to a plain <footer> that is not part
	 * of an article, card or form. Null means "end of <body>".
	 */
	var FOOTER_SELECTORS = ['footer.site-footer', '#colophon', 'footer[role="contentinfo"]',
		'#main-footer', '.et-l--footer', '.elementor-location-footer'];

	function siteFooter() {
		var i, list;
		for (i = 0; i < FOOTER_SELECTORS.length; i++) {
			list = qsa(FOOTER_SELECTORS[i]);
			if (list.length) { return list[list.length - 1]; }
		}
		list = qsa('footer');
		for (i = list.length - 1; i >= 0; i--) {
			if (!closest(list[i], 'article, aside, main, nav, form, dialog, blockquote, figure') &&
				!(root && root.contains(list[i]))) {
				return list[i];
			}
		}
		return null;
	}

	/**
	 * Does the page already carry our shortcode output ([anchor_consent_link]
	 * or [anchor_do_not_sell]) outside the banner? Then that is the re-open
	 * control and no second link is added.
	 */
	function pageHasOwnLink() {
		var links = qsa('.anchor-cmp-link[data-anchor-action="open-preferences"], .anchor-cmp-link[data-anchor-action="do-not-sell"]');
		for (var i = 0; i < links.length; i++) {
			if ('1' === links[i].getAttribute('data-acmp-own')) { continue; }
			if (root && root.contains(links[i])) { continue; }
			return true;
		}
		return false;
	}

	/**
	 * The default re-open control: an in-flow link at the end of the site
	 * footer, so no chat launcher or accessibility button can cover it.
	 * Moved into place on first use (the server prints it hidden at the end
	 * of the page, which keeps cached pages identical for every visitor).
	 */
	function showReopenLink() {
		if (!reopen) { return; }
		if (pageHasOwnLink()) {
			setHidden(reopen, true);
			return;
		}
		if (!reopen.getAttribute('data-acmp-placed')) {
			var footer = siteFooter();
			var host = footer || document.body;
			if (host && reopen.parentNode !== host) {
				host.appendChild(reopen);
			}
			reopen.setAttribute('data-acmp-placed', footer ? 'footer' : 'body');
		}
		setHidden(reopen, false);
	}

	/**
	 * Whether the pill may show. A site with show_pill off still gets it in
	 * opt-out regions (class-banner.php marks it optout-only), because the
	 * opt-out link must be on every page there.
	 */
	function pillWanted() {
		if (!pill) { return false; }
		if ('1' === pill.getAttribute('data-acmp-optout-only')) {
			return choicesRegion();
		}
		return true;
	}

	/* ===================================================================
	 * SECTION 17 — Public API.
	 *
	 * CONTRACT FOR OTHER SCRIPTS (API version 2). Anchor Call Tracking (the
	 * dashboard's anchor-tracking.js) and any other consent-aware script rely
	 * on exactly this. Change it only together with a version bump, and
	 * keep "Front-end runtime contract" in
	 * docs/superpowers/specs/2026-08-07-anchor-compliance-design.md in step.
	 *
	 *  1. Detection. window.AnchorCompliancePosture exists from <head> (an
	 *     inline script at wp_head priority 1) on every page where the
	 *     module is on. If it is absent, the page has no Anchor Compliance.
	 *  2. Readiness. window.AnchorConsent (version === 2) exists once this
	 *     footer script has run, and the document then receives the event
	 *     'anchor-consent-ready' (detail as in 4). A script that runs earlier
	 *     checks window.AnchorConsent first and otherwise waits for that
	 *     event; until then it treats every category but necessary as
	 *     denied.
	 *  3. Current state. AnchorConsent.has(category) is the effective grant
	 *     right now: the visitor's stored choice with GPC applied when there
	 *     is one, otherwise the posture default. An undecided visitor in an
	 *     opt-out region (US) gets true once the posture is known; a strict
	 *     region gets false; a cached strict page gives false until its
	 *     posture answer (or the timezone fallback) relaxes it. GPC forces
	 *     analytics and marketing to false. AnchorConsent.get() returns
	 *     { necessary, functional, analytics, marketing } as booleans.
	 *  4. Changes. Every change of effective state fires both
	 *     AnchorConsent.on('change', fn) and the document event
	 *     'anchor-consent-change': accept, reject, a preference save, the Do
	 *     Not Sell link, a GPC opt-out, an embed's accept-and-load, and the
	 *     strict -> opt-out relax (immediate, late posture answer, or the
	 *     timezone fallback). It fires after blocked scripts were activated
	 *     and denied cookies and storage were deleted. detail =
	 *     { categories: { necessary, functional, analytics, marketing },
	 *       consentId: string | null (null for the relax: no choice is
	 *       recorded), posture: 'strict' | 'optout' }.
	 *     detail.categories.marketing is the new marketing state. The same
	 *     state can be announced twice (a repeated choice); compare with the
	 *     last value if only edges matter.
	 *  5. Phone numbers. AnchorConsent.restoreNumbers() writes back every
	 *     phone number and tel: link as the page first showed them and
	 *     returns how many it changed. The module itself does this on every
	 *     change to marketing denied and repeats it every 250 ms until
	 *     marketing is granted again.
	 *  6. Storage. On a change to marketing denied the module deletes the
	 *     registered cookies and Web Storage keys of the marketing services
	 *     (for Anchor Call Tracking see 'storage' in
	 *     class-service-registry.php). A script must still stop writing them
	 *     while marketing is denied.
	 * =================================================================== */

	var api = {
		/** @return {Object<string,boolean>} a copy; mutating it does nothing. */
		get: function () {
			return cloneState();
		},

		/** @return {boolean} */
		has: function (category) {
			return !!state[category];
		},

		on: function (event, fn) {
			if ('change' === event && typeof fn === 'function' && !inArray(fn, listeners.change)) {
				listeners.change.push(fn);
			}
			return api;
		},

		off: function (event, fn) {
			if ('change' !== event) { return api; }
			for (var i = listeners.change.length - 1; i >= 0; i--) {
				if (listeners.change[i] === fn) { listeners.change.splice(i, 1); }
			}
			return api;
		},

		/** Omit `categories` to grant everything. */
		accept: function (categories) {
			var list = (Object.prototype.toString.call(categories) === '[object Array]')
				? categories
				: ALL_CATEGORIES.slice();
			setConsent(list, 'api');
		},

		reject: function () {
			setConsent(['necessary'], 'api');
		},

		openPreferences: function () {
			refreshCheckboxes();
			showPrefs();
			openWithFocus(prefs, 'anchor-cmp-prefs-heading');
		},

		/**
		 * The first-touch snapshot, for CallTrackingMetrics and anything else
		 * that needs the original referrer/landing URL. Returns the stored
		 * session snapshot when one exists, otherwise this page's in-memory
		 * capture. Never writes.
		 */
		firstTouch: function () {
			try {
				var stored = window.sessionStorage && window.sessionStorage.getItem(FIRST_TOUCH_KEY);
				if (stored) { return JSON.parse(stored); }
			} catch (e) { /* ignore */ }
			return {
				referrer: firstTouch.referrer,
				landing: firstTouch.landing,
				query: firstTouch.query
			};
		},

		/** Re-scan the DOM for blocked tags. Cheap, idempotent, safe to call. */
		refresh: function () {
			activate(grantedList());
			syncObserver();
		},

		/**
		 * Puts every phone number and tel: link back to what the page first
		 * showed (contract point 5). Safe to call any time.
		 *
		 * @return {number} how many were changed back.
		 */
		restoreNumbers: function () {
			var n = numbers();
			return n ? n.restore() : 0;
		},

		version: API_VERSION
	};

	window.AnchorConsent = api;

	/* ===================================================================
	 * SECTION 18 — Boot.
	 * =================================================================== */

	function resolveInitialState() {
		var stored = readStoredConsent();
		hasChoice = (null !== stored);
		posture = ('optout' === D.posture) ? 'optout' : 'strict';

		if (hasChoice) {
			state = applyGpc(mapFromList(stored.cats, false));
			return;
		}

		if ('optout' === posture) {
			state = applyGpc(mapFromList(null, true));
			return;
		}

		// --- Strict, with no stored choice. ------------------------------
		//
		// Cache-friendly page: the server printed the shared strict variant
		// for EVERY undecided visitor, so D.posture is only a placeholder.
		// The head bootstrap (assets/posture.js) asks the uncached posture
		// route; use its answer if it is already in (sessionStorage hit or a
		// fast response), otherwise stay strict and apply it on arrival in
		// onLatePosture().
		var source = deferredPostureSource();
		if (source) {
			source.request(); // no-op if started; starts it when an invalid cookie made the bootstrap hold off
			if (!source.result) {
				awaitingPosture = true;
			} else if ('optout' === decidePosture(source.result)) {
				relaxToOptout();
				rememberOptout();
				return;
			}
			state = applyGpc(blankState());
			return;
		}

		// Server-decided strict page (legacy mode, or the bootstrap was
		// stripped by an optimizer): only the relax tier can loosen it.
		if (timezoneRelaxes()) {
			relaxToOptout();
			return;
		}

		state = applyGpc(blankState());
	}

	/** The stored choice's consent id, or null when there is none. */
	function storedConsentId() {
		var stored = hasChoice ? readStoredConsent() : null;
		return (stored && stored.id) ? String(stored.id) : null;
	}

	/**
	 * The head bootstrap's posture handle on a cache-friendly page, or null
	 * when this page's posture was decided by the server.
	 */
	function deferredPostureSource() {
		var source = window.AnchorCompliancePosture;
		if (true !== D.postureDeferred || !source || typeof source.on !== 'function' || typeof source.request !== 'function') {
			return null;
		}
		return source;
	}

	/**
	 * The relax tier (tier 3), for a page that is strict with no stored
	 * choice.
	 *
	 * GUARD: clientCountryIsStrict() is consulted here and NOWHERE else. It
	 * can only ever move strict -> optout, and this helper is only reached
	 * from strict states (resolveInitialState's strict branch, and
	 * decidePosture() when the server could NOT tell the country). A false
	 * negative tightens nothing; relaxing a genuinely strict visitor is the
	 * only mistake that creates a compliance failure, and a server-confirmed
	 * country always outranks this heuristic.
	 *
	 * It is also skipped when GPC is present: a visitor who has asked not to
	 * be tracked gets no provisional grant on a guess about geography.
	 */
	function timezoneRelaxes() {
		return !!D.allowClientRelax && !gpcActive && false === clientCountryIsStrict();
	}

	/**
	 * The posture a cache-friendly page should take for a posture-route
	 * answer: a confirmed opt-out relaxes (GPC still applies on top, through
	 * applyGpc, exactly as it would on a server-rendered opt-out page); a
	 * confirmed strict stays strict; an unknown answer (no trusted country
	 * header, or the request failed) falls back to the timezone tier.
	 *
	 * @param {{posture:string, known:boolean}} result
	 * @return {string} 'optout' | 'strict'
	 */
	function decidePosture(result) {
		if (result && 'optout' === result.posture) { return 'optout'; }
		if (result && true === result.known) { return 'strict'; }
		return timezoneRelaxes() ? 'optout' : 'strict';
	}

	/**
	 * Keep this session's opt-out decision for the head bootstrap, so the
	 * next page grants Consent Mode from <head> without a round trip. Matters
	 * most on hosts that pass no country header (e.g. SiteGround): there the
	 * server always answers "unknown" and only the timezone tier, which runs
	 * here in the footer, can relax. sessionStorage in an opt-out posture is
	 * the same lawful-on-first-paint storage first-touch uses.
	 */
	function rememberOptout() {
		var source = deferredPostureSource();
		if (source && typeof source.remember === 'function') {
			try { source.remember(); } catch (e) { /* storage blocked */ }
		}
	}

	/**
	 * Provisional opt-out state for an undecided visitor. NO cookie is
	 * written: the visitor has made no choice, and a cookie would suppress
	 * the notice on every subsequent page.
	 */
	function relaxToOptout() {
		relaxed = true;
		posture = 'optout';
		state = applyGpc(mapFromList(null, true));
	}

	/**
	 * The posture answer arrived after the runtime booted strict. Strict and
	 * unknown answers leave everything as it is. An opt-out answer does at
	 * runtime what an opt-out first paint would have done: first-touch,
	 * activation of the blocked tags, the Consent Mode update, then the UI
	 * (the banner is still waiting unless present() already timed out).
	 */
	function onLatePosture(result) {
		awaitingPosture = false;

		if (!choiceMade() && 'optout' === decidePosture(result)) {
			relaxToOptout();
			rememberOptout();
			persistFirstTouch();
			activate(grantedList());
			syncObserver();
			pushConsentMode();
			// consentId null: a provisional posture grant, no recorded choice.
			notifyChange(null);
			// A panel opened during the wait showed the strict defaults; show
			// the relaxed ones, except on toggles the visitor already flipped.
			if (prefsOpen()) { refreshCheckboxes(true); }
			if (presented) { downgradeToNotice(); }
		}

		present();
	}

	/**
	 * present() timed out and showed the strict gate before the opt-out
	 * answer came in: turn the gate into the notice the visitor should have
	 * had, the same fixups present() applies to an opt-out page.
	 */
	function downgradeToNotice() {
		applyNoticeCopy();
		setStrictGate(false);
		if (openDialog === banner) { releaseFocus(); }
		if (gpcClientOnly) { applyClientGpc(); }
	}

	/**
	 * Everything that must not wait for DOMContentLoaded.
	 *
	 * This file is enqueued in the footer, so every blocked tag above it has
	 * already been parsed and can be activated now. Deferring activation to
	 * DOMContentLoaded would delay every analytics and marketing tag on the
	 * page by however long the remaining images and stylesheets take.
	 */
	function earlyBoot() {
		RULES = iframeRules();
		SCRIPT_RULES = scriptRulesList();

		if (ctmGranted() || 'optout' === posture) {
			// Opt-out posture (including a relaxed one): storage is lawful on
			// first paint, so first-touch is captured before any navigation.
			persistFirstTouch();
		}

		// Anything already granted runs immediately. This also repairs a
		// full-page-cache mismatch, where the HTML was generated for a
		// visitor whose consent differed from this one's.
		activate(grantedList());

		if (D.consentMode && (hasChoice || relaxed || gpcClientOnly || 'optout' === posture)) {
			pushConsentMode();
		}

		syncObserver();

		// Clicks are bound to the document, not to #anchor-cmp, because the
		// [anchor_consent_link] / [anchor_do_not_sell] shortcodes and the
		// iframe placeholders all render outside the banner root.
		document.addEventListener('click', onClick, false);
		document.addEventListener('keydown', handleKeydown, false);
		document.addEventListener('change', onToggleChange, false);
	}

	function boot() {
		cacheDom();

		// Re-run: markup below this script in the source order (or inserted
		// by another footer script) is only reachable once the DOM is ready.
		activate(grantedList());
		syncObserver();

		if (!root) {
			// The module can be enabled with the banner suppressed, or
			// general.enabled can be false. The API, activation and the
			// observer all still work; there is just no UI to wire.
			return;
		}

		refreshCheckboxes();
		domReady = true;

		if (awaitingPosture) {
			// Cache-friendly page whose posture answer is still in flight.
			// Scripts stay blocked meanwhile; only the banner waits, so a US
			// visitor never sees the strict gate flash before the notice.
			// onLatePosture() presents as soon as the answer lands; this
			// timer presents the strict gate if it is slow, and a late
			// opt-out answer then downgrades it (downgradeToNotice).
			window.setTimeout(present, POSTURE_UI_WAIT_MS);
			return;
		}

		present();
	}

	/**
	 * Show the right banner for the settled posture. Runs once, after boot().
	 */
	function present() {
		if (presented || !domReady || !root) { return; }
		presented = true;

		if (gpcClientOnly) {
			applyClientGpc();
		}

		applyChoicesLabel();

		if (choiceMade()) {
			// Decided already. A panel still open after an unpersisted choice
			// carries the save warning; leave it for the visitor to read.
			if (!prefsOpen()) { closePanels(); }
			return;
		}

		if ('optout' === posture) {
			// Notice semantics for EVERY opt-out pageview, not only the
			// relaxed path. On a server-rendered opt-out page the copy swap
			// inside is a no-op (the server already printed notice_body /
			// dns_label and omits aria-modal there), but the
			// .anchor-cmp--notice class and the explicit aria-modal="false"
			// must still land — and on a CACHED strict page relaxed
			// client-side they are the entire fixup.
			applyNoticeCopy();
		}

		if (prefsOpen()) {
			// The visitor opened the preference panel ([anchor_consent_link])
			// while the posture answer was pending. Keep it open; only the
			// posture's page-level effect applies (the banner copy under it
			// was already swapped above for opt-out).
			if ('strict' === posture) { setStrictGate(true); }
			return;
		}

		showBanner();

		if ('strict' === posture) {
			// A consent-required region: the banner is a genuine modal, so
			// focus moves into it, Tab is trapped, and — for EVERY preset,
			// not just the modal one — the page behind it is scrimmed and
			// scroll-locked (see setStrictGate). aria-modal="true" plus a
			// Tab trap while mouse users browse freely underneath would be
			// modality for keyboard/screen-reader users only, which is both
			// a WCAG 2.1.2 inequity and simply untrue markup.
			openWithFocus(banner, 'anchor-cmp-heading');
			setStrictGate(true);
		}
		// Opt-out posture deliberately does NOT steal focus. The notice is
		// informational; hijacking the caret on every landing page would be
		// worse for accessibility than leaving it where the visitor put it.
	}

	/**
	 * GPC seen by the browser but not by the server (a cached page, or a
	 * signal the origin never received). Uses the CURRENT posture, so it
	 * runs from present() and again from downgradeToNotice() when a late
	 * posture answer relaxes the page.
	 */
	function applyClientGpc() {
		showGpcNotice();

		var revoking = hasChoice && storedGrantedTracking();
		if (revoking) {
			// A stored choice granted analytics or marketing and the
			// browser is now signalling GPC. That is a genuine change of
			// state, so it is written, swept and recorded.
			//
			// GPC revokes ONLY analytics and marketing. Whatever the
			// visitor decided about `functional` is carried through
			// untouched — force-granting it here would turn a withdrawal
			// signal into a grant the visitor never gave. dnsGrantSet()
			// is exactly that shape, shared with the do-not-sell link.
			setConsent(dnsGrantSet(), 'gpc', { silent: true });
			announce(i18nText('gpc_message', 'Your Global Privacy Control signal has been honored.'));
		} else if ('optout' === posture && !choiceMade()) {
			// A definitive opt-out for this visitor. Recording it stops
			// the notice reappearing on every page. Same shared grant
			// set: functional is default-granted in this posture, so
			// dnsGrantSet() preserves it — and would equally preserve a
			// denial if one somehow existed in state.
			setConsent(dnsGrantSet(), 'gpc', { silent: true });
			announce(i18nText('gpc_message', 'Your Global Privacy Control signal has been honored.'));
		} else {
			// Strict posture with nothing stored: analytics and marketing
			// are already denied by default, so there is nothing to
			// change and nothing worth logging once per pageview. The
			// banner still shows, because functional consent is still an
			// open question.
			announce(i18nText('gpc_message', 'Your Global Privacy Control signal has been honored.'));
		}
	}

	/**
	 * Reveal — or, when the server never emitted one, BUILD — the honored-GPC
	 * notice inside the banner.
	 *
	 * The server renders `<p class="anchor-cmp-gpc-notice">` only when it saw
	 * a `Sec-GPC` header on that request. That is precisely the condition
	 * under which `gpcClientOnly` is FALSE, so on the client-only path (a
	 * cached page, or a browser signalling GPC on a request the origin never
	 * saw) the element does not exist and a lookup finds nothing. Without this
	 * the visitor gets a screen-reader announcement and no visible notice.
	 *
	 * It is built here rather than always rendered server-side on purpose:
	 * the server's markup should keep asserting only what the server actually
	 * detected. Creating it client-side keeps the two honest and independent.
	 */
	function showGpcNotice() {
		if (!banner) { return; }

		var notice = qs('.anchor-cmp-gpc-notice', root);
		if (notice) {
			setHidden(notice, false);
			return;
		}

		notice = document.createElement('p');
		notice.className = 'anchor-cmp-gpc-notice';
		// textContent, mirroring the server's esc_html() — this string is a
		// status message, never markup.
		notice.textContent = i18nText('gpc_message', 'Your Global Privacy Control signal has been honored.');

		// Same slot the server uses: after the body copy, before the actions.
		var body = qs('.anchor-cmp-body', banner);
		var actions = qs('.anchor-cmp-actions', banner);
		if (body && body.parentNode) {
			body.parentNode.insertBefore(notice, body.nextSibling);
		} else if (actions && actions.parentNode) {
			actions.parentNode.insertBefore(notice, actions);
		} else {
			banner.appendChild(notice);
		}
	}

	/** Did the stored choice grant anything GPC revokes? */
	function storedGrantedTracking() {
		var stored = readStoredConsent();
		if (!stored) { return false; }
		return inArray('analytics', stored.cats) || inArray('marketing', stored.cats);
	}

	resolveInitialState();
	numbersGranted = !!state[NUMBERS_CATEGORY];
	earlyBoot();

	// An immediate relax (cached posture answer, a fast response, or the
	// timezone tier) is a change of effective state like any other: scripts
	// in <head> that subscribed to the document event hear it (contract 4).
	if (relaxed) {
		notifyChange(null);
	}
	dispatch('anchor-consent-ready', changeDetail(storedConsentId()));

	if (awaitingPosture) {
		deferredPostureSource().on(onLatePosture);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot, false);
	} else {
		boot();
	}
})();
