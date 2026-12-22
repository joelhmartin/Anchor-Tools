/**
 * Anchor Compliance — keeps the consent banner and the re-open pill off other
 * fixed widgets (3.54.1).
 *
 * Sites carry their own bottom-corner furniture: the Anchor accessibility
 * launcher (bottom-left by default), chat bubbles (DearDoc, bottom-right),
 * "Text us" buttons, sticky call bars. The banner used to sit on top of them.
 * This script measures those widgets and moves our UI out of their way:
 *
 *   banner  1. inset it sideways between the left and right widgets when the
 *              row has room (desktop), otherwise
 *           2. lift it above the tallest widget it overlaps (phones, and any
 *              full-width bar, which cannot be dodged sideways).
 *   pill    move it to the other bottom corner, or lift it if both are taken.
 *
 * It only writes CSS custom properties / classes that frontend.css reads
 * (--acmp-avoid-left/-right/-bottom on the banner, --acmp-pill-lift and
 * .anchor-cmp-pill--flipped on the pill, .anchor-cmp--lifted on the root),
 * so with nothing to avoid the page renders exactly as before.
 *
 * Separate from frontend.js on purpose: placement is cosmetic and must never
 * be able to break the consent runtime. It knows nothing about consent; it
 * reacts to the runtime showing and hiding elements (the `hidden` attribute)
 * and re-measures on resize and at 1 s / 3 s, because chat widgets load late.
 *
 * Plain ES5 IIFE, no dependencies, like frontend.js (see CLAUDE.md).
 */
