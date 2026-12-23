/**
 * Anchor Compliance — head posture bootstrap.
 *
 * Printed INLINE in <head> (Anchor_Compliance_Page_Posture::emit_bootstrap())
 * on every page the module is on. window.AnchorCompliancePosture is how other
 * scripts (Anchor Call Tracking) detect the consent layer before the footer
 * runtime publishes window.AnchorConsent; see the contract in frontend.js
 * SECTION 17.
 *
 * On a page whose posture the server decided (config `deferred: false`: a
 * stored choice, or cache-friendly mode off) it settles at once with that
 * posture and does nothing else.
 *
 * On a cache-friendly page, i.e. the shared strict HTML a full-page cache may
 * replay to anyone, its job is to learn this visitor's real posture as
 * early as possible, so a US visitor's Google tags read "granted" inside the
 * Consent Mode wait_for_update window instead of after the footer runtime.
 *
 * It decides nothing about consent itself. It:
 *   1. starts `GET anchor-compliance/v1/posture` at parse time (unless the
 *      visitor already has a consent cookie: then the runtime owns it and
 *      calls request() only if that cookie turns out to be invalid);
 *   2. on an opt-out answer, caches it in sessionStorage (lawful: storage is
 *      allowed on first paint in an opt-out posture) and, ONLY when there is
 *      no consent cookie and no GPC signal, pushes the same all-granted
 *      Consent Mode update the runtime would push for that visitor;
 *   3. publishes window.AnchorCompliancePosture = { deferred, result, on(fn),
 *      request(), remember() } for assets/frontend.js, which applies the
 *      actual relax (unblocks scripts, swaps the copy) and is the authority.
 *
 * A strict or unknown answer changes nothing here.
 *
 * Deliberately NOT the repo's jQuery IIFE pattern: this runs inline in
 * <head> at parse time, before jQuery (enqueued later, often in the footer)
 * exists, and must start the request as early as possible. Plain ES5, no
 * dependencies.
 */
(function (w, d) {
	'use strict';

	var C = w.AnchorCompliancePostureConfig;
	if (!C || w.AnchorCompliancePosture) { return; }

	var P = { deferred: true === C.deferred && !!C.url, result: null, started: false, early: false };
	var waiting = [];
	w.AnchorCompliancePosture = P;

	// Set by the runtime (frontend.js setConsent) the moment the visitor
	// makes ANY choice on this pageview, persisted or not. A late answer
	// must never grant over a choice, and a cookie check alone misses the
	// cookies-blocked case. Defined here because this file runs first.
	if (true !== w.AnchorComplianceChoiceMade) { w.AnchorComplianceChoiceMade = false; }

	function hasCookie() {
		return (' ' + d.cookie).indexOf(' ' + C.cookie + '=') !== -1;
	}

	function gpc() {
		return true === C.gpc || true === w.navigator.globalPrivacyControl;
	}

	function earlyGrant() {
		if (!C.update || true === w.AnchorComplianceChoiceMade || hasCookie() || gpc()) { return; }
		w.dataLayer = w.dataLayer || [];
		if (typeof w.gtag !== 'function') {
			w.gtag = function () { w.dataLayer.push(arguments); };
		}
		try {
			w.gtag('consent', 'update', C.update);
			P.early = true;
		} catch (e) { /* a tag manager fault must not break the page */ }
	}

	function remember() {
		try { w.sessionStorage.setItem(C.key, 'optout'); } catch (e) { /* storage blocked */ }
	}

	function settle(result) {
		if (P.result) { return; }
		P.result = result;
		if ('optout' === result.posture) {
			if (!result.cached) { remember(); }
			earlyGrant();
		}
		var list = waiting;
		waiting = [];
		for (var i = 0; i < list.length; i++) {
			try { list[i](result); } catch (e) { /* one bad listener must not stop the rest */ }
		}
	}

	/** Calls fn with the result, now if it is known, otherwise once it is. */
	P.on = function (fn) {
		if (typeof fn !== 'function') { return; }
		if (P.result) { fn(P.result); } else { waiting.push(fn); }
	};

	/**
	 * Called by the runtime when IT relaxes this page to opt-out from an
	 * unknown answer (the timezone tier, on hosts that pass no country
	 * header). Later pages of the session then grant from <head> at once,
	 * without asking the server again.
	 */
	P.remember = remember;

	/** Starts the lookup once; later calls are no-ops. */
	P.request = function () {
		if (P.started) { return; }
		P.started = true;

		var cached = null;
		try { cached = w.sessionStorage.getItem(C.key); } catch (e) { /* storage blocked */ }
		if ('optout' === cached) {
			settle({ posture: 'optout', known: true, cached: true });
			return;
		}

		var failed = function () { settle({ posture: 'strict', known: false, failed: true }); };
		var xhr;
		try {
			xhr = new w.XMLHttpRequest();
			// A fresh query string on every ask. Some hosts' page caches (Kinsta's, seen
			// 2026-12-23) store a bare /wp-json/ GET for an hour despite the route's
			// no-store header, so the first visitor's posture was served to everyone:
			// US visitors got the strict gate, EU visitors could get opt-out. Hosts skip
			// the cache for a URL they have never seen, so the answer stays per visitor.
			var bust = '_acmp=' + (new Date().getTime()).toString(36) + Math.random().toString(36).slice(2, 8);
			xhr.open('GET', C.url + (C.url.indexOf('?') === -1 ? '?' : '&') + bust, true);
			xhr.timeout = 4000;
			xhr.setRequestHeader('Accept', 'application/json');
		} catch (e) {
			failed();
			return;
		}
		xhr.onload = function () {
			var body = null;
			if (xhr.status >= 200 && xhr.status < 300) {
				try { body = JSON.parse(xhr.responseText); } catch (e) { body = null; }
			}
			if (!body || typeof body !== 'object') { failed(); return; }
			settle({ posture: 'optout' === body.posture ? 'optout' : 'strict', known: true === body.known });
		};
		xhr.onerror = failed;
		xhr.ontimeout = failed;
		try { xhr.send(null); } catch (e) { failed(); }
	};

	if (!P.deferred) {
		// The server decided this page's posture: nothing to ask, nothing to
		// grant early (the server already printed this visitor's defaults).
		P.started = true;
		P.request = function () {};
		P.remember = function () {};
		P.result = { posture: 'optout' === C.posture ? 'optout' : 'strict', known: true, server: true };
		return;
	}

	if (!hasCookie()) { P.request(); }
})(window, document);
