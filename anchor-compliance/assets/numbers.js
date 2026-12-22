/**
 * Anchor Compliance — original phone numbers back on a marketing opt-out.
 *
 * Call-tracking scripts (CallTrackingMetrics, Anchor Call Tracking, CallRail,
 * WhatConverts) swap the phone numbers on the page for tracking numbers.
 * Withdrawing marketing consent blocks them on later pages and deletes their
 * cookies, but the numbers already swapped on THIS page would stay swapped,
 * and a visitor who calls one is still tracked. This file remembers every
 * number as the page first showed it and writes those originals back.
 *
 * Shared primitive, one implementation: frontend.js drives it (guard() on
 * every change of marketing consent) and exposes restore() publicly as
 * window.AnchorConsent.restoreNumbers() for other call-tracking scripts.
 *
 *   - Snapshot: runs the moment this file executes (footer, just before
 *     frontend.js), then again at DOMContentLoaded. Every text node that
 *     contains a phone number and every `tel:` href is recorded with the
 *     value seen FIRST, in a WeakMap keyed by node, plus its parent and
 *     child index so the slot can be found again when a swap script
 *     replaces the node instead of editing it.
 *   - Watch: a MutationObserver records numbers that change or appear
 *     later, keeping the first value (the mutation's oldValue) per node.
 *   - Restore: writes the originals back. guard(true) restores at once and
 *     re-applies every 250 ms so the swap script cannot re-swap; guard(false)
 *     stops the loop.
 *
 * LIMIT: a number a swap script changed before this file ran (its script
 * swapped mid-parse) is recorded as already swapped; nothing on the page
 * still knows the original. Swap scripts normally wait for DOMContentLoaded.
 *
 * Plain ES5, no jQuery: it runs in the footer next to frontend.js, which
 * loads before jQuery and shares its syntax rules (see CLAUDE.md).
 */