(function () {
	'use strict';

	var GAP = 12;            // px between our UI and a widget
	var BAND = 200;          // only widgets within this many px of the bottom
	var MIN_ROW = 360;       // narrowest the banner may be squeezed to sideways
	var STEP_X = 36;         // sampling grid for elementsFromPoint
	var STEP_Y = 28;

	var root = document.getElementById('anchor-cmp');
	if (!root || !document.elementsFromPoint || !window.getComputedStyle) {
		return;
	}
	var banner = document.getElementById('anchor-cmp-banner');
	var pill = root.querySelector('.anchor-cmp-pill');

	function viewport() {
		var de = document.documentElement;
		return {
			w: (de && de.clientWidth) || window.innerWidth,
			h: window.innerHeight || (de && de.clientHeight) || 0
		};
	}

	function isOurs(el) {
		if (!el || el.nodeType !== 1) { return true; }
		if (el === root || root.contains(el)) { return true; }
		return el.id === 'anchor-cmp-toast';
	}

	function shown(el) {
		if (!el || el.hasAttribute('hidden') || root.hasAttribute('hidden')) { return false; }
		var r = el.getBoundingClientRect();
		return r.width > 0 && r.height > 0;
	}

	/**
	 * The fixed/sticky box a hit element belongs to, or null. Walks the
	 * offsetParent chain (only positioned ancestors, so it is short; a fixed
	 * element ends it). When the fixed element takes no pointer events (a
	 * transparent wrapper around a small button) the positioned descendant
	 * on the hit path is used instead, so the wrapper's empty area is not
	 * avoided. Results are cached per element for one measuring pass.
	 */
	function widgetFor(el, cache) {
		var below = el;
		var node = el;
		var path = [];
		var found = null;
		while (node && node.nodeType === 1) {
			var at = cache.els.indexOf(node);
			if (at !== -1) { found = cache.vals[at]; break; }
			path.push(node);
			var cs = window.getComputedStyle(node);
			if (cs.position === 'fixed' || cs.position === 'sticky') {
				if (cs.visibility === 'hidden' || parseFloat(cs.opacity) === 0) {
					found = null;
				} else {
					found = (cs.pointerEvents === 'none') ? below : node;
				}
				break;
			}
			below = node;
			node = node.offsetParent;
		}
		for (var i = 0; i < path.length; i++) {
			cache.els.push(path[i]);
			cache.vals.push(found);
		}
		return found;
	}

	/** Rects of the other fixed widgets in the bottom band of the viewport. */
	function bottomWidgets() {
		var vp = viewport();
		var cache = { els: [], vals: [] };
		var seen = [];
		var rects = [];
		var x, y, i, stack, w, r;

		for (y = vp.h - 4; y > vp.h - BAND; y -= STEP_Y) {
			for (x = 4; x < vp.w; x += STEP_X) {
				stack = document.elementsFromPoint(x, y);
				for (i = 0; i < stack.length; i++) {
					if (isOurs(stack[i])) { continue; }
					w = widgetFor(stack[i], cache);
					if (!w || isOurs(w)) { continue; }
					if (seen.indexOf(w) !== -1) { break; }
					seen.push(w);
					r = w.getBoundingClientRect();
					// Not furniture: an open chat panel or anything that reaches
					// into the top half (headers, navs, side drawers).
					if (r.height > vp.h * 0.5 || r.top < vp.h * 0.5 || r.bottom < vp.h - BAND) { break; }
					rects.push({ left: r.left, right: r.right, top: r.top, bottom: r.bottom, width: r.width });
					break;
				}
			}
		}
		return rects;
	}

	function overlaps(a, b, gap) {
		return a.left < b.right + gap && a.right > b.left - gap &&
			a.top < b.bottom + gap && a.bottom > b.top - gap;
	}

	function anyHit(rect, widgets) {
		for (var i = 0; i < widgets.length; i++) {
			if (overlaps(rect, widgets[i], GAP - 1)) { return true; }
		}
		return false;
	}

	function setVar(el, name, px) {
		if (px > 0) {
			el.style.setProperty(name, Math.ceil(px) + 'px');
		} else {
			el.style.removeProperty(name);
		}
	}

	function clearBanner() {
		setVar(banner, '--acmp-avoid-left', 0);
		setVar(banner, '--acmp-avoid-right', 0);
		setVar(banner, '--acmp-avoid-bottom', 0);
		root.classList.remove('anchor-cmp--lifted');
	}

	/** Lift `rect` above every widget it shares columns with. Returns px. */
	function liftOver(rect, widgets, vh) {
		var need = 0;
		for (var i = 0; i < widgets.length; i++) {
			var w = widgets[i];
			if (w.left < rect.right + GAP && w.right > rect.left - GAP) {
				need = Math.max(need, (vh - w.top) + GAP);
			}
		}
		return Math.max(0, need - (vh - rect.bottom));
	}

	function placeBanner(widgets) {
		var vp = viewport();
		clearBanner();
		if (!shown(banner) || root.classList.contains('anchor-cmp--top')) { return; }

		var r = banner.getBoundingClientRect();
		// A centred dialog (modal preset) is not bottom furniture.
		if (r.bottom < vp.h - BAND || !anyHit(r, widgets)) { return; }

		var rootStyle = window.getComputedStyle(root);
		var padL = parseFloat(rootStyle.paddingLeft) || 0;
		var padR = parseFloat(rootStyle.paddingRight) || 0;

		// 1. Sideways, when the banner is not already a full-width sheet/bar.
		if (r.width < vp.w * 0.9) {
			var left = 0;
			var right = 0;
			var mid = (r.left + r.right) / 2;
			for (var i = 0; i < widgets.length; i++) {
				var w = widgets[i];
				if (w.top > r.bottom + GAP || w.bottom < r.top - GAP) { continue; }
				if ((w.left + w.right) / 2 < mid) {
					left = Math.max(left, w.right + GAP);
				} else {
					right = Math.max(right, (vp.w - w.left) + GAP);
				}
			}
			var room = vp.w - left - right;
			if (room >= Math.min(r.width, MIN_ROW)) {
				setVar(banner, '--acmp-avoid-left', left - padL);
				setVar(banner, '--acmp-avoid-right', right - padR);
				if (!anyHit(banner.getBoundingClientRect(), widgets)) { return; }
				setVar(banner, '--acmp-avoid-left', 0);
				setVar(banner, '--acmp-avoid-right', 0);
			}
		}

		// 2. Up, above the widgets it would otherwise cover.
		var lift = liftOver(banner.getBoundingClientRect(), widgets, vp.h);
		if (lift > 0) {
			setVar(banner, '--acmp-avoid-bottom', lift);
			if (vp.h - r.bottom < 1) { root.classList.add('anchor-cmp--lifted'); }
		}
	}

	function placePill(widgets) {
		if (!pill) { return; }
		var vp = viewport();
		pill.classList.remove('anchor-cmp-pill--flipped');
		setVar(pill, '--acmp-pill-lift', 0);
		if (!shown(pill)) { return; }

		var home = pill.getBoundingClientRect();
		if (!anyHit(home, widgets)) { return; }

		pill.classList.add('anchor-cmp-pill--flipped');
		if (!anyHit(pill.getBoundingClientRect(), widgets)) { return; }

		// Both corners taken: stay home, above the widget there.
		pill.classList.remove('anchor-cmp-pill--flipped');
		setVar(pill, '--acmp-pill-lift', liftOver(home, widgets, vp.h));
	}

	var busy = false;
	function place() {
		if (busy) { return; }
		busy = true;
		try {
			var bannerUp = shown(banner);
			var pillUp = pill && shown(pill);
			if (bannerUp || pillUp) {
				var widgets = bottomWidgets();
				if (banner) { placeBanner(widgets); }
				placePill(widgets);
			}
		} catch (e) {
			// Cosmetic only: never let a measuring failure surface.
		}
		busy = false;
	}

	var raf = window.requestAnimationFrame || function (fn) { return window.setTimeout(fn, 16); };
	var queued = false;
	function schedule() {
		if (queued) { return; }
		queued = true;
		raf(function () {
			queued = false;
			place();
		});
	}

	var resizeTimer = null;
	window.addEventListener('resize', function () {
		window.clearTimeout(resizeTimer);
		resizeTimer = window.setTimeout(schedule, 150);
	}, false);
	window.addEventListener('load', schedule, false);

	// The runtime shows and hides the banner, preference center and pill
	// with the `hidden` attribute; re-place whenever that changes. Our own
	// style/class writes are not watched, so this cannot loop.
	if (window.MutationObserver) {
		var mo = new window.MutationObserver(function () {
			schedule();
			// The banner rises in over .34 s; measure again once it has landed.
			window.setTimeout(schedule, 400);
		});
		mo.observe(root, { attributes: true, attributeFilter: ['hidden'], subtree: true });
	}

	schedule();
	window.setTimeout(schedule, 1000);
	window.setTimeout(schedule, 3000);

	// For tests and for sites that open their own widget later.
	window.AnchorCompliancePlace = schedule;
})();
