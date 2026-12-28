/*
 * collapsible.js - example.com
 *
 * Remembers whether a collapsible mod section is open or shut, so a mod can fold
 * away the long lists (blocked links, file hashes, dashboard categories) and have
 * them stay folded on the next visit. Works on any <details data-collapse="KEY">;
 * the KEY must be stable and unique per section. No JS is required for the folding
 * itself - <details> does that natively - this only persists the choice and makes
 * sure an in-page anchor (?/Blocks#links) opens the section it points at.
 */
(function () {
	'use strict';

	var PREFIX = 'imgboard_collapse:';

	function store(key, open) {
		try { localStorage.setItem(PREFIX + key, open ? 'open' : 'shut'); } catch (e) {}
	}

	function restore(d, key) {
		var v;
		try { v = localStorage.getItem(PREFIX + key); } catch (e) { return; }
		if (v === 'open') { d.open = true; }
		else if (v === 'shut') { d.open = false; }
	}

	// Navigating to an element inside (or that is) a closed <details> should reveal
	// it. Walk up from the targeted node opening every <details> on the way.
	function openForHash() {
		if (!location.hash || location.hash.length < 2) { return; }
		var el;
		try { el = document.querySelector(location.hash); } catch (e) { return; }
		while (el) {
			if (el.tagName === 'DETAILS') { el.open = true; }
			el = el.parentElement;
		}
	}

	function init() {
		var ds = document.querySelectorAll('details[data-collapse]');
		for (var i = 0; i < ds.length; i++) {
			(function (d) {
				var key = d.getAttribute('data-collapse');
				if (!key) { return; }
				restore(d, key);
				d.addEventListener('toggle', function () { store(key, d.open); });
			})(ds[i]);
		}
		openForHash();
		window.addEventListener('hashchange', openForHash);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