(function (w, d) {
	'use strict';

	if (w.AnchorComplianceNumbers) { return; }

	// A North American number, the shape call tracking swaps: 555-123-4567,
	// (555) 123-4567, 555.123.4567, +1 555 123 4567.
	var PHONE_RE = /(?:\+?1[\s.\-]?)?\(?\d{3}\)?[\s.\-\u00a0]?\d{3}[\s.\-\u00a0]?\d{4}/;
	var SKIP = { SCRIPT: 1, STYLE: 1, NOSCRIPT: 1, TEXTAREA: 1, TEMPLATE: 1 };
	var REAPPLY_MS = 250;

	var records = [];
	var byNode = (typeof w.WeakMap === 'function') ? new w.WeakMap() : null;
	var loop = null;

	function isPhoneText(value) {
		return !!value && PHONE_RE.test(value);
	}

	function isTel(value) {
		return !!value && /^\s*tel:/i.test(value);
	}

	function lookup(node) {
		if (byNode) { return byNode.get(node) || null; }
		for (var i = 0; i < records.length; i++) {
			if (records[i].node === node) { return records[i]; }
		}
		return null;
	}

	function indexIn(node) {
		var parent = node.parentNode;
		if (!parent) { return -1; }
		for (var i = 0; i < parent.childNodes.length; i++) {
			if (parent.childNodes[i] === node) { return i; }
		}
		return -1;
	}

	function bind(record, node) {
		record.node = node;
		record.parent = node.parentNode;
		record.index = indexIn(node);
		if (byNode) { byNode.set(node, record); }
	}

	/** A record whose node left the page and whose slot `node` now fills. */
	function orphanAt(node, kind) {
		var parent = node.parentNode;
		var index = indexIn(node);
		for (var i = 0; i < records.length; i++) {
			var r = records[i];
			if (r.kind === kind && r.parent === parent && r.index === index && r.node !== node && r.node.parentNode !== parent) {
				return r;
			}
		}
		return null;
	}

	/** Remembers `value` as the original for `node` unless it has one already. */
	function remember(node, kind, value) {
		if (lookup(node)) { return; }
		var orphan = orphanAt(node, kind);
		if (orphan) {
			// The swap script replaced the node: the slot keeps its original.
			bind(orphan, node);
			return;
		}
		var record = { kind: kind, value: value, node: null, parent: null, index: -1 };
		bind(record, node);
		records.push(record);
	}

	function skipped(el) {
		for (var n = el; n && n.nodeType === 1; n = n.parentNode) {
			if (SKIP[n.nodeName]) { return true; }
		}
		return false;
	}

	function recordText(node, value) {
		if (isPhoneText(value) && !skipped(node.parentNode)) { remember(node, 'text', value); }
	}

	function recordHref(el, value) {
		if (isTel(value)) { remember(el, 'href', value); }
	}

	/** Records every number inside `root` (an element or a text node). */
	function scan(root) {
		if (!root) { return; }
		if (root.nodeType === 3) {
			recordText(root, root.nodeValue);
			return;
		}
		if (root.nodeType !== 1 || SKIP[root.nodeName]) { return; }
		if (root.nodeName === 'A') { recordHref(root, root.getAttribute('href')); }

		var links = root.querySelectorAll ? root.querySelectorAll('a[href]') : [];
		for (var i = 0; i < links.length; i++) { recordHref(links[i], links[i].getAttribute('href')); }

		var walker = d.createTreeWalker(root, 4 /* NodeFilter.SHOW_TEXT */, null, false);
		for (var t = walker.nextNode(); t; t = walker.nextNode()) { recordText(t, t.nodeValue); }
	}

	// Our own writes in restore() come back here too; they are harmless,
	// because each node they touch already has its original recorded.
	function onMutations(list) {
		for (var i = 0; i < list.length; i++) {
			var m = list[i];
			if ('characterData' === m.type) {
				// oldValue is what the node said before the change: the original.
				recordText(m.target, m.oldValue);
			} else if ('attributes' === m.type) {
				recordHref(m.target, m.oldValue);
			} else {
				for (var j = 0; j < m.addedNodes.length; j++) { scan(m.addedNodes[j]); }
			}
		}
	}

	/** The node now holding `record`'s slot, or null when it is gone. */
	function current(record) {
		var node = record.node;
		if (node && record.parent && node.parentNode === record.parent) { return node; }
		var parent = record.parent;
		var slot = parent && parent.childNodes ? parent.childNodes[record.index] : null;
		if (!slot) { return null; }
		if ('text' === record.kind && slot.nodeType === 3 && isPhoneText(slot.nodeValue)) { return slot; }
		if ('href' === record.kind && slot.nodeType === 1 && isTel(slot.getAttribute('href'))) { return slot; }
		return null;
	}

	/**
	 * Writes every recorded original back.
	 *
	 * @return {number} how many numbers were changed back.
	 */
	function restore() {
		var changed = 0;
		for (var i = 0; i < records.length; i++) {
			var r = records[i];
			var node = current(r);
			if (!node) { continue; }
			if (node !== r.node) { bind(r, node); }
			if ('text' === r.kind && node.nodeValue !== r.value) {
				node.nodeValue = r.value;
				changed++;
			} else if ('href' === r.kind && node.getAttribute('href') !== r.value) {
				node.setAttribute('href', r.value);
				changed++;
			}
		}
		return changed;
	}

	/**
	 * true: marketing is denied, so restore now and keep restoring every
	 * 250 ms. false: marketing is granted, so stop the loop.
	 */
	function guard(denied) {
		if (denied) {
			restore();
			if (!loop) { loop = w.setInterval(restore, REAPPLY_MS); }
		} else if (loop) {
			w.clearInterval(loop);
			loop = null;
		}
	}

	function start() {
		scan(d.body);
		if (typeof w.MutationObserver !== 'function' || !d.body) { return; }
		new w.MutationObserver(onMutations).observe(d.body, {
			childList: true,
			subtree: true,
			characterData: true,
			characterDataOldValue: true,
			attributes: true,
			attributeOldValue: true,
			attributeFilter: ['href']
		});
	}

	w.AnchorComplianceNumbers = {
		restore: restore,
		guard: guard,
		/** @return {boolean} whether the re-apply loop is running. */
		guarding: function () { return null !== loop; }
	};

	if (d.body) {
		start();
	} else {
		d.addEventListener('DOMContentLoaded', start, false);
	}
	// Markup printed after this script (other footer output) is ready here.
	d.addEventListener('DOMContentLoaded', function () { scan(d.body); }, false);
})(window, document);
