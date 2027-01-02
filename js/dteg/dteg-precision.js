/*
 * Detegrity (DTEG) -- precision / near-pinpoint identity module.
 * -------------------------------------------------------------
 * DTEG already collects a very broad signal set (dteg-collect/extra/detect).
 * What this module adds is IDENTITY, not more raw entropy: it distils the most
 * distinctive signal groups into a canonical, comparable "precise" vector --
 * one short sub-hash per group -- plus a roll-up `precise` hash.
 *
 * Why a vector and not just a hash: two sessions of the exact same browser can
 * differ in a single volatile signal (a font list that loaded late, a codec
 * probe that timed out). A single whole-payload hash (`fp`) then changes
 * completely. A per-group vector lets the server (inc/mod/pending.php
 * imgboard_fp_precise_match) score SIMILARITY group-by-group, so the same
 * device still reads as a near-exact match even when one component drifts --
 * which is what lets staff near-pinpoint a user across sightings / cookies / IPs.
 *
 * Additive and safe by construction:
 *  - It touches ONLY the full `fp` payload (components.precise); it does NOT
 *    change the durable `stable` hash composition, so existing fingerprint
 *    identities and fingerprint bans keep matching.
 *  - It runs no new probe and triggers no permission prompt -- it reads only
 *    signals the other modules already collected.
 *
 * assemble() in dteg-collect.js calls window.DTEG.precise(components) if present
 * (it loads after collect, before run()), so the vector is rebuilt on every
 * assemble and the final send carries the complete one.
 */
(function () {
	'use strict';
	var D = window.DTEG;
	if (!D) { return; }

	var hash = D.hash || function (v) { return String(v); };
	var shortHash = D.shortHash || function (v) { return hash(v).slice(0, 8); };

	// Pull a value out of components by "group.key" path, tolerating the "✕ err"
	// strings probe() stores and missing groups. Returns '' when absent.
	function pick(c, group, key) {
		try {
			var g = c[group];
			if (!g || typeof g !== 'object') { return ''; }
			if (g.supported === false || g.unsupported) { return ''; } // same for everyone, so no identity
			var v = (key == null) ? g : g[key];
			if (v == null) { return ''; }
			if (typeof v === 'string' && v.charAt(0) === '\u2715') { return ''; } // ✕ probe error
			return (typeof v === 'object') ? JSON.stringify(v) : String(v);
		} catch (e) { return ''; }
	}

	// Sub-hash of one group's identifying content. Empty content -> '' so the
	// server skips the group for this device instead of matching "both empty".
	function sub(parts) {
		var joined = parts.filter(function (p) { return p !== ''; }).join('|');
		return joined === '' ? '' : shortHash(joined);
	}

	// Build the canonical identity vector. Keys are stable strings; the server
	// knows their relative weights (strong physical-device signals vs. soft ones).
	// Each entry distils what is MOST invariant-yet-distinctive about that group.
	function buildVector(c) {
		var v = {};
		// Randomised reads change every session: they identify nobody and only hide real matches.
		var canvasNoise = !!(c.canvas && c.canvas.noise), audioNoise = !!(c.audio && c.audio.noise);

		// --- strong: tied to the physical GPU / audio stack / rasteriser ---
		v.canvas = canvasNoise ? '' : sub([pick(c, 'canvas', 'image') || pick(c, 'canvas', 'hash')]);
		v.audio  = audioNoise ? '' : sub([pick(c, 'audio', 'hash')]);
		v.webgl  = sub([
			pick(c, 'webgl', 'unmaskedRenderer') || pick(c, 'webgl', 'renderer'),
			pick(c, 'webgl', 'unmaskedVendor') || pick(c, 'webgl', 'vendor'),
			pick(c, 'webglParams', null),
			pick(c, 'webglPrecision', null)
		]);
		v.fonts  = sub([pick(c, 'fonts', 'hash'), pick(c, 'fonts', 'installed')]);

		// --- medium: OS / build / locale data, text + media rendering stacks ---
		v.text   = sub([pick(c, 'textMetrics', null)]);
		v.emoji  = canvasNoise ? '' : sub([pick(c, 'emojiRender', null)]);
		v.voices = (c.voices && c.voices.count) ? sub([pick(c, 'voices', 'hash')]) : ''; // no voices: same for everyone
		v.math   = sub([JSON.stringify(c.math || '')]);
		v.intl   = sub([pick(c, 'intlDeep', null), pick(c, 'locale', 'timezone')]);
		// ICU/CLDR data build (Intl.supportedValuesOf) -- a new, additive group; absent on
		// older sightings, so it only ever adds matching power, never breaks existing ones.
		v.intlx  = sub([
			pick(c, 'intlSupported', 'timeZoneHash'), pick(c, 'intlSupported', 'currencyHash'),
			pick(c, 'intlSupported', 'calendarHash'), pick(c, 'intlSupported', 'numberingSystemHash'),
			pick(c, 'intlSupported', 'unitHash')
		]);
		// Fixed order and without "smooth", which browsers change with what was played lately.
		var caps = c.mediaCaps || {};
		v.codecs = sub([pick(c, 'media', null)].concat(['v0', 'v1', 'v2', 'v3', 'a0', 'a1'].map(function (k) {
			return caps[k] ? String(caps[k]).charAt(0) + String(caps[k]).charAt(2) : '';
		})));
		v.css    = sub([pick(c, 'cssEnv', null), pick(c, 'cssMedia', null)]);

		// --- hardware/display geometry: coarse but very sticky per machine ---
		v.screen = sub([
			pick(c, 'screen', 'width'), pick(c, 'screen', 'height'),
			pick(c, 'screen', 'colorDepth'), pick(c, 'screen', 'devicePixelRatio'),
			pick(c, 'screen', 'availWidth'), pick(c, 'screen', 'availHeight')
		]);
		v.hw = sub([
			pick(c, 'nav', 'platform'), pick(c, 'nav', 'hardwareConcurrency'),
			pick(c, 'nav', 'deviceMemory'), pick(c, 'nav', 'maxTouchPoints')
		]);

		// --- read from the page itself, so they survive randomised canvas and audio ---
		// (2.5.9; a device last seen before that simply has none of them yet)
		var fixed = !!(c.timerResolution && c.timerResolution.coarse); // Tor Browser, LibreWolf: made-up answers, same for all
		v.look   = fixed ? '' : sub([pick(c, 'systemLook', 'fonts'), pick(c, 'systemLook', 'colors'), pick(c, 'systemLook', 'controls')]);
		v.glyphs = fixed ? '' : sub([pick(c, 'glyphs', 'sizes')]);
		v.added  = fixed ? '' : sub([pick(c, 'addedFonts', 'installed')]);

		// drop empty groups so the server only compares what this device actually has
		var out = {};
		for (var k in v) { if (v.hasOwnProperty(k) && v[k] !== '') { out[k] = v[k]; } }
		return out;
	}

	// Exposed to assemble() in dteg-collect.js.
	D.precise = function (components) {
		try {
			var vector = buildVector(components || {});
			var keys = Object.keys(vector).sort();
			var flat = keys.map(function (k) { return k + ':' + vector[k]; }).join('~');
			return { v: vector, h: flat === '' ? '' : hash(flat), n: keys.length };
		} catch (e) { return null; }
	};
})();
