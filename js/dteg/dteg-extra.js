/*
 * Detegrity (DTEG) -- extra signal module.
 * ----------------------------------------
 * Registers additional entropy sources with the core collector (window.DTEG,
 * defined in dteg-collect.js) via DTEG.register(name, fn). Everything here is
 * additive: these feed the full `components` payload and the per-session `fp`
 * hash that staff read in the mod panel, but NOT the durable `stable` hash, so
 * existing fingerprint identities keep matching across this upgrade.
 *
 * Every probe is wrapped so a missing/throwing API yields {} or a null field and
 * never breaks collection. Async probes return a Promise and are capped by the
 * core's slow-job settle.
 */
(function () {
	'use strict';
	var D = window.DTEG;
	if (!D || typeof D.register !== 'function') { return; }

	var hash = (D.hash || function (v) { return String(v); });
	function safe(fn, dflt) { try { var v = fn(); return (v === undefined ? (dflt !== undefined ? dflt : null) : v); } catch (e) { return (dflt !== undefined ? dflt : null); } }
	function has(fn) { try { return !!fn(); } catch (e) { return false; } }
	function bits(map) { var o = {}; for (var k in map) { if (Object.prototype.hasOwnProperty.call(map, k)) { o[k] = has(map[k]) ? 1 : 0; } } return o; }

	/* ---- CSS environment: colour gamut, dynamic range, user prefs ---------- */
	D.register('cssEnv', function () {
		function mm(q) { try { return window.matchMedia(q).matches; } catch (e) { return null; } }
		function first(prefix, vals) { for (var i = 0; i < vals.length; i++) { if (mm('(' + prefix + ': ' + vals[i] + ')')) { return vals[i]; } } return null; }
		return {
			colorGamut: first('color-gamut', ['rec2020', 'p3', 'srgb']),
			dynamicRange: first('dynamic-range', ['high', 'standard']),
			videoDynamicRange: first('video-dynamic-range', ['high', 'standard']),
			forcedColors: first('forced-colors', ['active', 'none']),
			invertedColors: first('inverted-colors', ['inverted', 'none']),
			prefersColorScheme: first('prefers-color-scheme', ['dark', 'light']),
			prefersContrast: first('prefers-contrast', ['more', 'less', 'custom', 'no-preference']),
			prefersReducedMotion: first('prefers-reduced-motion', ['reduce', 'no-preference']),
			prefersReducedData: first('prefers-reduced-data', ['reduce', 'no-preference']),
			prefersReducedTransparency: first('prefers-reduced-transparency', ['reduce', 'no-preference']),
			monochrome: mm('(monochrome)'),
			pointer: first('pointer', ['fine', 'coarse', 'none']),
			anyPointer: first('any-pointer', ['fine', 'coarse', 'none']),
			hover: first('hover', ['hover', 'none']),
			anyHover: first('any-hover', ['hover', 'none']),
			update: first('update', ['fast', 'slow', 'none']),
			scripting: first('scripting', ['enabled', 'initial-only', 'none']),
			colorDepthMedia: first('color', ['8', '10', '12', '16']),
			resolutionDppx: safe(function () { for (var d = 1; d <= 5; d += 0.25) { if (window.matchMedia('(resolution: ' + d + 'dppx)').matches) { return d; } } return null; })
		};
	});

	/* ---- Media Capabilities: smooth / power-efficient decode per codec ----- */
	D.register('mediaCaps', function () {
		if (!(navigator.mediaCapabilities && navigator.mediaCapabilities.decodingInfo)) { return Promise.resolve({ supported: false }); }
		var vids = [
			{ contentType: 'video/mp4; codecs="avc1.42E01E"', width: 1920, height: 1080, bitrate: 4000000, framerate: 30 },
			{ contentType: 'video/webm; codecs="vp9"', width: 1920, height: 1080, bitrate: 4000000, framerate: 30 },
			{ contentType: 'video/mp4; codecs="hvc1.1.6.L93.B0"', width: 3840, height: 2160, bitrate: 20000000, framerate: 60 },
			{ contentType: 'video/mp4; codecs="av01.0.08M.08"', width: 1920, height: 1080, bitrate: 4000000, framerate: 30 }
		];
		var auds = [
			{ contentType: 'audio/mp4; codecs="mp4a.40.2"', channels: 2, bitrate: 128000, samplerate: 44100 },
			{ contentType: 'audio/webm; codecs="opus"', channels: 2, bitrate: 128000, samplerate: 48000 }
		];
		var jobs = [];
		var out = {};
		vids.forEach(function (c, i) {
			jobs.push(navigator.mediaCapabilities.decodingInfo({ type: 'media-source', video: c }).then(function (r) {
				out['v' + i] = [r.supported ? 1 : 0, r.smooth ? 1 : 0, r.powerEfficient ? 1 : 0].join('');
			})['catch'](function () { out['v' + i] = 'x'; }));
		});
		auds.forEach(function (c, i) {
			jobs.push(navigator.mediaCapabilities.decodingInfo({ type: 'media-source', audio: c }).then(function (r) {
				out['a' + i] = [r.supported ? 1 : 0, r.smooth ? 1 : 0, r.powerEfficient ? 1 : 0].join('');
			})['catch'](function () { out['a' + i] = 'x'; }));
		});
		return Promise.all(jobs).then(function () { out.supported = true; return out; })['catch'](function () { return out; });
	});

	/* ---- Intl deep: DisplayNames, Segmenter, formatters, locale quirks ----- */
	D.register('intlDeep', function () {
		var o = {};
		o.has = bits({
			DisplayNames: function () { return Intl.DisplayNames; },
			Segmenter: function () { return Intl.Segmenter; },
			ListFormat: function () { return Intl.ListFormat; },
			RelativeTimeFormat: function () { return Intl.RelativeTimeFormat; },
			PluralRules: function () { return Intl.PluralRules; },
			DurationFormat: function () { return Intl.DurationFormat; }
		});
		o.region = safe(function () { return new Intl.DisplayNames(['en'], { type: 'region' }).of('US'); });
		o.language = safe(function () { return new Intl.DisplayNames(['en'], { type: 'language' }).of('zh-Hant'); });
		o.currencyName = safe(function () { return new Intl.DisplayNames(['en'], { type: 'currency' }).of('EUR'); });
		o.list = safe(function () { return new Intl.ListFormat('en', { style: 'long', type: 'conjunction' }).format(['a', 'b', 'c']); });
		o.relative = safe(function () { return new Intl.RelativeTimeFormat('en', { numeric: 'auto' }).format(-1, 'day'); });
		o.plural = safe(function () { return new Intl.PluralRules('en-US').select(1.5); });
		o.segments = safe(function () { return Array.from(new Intl.Segmenter('ja', { granularity: 'word' }).segment('これはテストです')).length; });
		o.tzName = safe(function () { return new Intl.DateTimeFormat('en', { timeZoneName: 'long' }).format(new Date(0)); });
		o.weekInfo = safe(function () { var l = new Intl.Locale(navigator.language || 'en'); var w = l.weekInfo || (l.getWeekInfo && l.getWeekInfo()); return w ? [w.firstDay, (w.weekend || []).join(''), w.minimalDays].join(',') : null; });
		return o;
	});

	/* ---- Clock: timer resolution + micro-benchmark jitter ------------------ */
	D.register('clock', function () {
		var o = {};
		o.perfResolution = safe(function () {
			var min = Infinity, a = performance.now();
			for (var i = 0; i < 50000 && min > 0.0001; i++) { var b = performance.now(); if (b > a) { if (b - a < min) { min = b - a; } a = b; } }
			return (min === Infinity ? null : Math.round(min * 1e6) / 1e6);
		});
		o.dateResolution = safe(function () { var s = Date.now(), c = 0; while (Date.now() === s && c < 1e7) { c++; } return c; });
		o.bench = safe(function () {
			var t = performance.now(), x = 0;
			for (var i = 0; i < 200000; i++) { x += Math.sqrt(i) * Math.sin(i); }
			return Math.round((performance.now() - t) * 100) / 100 + '|' + (x > 0 ? 1 : 0);
		});
		o.perfTimeOrigin = safe(function () { return Math.round(performance.timeOrigin) % 1000; });
		return o;
	});

	/* ---- JS engine quirks: feature presence + numeric/stack behaviour ------ */
	D.register('jsEngine', function () {
		var o = {};
		o.has = bits({
			BigInt: function () { return typeof BigInt; },
			WeakRef: function () { return WeakRef; },
			Proxy: function () { return Proxy; },
			Reflect: function () { return Reflect; },
			structuredClone: function () { return structuredClone; },
			queueMicrotask: function () { return queueMicrotask; },
			requestIdleCallback: function () { return window.requestIdleCallback; },
			scheduler: function () { return window.scheduler; },
			SharedArrayBuffer: function () { return SharedArrayBuffer; },
			Atomics: function () { return Atomics; },
			FinalizationRegistry: function () { return FinalizationRegistry; },
			OffscreenCanvas: function () { return window.OffscreenCanvas; },
			BroadcastChannel: function () { return window.BroadcastChannel; },
			ReportingObserver: function () { return window.ReportingObserver; },
			Temporal: function () { return window.Temporal; }
		});
		o.float = safe(function () { return (0.1 + 0.2) + '|' + (0.1 * 0.2) + '|' + Math.pow(2, -53) + '|' + (1e21).toString(); });
		o.trig = safe(function () { return [Math.tan(1e300), Math.sinh(1), Math.atanh(0.5), Math.cbrt(27), Math.expm1(1)].join(','); });
		o.regexUnicode = has(function () { return 'a'.match(/\p{L}/u); });
		o.stackDepth = safe(function () { var d = 0; function r() { d++; r(); } try { r(); } catch (e) {} return Math.round(d / 500) * 500; });
		o.errorFormat = safe(function () { try { null.x(); } catch (e) { return e.constructor.name + ':' + String(e.message).slice(0, 40); } });
		o.sortStable = safe(function () { return [3, 1, 2, 1, 3].map(function (v, i) { return [v, i]; }).sort(function (a, b) { return a[0] - b[0]; }).map(function (p) { return p[1]; }).join(''); });
		return o;
	});

	/* ---- Storage APIs present (presence bitmap, not quota) ----------------- */
	D.register('storageApis', function () {
		var o = bits({
			localStorage: function () { return window.localStorage; },
			sessionStorage: function () { return window.sessionStorage; },
			indexedDB: function () { return window.indexedDB; },
			caches: function () { return window.caches; },
			cookieStore: function () { return window.cookieStore; },
			openDatabase: function () { return window.openDatabase; },
			FileSystemHandle: function () { return window.FileSystemHandle; },
			getDirectory: function () { return navigator.storage && navigator.storage.getDirectory; },
			persisted: function () { return navigator.storage && navigator.storage.persisted; }
		});
		return o;
	});

	/* ---- Pointer / input environment -------------------------------------- */
	D.register('inputEnv', function () {
		return {
			has: bits({
				PointerEvent: function () { return window.PointerEvent; },
				TouchEvent: function () { return window.TouchEvent; },
				vibrate: function () { return navigator.vibrate; },
				getGamepads: function () { return navigator.getGamepads; },
				ink: function () { return navigator.ink; },
				windowControlsOverlay: function () { return navigator.windowControlsOverlay; }
			}),
			maxTouchPoints: safe(function () { return navigator.maxTouchPoints; }),
			gamepads: safe(function () { var g = navigator.getGamepads ? navigator.getGamepads() : []; var ids = []; for (var i = 0; i < g.length; i++) { if (g[i]) { ids.push(g[i].id); } } return ids.join('|'); }),
			standalone: safe(function () { return window.matchMedia('(display-mode: standalone)').matches || navigator.standalone || false; })
		};
	});

	/* ---- Fine-grained text metrics (complements the installed-font list) --- */
	D.register('textMetrics', function () {
		try {
			var c = document.createElement('canvas'); var ctx = c.getContext('2d');
			if (!ctx) { return { supported: false }; }
			var fonts = ['monospace', 'sans-serif', 'serif', '"Segoe UI"', 'Arial', 'Times New Roman', '"Courier New"', 'Roboto', '"Helvetica Neue"'];
			var sample = 'mmMwWqQ@gjpy 0123456789 \u4e2d\u6587 \ud83d\ude00';
			var parts = [];
			for (var i = 0; i < fonts.length; i++) {
				ctx.font = '16px ' + fonts[i];
				var m = ctx.measureText(sample);
				parts.push([
					Math.round(m.width * 100),
					Math.round((m.actualBoundingBoxAscent || 0) * 100),
					Math.round((m.actualBoundingBoxDescent || 0) * 100),
					Math.round((m.fontBoundingBoxAscent || 0) * 100)
				].join(','));
			}
			return { hash: hash(parts.join('~')), raw: parts.join('~').slice(0, 400) };
		} catch (e) { return { supported: false }; }
	});

	/* ---- Emoji / glyph rendering support ----------------------------------- */
	D.register('emojiRender', function () {
		try {
			var c = document.createElement('canvas'); c.width = 24; c.height = 24;
			var ctx = c.getContext('2d'); if (!ctx) { return { supported: false }; }
			var emoji = ['\ud83d\ude00', '\ud83e\udd84', '\ud83c\udff3\ufe0f\u200d\ud83c\udf08', '\ud83d\udc68\u200d\ud83d\udc69\u200d\ud83d\udc67\u200d\ud83d\udc66', '\ud83e\udde0', '\ud83e\udee1'];
			var widths = [];
			ctx.font = '18px sans-serif';
			for (var i = 0; i < emoji.length; i++) { widths.push(Math.round(ctx.measureText(emoji[i]).width * 10)); }
			// draw a couple and hash the pixels for the actual rasterization
			ctx.clearRect(0, 0, 24, 24); ctx.fillText('\ud83e\udd84', 0, 18);
			var px = D.canvasBlocked ? null : safe(function () { return hash(D.plainPng ? D.plainPng(c.toDataURL()) : c.toDataURL()); });
			return { widths: widths.join(','), pixels: px };
		} catch (e) { return { supported: false }; }
	});

	/* ---- Houdini / modern CSS capabilities --------------------------------- */
	D.register('cssHoudini', function () {
		return {
			has: bits({
				registerProperty: function () { return window.CSS && CSS.registerProperty; },
				paintWorklet: function () { return window.CSS && CSS.paintWorklet; },
				Highlight: function () { return window.Highlight; },
				counterStyle: function () { return window.CSS && CSS.supports && CSS.supports('(counter-set: x)'); },
				containerQueries: function () { return window.CSS && CSS.supports && CSS.supports('(container-type: inline-size)'); },
				has_selector: function () { return window.CSS && CSS.supports && CSS.supports('selector(:has(*))'); },
				nesting: function () { return window.CSS && CSS.supports && CSS.supports('selector(&)'); },
				anchor: function () { return window.CSS && CSS.supports && CSS.supports('(anchor-name: --a)'); },
				colorMix: function () { return window.CSS && CSS.supports && CSS.supports('(color: color-mix(in srgb, red, blue))'); },
				oklch: function () { return window.CSS && CSS.supports && CSS.supports('(color: oklch(50% 0.1 180))'); }
			}),
			highlightRegistry: safe(function () { return window.CSS && CSS.highlights ? CSS.highlights.size : null; })
		};
	});

	/* ---- Scrollbar + layout metrics --------------------------------------- */
	D.register('layoutMetrics', function () {
		try {
			var d = document.createElement('div');
			d.style.cssText = 'position:absolute;top:-9999px;width:100px;height:100px;overflow:scroll;';
			document.body.appendChild(d);
			var sb = d.offsetWidth - d.clientWidth;
			document.body.removeChild(d);
			return {
				scrollbar: sb,
				bodyFontSize: safe(function () { return getComputedStyle(document.body).fontSize; }),
				rem: safe(function () { return getComputedStyle(document.documentElement).fontSize; }),
				visualViewport: safe(function () { return window.visualViewport ? [Math.round(window.visualViewport.width), Math.round(window.visualViewport.height), window.visualViewport.scale] .join(',') : null; })
			};
		} catch (e) { return { supported: false }; }
	});

	/* ---- Date / timezone transition probing -------------------------------- */
	D.register('dateDeep', function () {
		function off(ms) { try { return new Date(ms).getTimezoneOffset(); } catch (e) { return null; } }
		return {
			offsets: [off(Date.UTC(2025, 0, 1)), off(Date.UTC(2025, 6, 1)), off(Date.UTC(2000, 0, 1)), off(Date.UTC(1970, 0, 1))].join(','),
			toStringTz: safe(function () { return new Date(0).toString().replace(/^[^(]*/, ''); }),
			parseQuirk: safe(function () { return [Date.parse('2025-01-01'), Date.parse('01/01/2025'), Date.parse('2025-13-01'), Date.parse('Jan 1 2025')].join(','); }),
			utcString: safe(function () { return new Date(0).toUTCString(); })
		};
	});

	/* ---- WebGL shader precision + extension fingerprint (webgl2) ----------- */
	D.register('webglPrecision', function () {
		try {
			if (D.webglBlocked) { return { supported: false }; }
			var c = document.createElement('canvas');
			var gl = c.getContext('webgl2') || c.getContext('webgl') || c.getContext('experimental-webgl');
			if (!gl) { return { supported: false }; }
			function prec(shader, p) { try { var r = gl.getShaderPrecisionFormat(shader, p); return r ? [r.rangeMin, r.rangeMax, r.precision].join(',') : ''; } catch (e) { return ''; } }
			var VS = gl.VERTEX_SHADER, FS = gl.FRAGMENT_SHADER;
			var out = {
				vHighFloat: prec(VS, gl.HIGH_FLOAT), vMedFloat: prec(VS, gl.MEDIUM_FLOAT), vHighInt: prec(VS, gl.HIGH_INT),
				fHighFloat: prec(FS, gl.HIGH_FLOAT), fMedFloat: prec(FS, gl.MEDIUM_FLOAT), fHighInt: prec(FS, gl.HIGH_INT),
				exts: safe(function () { var e = gl.getSupportedExtensions() || []; return hash(e.slice().sort().join(',')); }),
				extCount: safe(function () { return (gl.getSupportedExtensions() || []).length; })
			};
			return out;
		} catch (e) { return { supported: false }; }
	});

	/* ---- Permissions matrix: removed -------------------------------------- *
	 * Previously queried geolocation/camera/microphone/etc. permission states.
	 * That reads as the site asking for device access and wards visitors off, so
	 * it is disabled. */

	/* ---- speechSynthesis richer voice detail (names + langs hash) ----------- */
	D.register('speechDetail', function () {
		return new Promise(function (resolve) {
			try {
				if (!window.speechSynthesis) { return resolve({ supported: false }); }
				var done = false;
				var grab = function () {
					if (done) { return; } var v = speechSynthesis.getVoices() || [];
					if (!v.length) { return; } done = true;
					var langs = {}; v.forEach(function (x) { langs[x.lang] = 1; });
					resolve({ count: v.length, langs: Object.keys(langs).sort().join(','), hash: hash(v.map(function (x) { return x.name + '|' + x.lang + '|' + (x.localService ? 1 : 0) + '|' + (x.default ? 1 : 0); }).join('~')) });
				};
				grab();
				if (!done) { if (speechSynthesis.addEventListener) { speechSynthesis.addEventListener('voiceschanged', grab); } setTimeout(function () { if (!done) { done = true; resolve({ supported: true, count: 0 }); } }, 1200); }
			} catch (e) { resolve({ supported: false }); }
		});
	});

	/* ---- Intl.supportedValuesOf: the installed ICU/CLDR data ---------------- *
	 * The set and ordering of supported time zones, calendars, collations,
	 * numbering systems, currencies and units is a strong, OS/runtime-version
	 * signal (which ICU/CLDR build shipped with the OS/browser). A pure read of a
	 * standard API -- no probe, no prompt. */
	D.register('intlSupported', function () {
		var o = {};
		if (!(window.Intl && typeof Intl.supportedValuesOf === 'function')) { return { supported: false }; }
		['calendar', 'collation', 'currency', 'numberingSystem', 'timeZone', 'unit'].forEach(function (k) {
			try {
				var v = Intl.supportedValuesOf(k) || [];
				o[k + 'Count'] = v.length;
				o[k + 'Hash'] = hash(v.join(','));
			} catch (e) { o[k + 'Count'] = -1; }
		});
		return o;
	});

	/* ---- Timer resolution --------------------------------------------------- *
	 * Stock Firefox rounds performance.now() to 1 ms. Fingerprint resistance (Tor Browser,
	 * LibreWolf) rounds it to 16.7 ms or more, so no tick at all in a short loop also counts. */
	D.register('timerResolution', function () {
		var o = {};
		try {
			var min = Infinity, prev = performance.now(), n = 0, t;
			for (var i = 0; i < 1000000 && n < 10; i++) {
				t = performance.now();
				if (t > prev) { var d = t - prev; if (d < min) { min = d; } prev = t; n++; }
			}
			o.performanceNow = (min === Infinity) ? null : Math.round(min * 1e6) / 1e6; // ms, up to ns
			// Date resolution (ms) for comparison with the high-res clock.
			var dmin = Infinity, dp = Date.now(), dc, m = 0;
			for (var j = 0; j < 500000 && m < 5; j++) { dc = Date.now(); if (dc > dp) { if (dc - dp < dmin) { dmin = dc - dp; } dp = dc; m++; } }
			o.dateNow = (dmin === Infinity) ? null : dmin;
			o.coarse = (o.performanceNow === null || o.performanceNow >= 10);
			if (o.coarse && D.note) { D.note('rounds its clock'); }
		} catch (e) { return { supported: false }; }
		return o;
	});

	/* ---- The system's own look: menu fonts, form controls, theme colours ---- *
	 * Read inside a shadow root, so the board's stylesheet cannot change them. They come from
	 * the desktop (GTK, KDE, Windows, macOS) and stay the same when canvas reads are randomised. */
	D.register('systemLook', function () {
		var host = document.createElement('div');
		try {
			if (!host.attachShadow) { return { supported: false }; }
			host.style.cssText = 'position:absolute;left:-9999px;top:0;width:600px;visibility:hidden';
			var root = host.attachShadow({ mode: 'closed' }), box = document.createElement('div');
			box.style.cssText = 'all:initial;display:block';
			root.appendChild(box);
			(document.body || document.documentElement).appendChild(host);
			var out = {}, i, el, cs, fonts = [], colors = [], sizes = [];
			el = document.createElement('span'); el.textContent = 'x'; box.appendChild(el);
			['caption', 'icon', 'menu', 'message-box', 'small-caption', 'status-bar'].forEach(function (f) {
				el.style.font = f; cs = getComputedStyle(el);
				fonts.push([cs.fontFamily, cs.fontSize, cs.fontWeight].join(' '));
			});
			el.style.font = '';
			['AccentColor', 'AccentColorText', 'ButtonFace', 'ButtonBorder', 'ButtonText', 'Canvas', 'CanvasText', 'Field', 'FieldText',
				'GrayText', 'Highlight', 'HighlightText', 'LinkText', 'Mark', 'SelectedItem', 'VisitedText'].forEach(function (c) {
				el.style.color = 'rgb(1, 2, 3)'; el.style.color = c; colors.push(getComputedStyle(el).color);
			});
			[['input', 'text'], ['input', 'checkbox'], ['input', 'radio'], ['input', 'range'], ['input', 'date'], ['input', 'file'],
				['button'], ['select'], ['textarea'], ['progress'], ['meter']].forEach(function (c) {
				var e = document.createElement(c[0]); if (c[1]) { e.type = c[1]; } if (c[0] === 'button') { e.textContent = 'Reply'; }
				box.appendChild(e); var r = e.getBoundingClientRect();
				sizes.push(Math.round(r.width) + 'x' + Math.round(r.height)); // whole pixels: page zoom moves the decimals
			});
			out.fonts = fonts.join('|'); out.colors = colors.join('|'); out.controls = sizes.join('|');
			return out;
		} catch (e) { return { supported: false }; }
		finally { if (host.parentNode) { host.parentNode.removeChild(host); } }
	});

	/* ---- Text widths measured in the page instead of on a canvas ------------ *
	 * Depends on the installed fonts, their versions and the text renderer. */
	D.register('glyphs', function () {
		var host = document.createElement('div');
		try {
			if (!host.attachShadow) { return { supported: false }; }
			host.style.cssText = 'position:absolute;left:-9999px;top:0;visibility:hidden';
			var root = host.attachShadow({ mode: 'closed' }), out = [];
			(document.body || document.documentElement).appendChild(host);
			var texts = ['\ud83e\udd84\ud83d\udc68\u200d\ud83d\udc69\u200d\ud83d\udc67\ud83c\udff3\ufe0f', '\u4e2d\u6587\u3042\ud55c\uae00', '\u0627\u0644\u0639\u0631\u0628\u064a\u0629',
				'\u0939\u093f\u0928\u094d\u0926\u0940', '\u0e44\u0e17\u0e22', '\u05e2\u05d1\u05e8\u05d9\u05ea', '\u1200\u1218', '\u2654\u26a1\u2192\u221e\u222e', '\ud835\udd38\ud835\udcd0', 'AVA fi WAVE 0O1l'];
			var made = texts.map(function (t) {
				var e = document.createElement('span'); e.style.cssText = 'all:initial;position:absolute;white-space:nowrap;font:40px sans-serif'; e.textContent = t; root.appendChild(e); return e;
			});
			made.forEach(function (e) { var r = e.getBoundingClientRect(); out.push(Math.round(r.width) + 'x' + Math.round(r.height)); });
			return { sizes: out.join('|') };
		} catch (e) { return { supported: false }; }
		finally { if (host.parentNode) { host.parentNode.removeChild(host); } }
	});

	/* ---- Fonts that come with other software, not with the system ----------- *
	 * Kept apart from the core font list, which is part of the stable id. */
	D.register('addedFonts', function () {
		var host = document.createElement('div');
		try {
			if (!host.attachShadow) { return { supported: false }; }
			var list = ['Aptos', 'Agency FB', 'Algerian', 'Bauhaus 93', 'Bodoni MT', 'Book Antiqua', 'Bookman Old Style', 'Century Gothic', 'Century Schoolbook', 'Garamond', 'Haettenschweiler',
				'MS Reference Sans Serif', 'Monotype Corsiva', 'Rockwell', 'Tw Cen MT', 'Wingdings 2', 'Adobe Garamond Pro', 'Minion Pro', 'Myriad Pro', 'Source Sans Pro', 'Source Code Pro',
				'Acumin Pro', 'Cascadia Code', 'Cascadia Mono', 'Fira Code', 'Fira Sans', 'Hack', 'Inconsolata', 'Iosevka', 'JetBrains Mono', 'Victor Mono', 'IBM Plex Sans', 'IBM Plex Mono',
				'Inter', 'Lato', 'Montserrat', 'Open Sans', 'Oswald', 'Poppins', 'Raleway', 'Adwaita Sans', 'Bitstream Vera Sans', 'Carlito', 'Caladea', 'Comic Neue', 'EB Garamond', 'Gentium',
				'Linux Libertine O', 'Libertinus Serif', 'Nimbus Sans', 'Noto Sans CJK JP', 'Noto Serif', 'Noto Sans Mono', 'Oxygen', 'Quicksand', 'Sarasa Gothic J', 'Source Han Sans', 'Symbola',
				'Terminus', 'Twemoji Mozilla', 'URW Gothic', 'WenQuanYi Micro Hei', 'WenQuanYi Zen Hei', 'IPAexGothic', 'Meiryo', 'MS Mincho', 'NanumGothic', 'Yu Mincho', 'KaiTi', 'FangSong',
				'Unifont', 'Dina', 'Proggy', 'OpenSymbol', 'Marlett', 'Lucida Bright', 'SF Pro Text', 'SF Mono', 'New York', 'PingFang SC', 'Hiragino Sans', 'Apple SD Gothic Neo'];
			host.style.cssText = 'position:absolute;left:-9999px;top:0;visibility:hidden';
			var root = host.attachShadow({ mode: 'closed' }), bases = ['monospace', 'serif'], cells = [];
			var cell = function (family) { var e = document.createElement('span'); e.style.cssText = 'all:initial;position:absolute;white-space:nowrap;font-size:60px'; e.style.fontFamily = family; e.textContent = 'mmmWlli10@'; root.appendChild(e); return e; };
			var base = bases.map(cell);
			list.forEach(function (f) { cells.push(bases.map(function (b) { return cell('"' + f + '",' + b); })); });
			(document.body || document.documentElement).appendChild(host); // laid out once for all of them
			var w = base.map(function (e) { return e.offsetWidth; });
			var found = list.filter(function (f, i) { return cells[i][0].offsetWidth !== w[0] || cells[i][1].offsetWidth !== w[1]; });
			return { installed: found.join(','), count: found.length };
		} catch (e) { return { supported: false }; }
		finally { if (host.parentNode) { host.parentNode.removeChild(host); } }
	});
})();
