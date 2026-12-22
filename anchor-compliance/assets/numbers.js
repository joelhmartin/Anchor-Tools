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
 *     value seen FIRST, in a WeakMap keyed by node, plus its parent, child
 *     index and neighbours so the slot can be found again when a swap
 *     script replaces the node instead of editing it (positions are
 *     refreshed on every structural change). A link replaced whole takes
 *     its text originals with it.
 *   - Watch: a MutationObserver records numbers that change or appear
 *     later, keeping the first value (the mutation's oldValue) per node,
 *     and forgets numbers whose whole subtree left the page.
 *   - Restore: writes the original NUMBERS back (only the phone-number
 *     parts of a text node, so other text in it keeps any later change;
 *     a tel: href whole). guard(true) restores at once and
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

	/** Every phone number in `value`, in order. */
	function phoneMatches(value) {
		return String(value || '').match(new RegExp(PHONE_RE.source, 'g')) || [];
	}

	/**
	 * `value` with its phone numbers replaced, in order, by `originals`. Only
	 * the numbers change: other text in the same node (a price, a date) that
	 * changed since the snapshot is left as it is now.
	 */
	function withOriginalNumbers(value, originals) {
		var k = 0;
		return String(value).replace(new RegExp(PHONE_RE.source, 'g'), function (found) {
			return (k < originals.length) ? originals[k++] : found;
		});
	}

	function inPage(node) {
		return !!node && (node === d.documentElement || d.documentElement.contains(node));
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

	/** Saves where `node` sits: parent, child index and both neighbours. */
	function place(record, node) {
		record.parent = node.parentNode;
		record.index = indexIn(node);
		record.prev = node.previousSibling;
		record.next = node.nextSibling;
	}

	function bind(record, node) {
		record.node = node;
		place(record, node);
		if (byNode) { byNode.set(node, record); }
	}

	function attached(record) {
		return !!record.node && !!record.parent && record.node.parentNode === record.parent;
	}

	/**
	 * Refresh the saved place of every recorded node still where it was, so
	 * a sibling removed or added since (an icon before the number) cannot
	 * leave a stale index behind for the next replacement to miss.
	 */
	function reindex() {
		for (var i = 0; i < records.length; i++) {
			if (attached(records[i])) { place(records[i], records[i].node); }
		}
	}

	/**
	 * Whether `node` fills the slot `record`'s replaced node left: same
	 * parent, and a surviving neighbour or the saved index lines up.
	 */
	function fillsSlot(record, node) {
		if (node.parentNode !== record.parent) { return false; }
		if (record.prev && record.prev.parentNode === record.parent) { return node.previousSibling === record.prev; }
		if (record.next && record.next.parentNode === record.parent) { return node.nextSibling === record.next; }
		return indexIn(node) === record.index;
	}

	/** A record whose node left the page and whose slot `node` now fills. */
	function orphanAt(node, kind) {
		for (var i = 0; i < records.length; i++) {
			var r = records[i];
			if (r.kind === kind && r.node !== node && !attached(r) && fillsSlot(r, node)) {
				return r;
			}
		}
		return null;
	}

	/** Child-index path from `root` down to `node`, or null. */
	function pathTo(root, node) {
		var path = [];
		var n = node;
		while (n && n !== root) {
			var i = indexIn(n);
			if (i < 0) { return null; }
			path.unshift(i);
			n = n.parentNode;
		}
		return n === root ? path : null;
	}

	/**
	 * A link the swap script replaced whole: its href record moved to the
	 * new element, and the number text inside moves with it, so the new
	 * text is not recorded as if the tracking number were the original.
	 */
	function carryDescendants(oldEl, newEl) {
		for (var i = 0; i < records.length; i++) {
			var r = records[i];
			if ('text' !== r.kind || !r.node || !oldEl.contains(r.node)) { continue; }
			var path = pathTo(oldEl, r.node);
			var target = newEl;
			for (var p = 0; path && target && p < path.length; p++) { target = target.childNodes[path[p]]; }
			if (path && target && target.nodeType === 3 && !lookup(target)) { bind(r, target); }
		}
	}

	/** Remembers `value` as the original for `node` unless it has one already. */
	function remember(node, kind, value) {
		if (lookup(node)) { return; }
		var orphan = orphanAt(node, kind);
		if (orphan) {
			// The swap script replaced the node: the slot keeps its original.
			var old = orphan.node;
			bind(orphan, node);
			if ('href' === kind && old) { carryDescendants(old, node); }
			return;
		}
		var record = { kind: kind, value: value, numbers: phoneMatches(value), node: null };
		bind(record, node);
		records.push(record);
	}

	/**
	 * Forget numbers whose node and parent have both left the page and that
	 * no replacement took over: nothing can show them again, and without
	 * this a page that keeps re-rendering grows the list (and the 250 ms
	 * loop) without limit.
	 */
	function prune() {
		var kept = [];
		for (var i = 0; i < records.length; i++) {
			var r = records[i];
			if (inPage(r.node) || inPage(r.parent)) { kept.push(r); }
		}
		records = kept;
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
		// Links first: a replaced link carries its text records over
		// (carryDescendants) before the text walk could record them anew.
		if (root.nodeName === 'A') { recordHref(root, root.getAttribute('href')); }

		var links = root.querySelectorAll ? root.querySelectorAll('a[href]') : [];
		for (var i = 0; i < links.length; i++) { recordHref(links[i], links[i].getAttribute('href')); }

		var walker = d.createTreeWalker(root, 4 /* NodeFilter.SHOW_TEXT */, null, false);
		for (var t = walker.nextNode(); t; t = walker.nextNode()) { recordText(t, t.nodeValue); }
	}

	// Our own writes in restore() come back here too; they are harmless,
	// because each node they touch already has its original recorded.
	function onMutations(list) {
		var structural = false;
		for (var c = 0; c < list.length; c++) {
			if ('childList' === list[c].type) { structural = true; break; }
		}
		if (structural) { reindex(); }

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

		if (structural) {
			reindex();
			prune();
		}
	}

	/** The node now holding `record`'s slot, or null when it is gone. */
	function current(record) {
		if (attached(record)) { return record.node; }
		var parent = record.parent;
		if (!parent || !parent.childNodes) { return null; }
		for (var i = 0; i < parent.childNodes.length; i++) {
			var slot = parent.childNodes[i];
			if (lookup(slot) || !fillsSlot(record, slot)) { continue; }
			if ('text' === record.kind && slot.nodeType === 3 && isPhoneText(slot.nodeValue)) { return slot; }
			if ('href' === record.kind && slot.nodeType === 1 && isTel(slot.getAttribute('href'))) { return slot; }
		}
		return null;
	}

	/**
	 * Writes every recorded original back: the phone numbers inside a text
	 * node (nothing else in it) and the whole value of a tel: href.
	 *
	 * @return {number} how many nodes were changed back.
	 */
	function restore() {
		var changed = 0;
		for (var i = 0; i < records.length; i++) {
			var r = records[i];
			var node = current(r);
			if (!node) { continue; }
			if (node !== r.node) { bind(r, node); }
			if ('text' === r.kind) {
				var restored = withOriginalNumbers(node.nodeValue, r.numbers);
				if (restored !== node.nodeValue) {
					node.nodeValue = restored;
					changed++;
				}
			} else if (node.getAttribute('href') !== r.value) {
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
		/** @return {number} how many numbers are remembered (for tests). */
		size: function () { return records.length; },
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
