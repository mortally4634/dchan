/*
 * Detegrity  --  DTEG: Device Tracking & Entropy Gathering  (js/dteg/)
 * -------------------------------------------------------------------
 * dteg-collect.js is the core of Detegrity: it defines the shared window.DTEG
 * namespace (helpers + a collector registry), gathers the passive
 * device/browser signals (canvas, WebGL, audio, fonts, screen, hardware,
 * timezone, maths/engine quirks, CSS/media, a best-effort incognito check,
 * etc.), detects spoofing tells ("lies") to derive a trust score, hashes the
 * signals into stable identifiers, and posts the raw values to /fp.php so staff
 * can read them un-hashed in the mod panel.
 *
 * The other DTEG files register extra collectors onto window.DTEG and are loaded
 * after this one:
 *   dteg-detect.js    headless/automation battery, CPU benchmark, WebGPU,
 *                     window/navigator property dump, best-effort extension
 *                     detection.
 *   dteg-behavior.js  input cadence (keystroke/mouse TIMING only - never which
 *                     keys are pressed or any field value), for bot detection.
 *
 * This core stays silent and passive (no permission prompts / indicators); the
 * detect module adds only short, same-origin-ish extension-resource loads
 * documented in that file.
 *
 * Runs on every public page load. A `stable` hash is stored in the `imgboard_fp`
 * cookie so post.php can stamp it on each post; the full payload is sent to
 * /fp.php once per session (sessionStorage-guarded), with one later refresh so
 * accumulated behaviour is included.
 *
 * Every probe is wrapped so a single failure never aborts the collection.
 */
(function () {
	'use strict';

	if (window.__imgboardFP) { return; }
	window.__imgboardFP = true;

	/* ---- tiny helpers ---------------------------------------------- */

	// cyrb53: fast 53-bit string hash. Two seeds are concatenated to make a
	// 16-hex-char id (no crypto needed; this is an identifier, not a secret).
	function cyrb53(str, seed) {
		var h1 = 0xdeadbeef ^ seed, h2 = 0x41c6ce57 ^ seed;
		for (var i = 0, ch; i < str.length; i++) {
			ch = str.charCodeAt(i);
			h1 = Math.imul(h1 ^ ch, 2654435761);
			h2 = Math.imul(h2 ^ ch, 1597334677);
		}
		h1 = Math.imul(h1 ^ (h1 >>> 16), 2246822507) ^ Math.imul(h2 ^ (h2 >>> 13), 3266489909);
		h2 = Math.imul(h2 ^ (h2 >>> 16), 2246822507) ^ Math.imul(h1 ^ (h1 >>> 13), 3266489909);
		return (h2 >>> 0).toString(16).padStart(8, '0') + (h1 >>> 0).toString(16).padStart(8, '0');
	}
	function hash(v) {
		var s = (typeof v === 'string') ? v : JSON.stringify(v);
		return cyrb53(s, 0);
	}
	function shortHash(v) { return hash(v).slice(0, 8); }

	// Firefox adds a "deBG" chunk with a random value, new at every start, to each PNG a page
	// reads back. The picture itself is not touched, so leave the chunk out when comparing.
	// inc/mod/dteg-insight.php does the same: keep them alike.
	function plainPng(url) {
		var head = 'data:image/png;base64,';
		if (String(url).slice(0, head.length) !== head) { return url; }
		var b = atob(url.slice(head.length)), at = b.lastIndexOf('deBG') - 4;
		if (at < 8) { return url; }
		var end = at + 12 + b.charCodeAt(at + 2) * 256 + b.charCodeAt(at + 3);
		return end + 12 === b.length ? head + btoa(b.slice(0, at) + b.slice(end)) : url; // only IEND may follow
	}

	// Run a probe safely; record the raw value or an error marker.
	function probe(obj, key, fn) {
		try {
			var r = fn();
			if (r && typeof r.then === 'function') { return r; } // promise
			obj[key] = r;
		} catch (e) {
			obj[key] = '✕ ' + (e && e.message ? e.message : 'err');
		}
		return null;
	}

	var LIES = [];
	function lie(msg) { if (LIES.indexOf(msg) === -1) { LIES.push(msg); } }

	// Privacy protection (randomised canvas, clamped clock...) is shown to staff as a label.
	// It never lowers trust: only contradictions and forged data do.
	var NOTES = [];
	function note(msg) { if (NOTES.indexOf(msg) === -1) { NOTES.push(msg); } }

	// Per-tell penalty, so the trust score is specific (e.g. 54/100) instead of only
	// ever landing on multiples of 20. The tells are free-text, so weight by keyword:
	// outright automation + spoof contradictions hurt most,
	// anything unclassified gets a middling default. trust = clamp(0,100, 100 - Σ).
	function lieWeight(msg) {
		var m = String(msg).toLowerCase();
		if (/webdriver|automation|headless|phantom|selenium|puppeteer|\.toString (patched|throws)|getter patched/.test(m)) { return 26; }
		if (/contradict|implausible|zero screen|zero viewport|but platform=|but no touch/.test(m)) { return 22; }
		if (/spoof|lie|mismatch|inconsistent/.test(m)) { return 18; }
		return 11;
	}
	function trustScore() {
		var sum = 0;
		for (var i = 0; i < LIES.length; i++) { sum += lieWeight(LIES[i]); }
		return Math.max(0, Math.min(100, 100 - sum));
	}

	/* ---- native-integrity (lie) checks ----------------------------- */

	function isNative(fn) {
		try {
			return /\{\s*\[native code\]\s*\}/.test(Function.prototype.toString.call(fn));
		} catch (e) { return false; }
	}
	function checkToStringTampered() {
		// If Function.prototype.toString itself is patched, lie-detection via
		// isNative() can't be trusted -- a classic anti-fingerprint tell.
		try {
			if (!/\{\s*\[native code\]\s*\}/.test(Function.prototype.toString.call(Function.prototype.toString))) {
				lie('Function.toString patched');
			}
		} catch (e) { lie('Function.toString throws'); }
	}

	/* ---- shared DTEG namespace (used by the other dteg-*.js files) -- */

	var EXTRA = [];
	window.DTEG = {
		hash: hash,
		shortHash: shortHash,
		plainPng: plainPng,
		probe: probe,
		lie: lie,
		note: note,
		isNative: isNative,
		// register(name, fn): fn runs during collection; may return an object or a Promise of one.
		register: function (name, fn) { EXTRA.push({ name: name, fn: fn }); },
		// setBehavior(fn): fn returns the current behaviour snapshot at send time.
		setBehavior: function (fn) { window.DTEG._behavior = fn; }
	};
	// Detegrity is the product name; window.DTEG stays the programmatic handle.
	window.Detegrity = window.DTEG;

	/* ---- individual signal groups ---------------------------------- */

	function navSignals() {
		var o = {};
		var n = navigator;
		probe(o, 'userAgent', function () { return n.userAgent; });
		probe(o, 'appVersion', function () { return n.appVersion; });
		probe(o, 'platform', function () { return n.platform; });
		probe(o, 'vendor', function () { return n.vendor; });
		probe(o, 'vendorSub', function () { return n.vendorSub; });
		probe(o, 'product', function () { return n.product; });
		probe(o, 'productSub', function () { return n.productSub; });
		probe(o, 'oscpu', function () { return n.oscpu; });
		probe(o, 'language', function () { return n.language; });
		probe(o, 'languages', function () { return (n.languages || []).join(','); });
		probe(o, 'hardwareConcurrency', function () { return n.hardwareConcurrency; });
		probe(o, 'deviceMemory', function () { return n.deviceMemory; });
		probe(o, 'maxTouchPoints', function () { return n.maxTouchPoints; });
		probe(o, 'cookieEnabled', function () { return n.cookieEnabled; });
		probe(o, 'doNotTrack', function () { return n.doNotTrack; });
		probe(o, 'globalPrivacyControl', function () { return n.globalPrivacyControl; });
		probe(o, 'pdfViewerEnabled', function () { return n.pdfViewerEnabled; });
		probe(o, 'webdriver', function () { return n.webdriver; });
		probe(o, 'buildID', function () { return n.buildID; });
		probe(o, 'onLine', function () { return n.onLine; });
		if (o.webdriver === true) { lie('navigator.webdriver = true (automation)'); }
		// UA / platform coherence
		try {
			var ua = (n.userAgent || '').toLowerCase(), pf = (n.platform || '').toLowerCase();
			if (pf) {
				if (ua.indexOf('windows') > -1 && pf.indexOf('win') === -1) { lie('UA=Windows but platform=' + n.platform); }
				if (ua.indexOf('mac os') > -1 && pf.indexOf('mac') === -1 && pf.indexOf('iphone') === -1 && pf.indexOf('ipad') === -1) { lie('UA=Mac but platform=' + n.platform); }
				if (ua.indexOf('linux') > -1 && ua.indexOf('android') === -1 && pf.indexOf('linux') === -1) { lie('UA=Linux but platform=' + n.platform); }
				if (ua.indexOf('android') > -1 && pf.indexOf('linux') === -1 && pf.indexOf('android') === -1 && pf.indexOf('arm') === -1) { lie('UA=Android but platform=' + n.platform); }
			}
			var touch = (n.maxTouchPoints || 0) > 0;
			if (ua.indexOf('mobile') > -1 && !touch) { lie('UA=Mobile but no touch points'); }
		} catch (e) {}
		return o;
	}

	function uaDataSignals() {
		// Synchronous: only the low-entropy client hints the browser already exposes
		// (brands, mobile, platform). Deliberately NOT getHighEntropyValues():
		// that is the one client-hints call shaped like a request for extra
		// detail, so we skip it to stay as quiet as possible.
		try {
			var d = navigator.userAgentData;
			if (!d) { return null; }
			var brands = [];
			try { brands = (d.brands || []).map(function (b) { return b.brand + ';' + b.version; }); } catch (e) {}
			return { mobile: d.mobile, platform: d.platform, brands: brands.join(',') };
		} catch (e) { return null; }
	}

	function screenSignals() {
		var o = {}, s = screen;
		probe(o, 'width', function () { return s.width; });
		probe(o, 'height', function () { return s.height; });
		probe(o, 'availWidth', function () { return s.availWidth; });
		probe(o, 'availHeight', function () { return s.availHeight; });
		probe(o, 'colorDepth', function () { return s.colorDepth; });
		probe(o, 'pixelDepth', function () { return s.pixelDepth; });
		probe(o, 'devicePixelRatio', function () { return window.devicePixelRatio; });
		probe(o, 'orientation', function () { return s.orientation && s.orientation.type; });
		probe(o, 'innerWidth', function () { return window.innerWidth; });
		probe(o, 'innerHeight', function () { return window.innerHeight; });
		probe(o, 'outerWidth', function () { return window.outerWidth; });
		probe(o, 'outerHeight', function () { return window.outerHeight; });
		probe(o, 'screenX', function () { return window.screenX; });
		probe(o, 'screenY', function () { return window.screenY; });
		try {
			// a pixel or two is rounding on scaled displays
			if (s.availWidth > s.width + 2 || s.availHeight > s.height + 2) { lie('screen.avail > screen size'); }
		} catch (e) {}
		return o;
	}

	function localeSignals() {
		var o = {};
		probe(o, 'timezone', function () { return Intl.DateTimeFormat().resolvedOptions().timeZone; });
		probe(o, 'timezoneOffset', function () { return new Date().getTimezoneOffset(); });
		probe(o, 'dateFormat', function () { return Intl.DateTimeFormat().resolvedOptions().locale; });
		probe(o, 'numberFormat', function () { return new Intl.NumberFormat().resolvedOptions().locale; });
		probe(o, 'collator', function () { return new Intl.Collator().resolvedOptions().locale; });
		probe(o, 'calendar', function () { return Intl.DateTimeFormat().resolvedOptions().calendar; });
		probe(o, 'numberingSystem', function () { return Intl.DateTimeFormat().resolvedOptions().numberingSystem; });
		probe(o, 'sampleDate', function () { return new Date(0).toLocaleString(); });
		probe(o, 'sampleNumber', function () { return (1234567.89).toLocaleString(); });
		probe(o, 'currency', function () { return new Intl.NumberFormat(undefined, { style: 'currency', currency: 'USD' }).format(1); });
		// timezone vs reported locale is a loose coherence hint only.
		return o;
	}

	function mathSignals() {
		// Engine-specific rounding in transcendental functions.
		var o = {}, fns = {
			acos: [0.123], acosh: [1e308], asin: [0.123], asinh: [1e300], atan: [0.5],
			atanh: [0.5], cbrt: [100], cos: [1e13], cosh: [500], exp: [1], expm1: [1],
			log: [1e100], log1p: [10], sin: [1e13], sinh: [500], tan: [-1e300],
			tanh: [0.123], pow: [Math.PI, -100]
		};
		for (var k in fns) {
			if (fns.hasOwnProperty(k)) {
				(function (name, args) {
					probe(o, name, function () { return Math.round(Math[name].apply(Math, args) * 1e15) / 1e15; });
				})(k, fns[k]);
			}
		}
		return o;
	}

	function errorSignals() {
		// Error message / stack formatting differs across engines.
		var o = {};
		probe(o, 'evalLength', function () { return eval.toString().length; });
		probe(o, 'typeError', function () {
			try { null(); } catch (e) { return e.message; }
			return '';
		});
		probe(o, 'stackStyle', function () {
			try { throw new Error('x'); } catch (e) {
				return (e.stack || '').split('\n').length > 1 ? 'multiline' : 'single';
			}
		});
		return o;
	}

	// Firefox with fingerprint resistance (Tor Browser, LibreWolf) answers canvas reads with random
	// noise and shows the visitor a canvas icon in the address bar, so reading tells us nothing and
	// alarms them. It also rounds the clock to 16.7 ms or more, which shows without touching a canvas.
	var canvasBlocked = (function () {
		try {
			if (!/firefox\//i.test(navigator.userAgent)) { return false; }
			var next = function (t) { for (var i = 0; i < 1000000; i++) { var n = performance.now(); if (n > t) { return n; } } return Infinity; };
			var edge = next(performance.now());
			return next(edge) - edge >= 10 || edge === Infinity;
		} catch (e) { return false; }
	})();

	// LibreWolf shows an icon for WebGL even with that resistance switched off. It says it is
	// Firefox, but lacks the serial-port and speech features Firefox has had since 151 and 162.
	var webglBlocked = canvasBlocked || (function () {
		var m = /firefox\/(\d+)/i.exec(navigator.userAgent);
		return !!m && +m[1] >= 151 && window.isSecureContext === true && !/android|mobile/i.test(navigator.userAgent) &&
			!('serial' in navigator) && (+m[1] < 162 || !('SpeechRecognition' in window));
	})();

	window.DTEG.canvasBlocked = canvasBlocked; // for the other dteg-*.js files
	window.DTEG.webglBlocked = webglBlocked;

	// Stands in for the canvas hash of those browsers: random like the noise was, so two of them
	// never look like the same device, but the same for the whole tab session.
	function sessionRandom() {
		var key = 'imgboard_fp_cv', v = '';
		try { v = sessionStorage.getItem(key) || ''; } catch (e) {}
		if (!/^[a-f0-9]{8}$/.test(v)) {
			v = shortHash(Math.random() + ':' + Date.now() + ':' + Math.random());
			try { sessionStorage.setItem(key, v); } catch (e) {}
		}
		return v;
	}

	function canvas2dSignals() {
		var o = {};
		if (canvasBlocked) {
			note('randomises canvas reads');
			return { hash: sessionRandom(), noise: true, skipped: true };
		}
		// The deterministic rendering, factored out so a second, independent canvas
		// can be drawn identically. Two canvases drawn with identical operations produce
		// byte-identical output on any genuine browser (this is what makes canvas
		// fingerprints stable across page loads); a difference means an anti-fingerprint
		// extension is injecting per-canvas noise.
		function draw(ctx) {
			ctx.textBaseline = 'alphabetic';
			ctx.fillStyle = '#f60'; ctx.fillRect(100, 5, 80, 40);
			ctx.fillStyle = '#069'; ctx.font = '13px "Arial"';
			ctx.fillText('example.com 🐕⚓ «αΩ»', 2, 20);
			ctx.fillStyle = 'rgba(102,204,0,0.65)'; ctx.font = '17px "Times New Roman"';
			ctx.fillText('Cwm fjordbank glyphs vext', 4, 42);
			ctx.globalCompositeOperation = 'multiply';
			ctx.fillStyle = 'rgb(255,0,255)'; ctx.beginPath();
			ctx.arc(50, 30, 25, 0, Math.PI * 2, true); ctx.closePath(); ctx.fill();
			ctx.globalCompositeOperation = 'source-over';
		}
		try {
			var c = document.createElement('canvas');
			c.width = 300; c.height = 60;
			var ctx = c.getContext('2d');
			draw(ctx);
			var data = c.toDataURL();
			o.hash = shortHash(data);
			o.data = data; // the rendering itself, not only its hash
			var plain = plainPng(data);
			if (plain !== data) { o.image = shortHash(plain); } // what stays the same; `hash` is part of the stable id
			o.winding = (typeof ctx.isPointInPath === 'function');
			// Noise detection -- two independent tells of a randomising canvas:
			//   per-read:   two reads of the SAME canvas differ.
			//   per-canvas: a second canvas drawn identically differs.
			var first = c.toDataURL(), second = c.toDataURL();
			if (first !== second) { o.noise = true; }
			var c2 = document.createElement('canvas'); c2.width = 300; c2.height = 60;
			var x2 = c2.getContext('2d');
			if (x2) {
				draw(x2);
				if (shortHash(c2.toDataURL()) !== o.hash) { o.noise = true; }
			}
			// Noise seeded per session repeats within a page, so also read back solid tiles
			// whose exact pixels are known.
			var k = document.createElement('canvas'); k.width = 64; k.height = 64;
			var kx = k.getContext('2d'), tiles = [[255, 102, 0], [0, 102, 153], [40, 200, 90], [120, 30, 210]];
			for (var t = 0; t < 16; t++) {
				kx.fillStyle = 'rgb(' + tiles[(t + (t >> 2)) % 4].join(',') + ')';
				kx.fillRect((t % 4) * 16, (t >> 2) * 16, 16, 16);
			}
			var px = kx.getImageData(0, 0, 64, 64).data;
			for (var i = 0; i < px.length && !o.noise; i += 4) {
				var cell = ((i / 4) % 64 >> 4) + (((i / 4 / 64) | 0) >> 4) * 4, want = tiles[(cell + (cell >> 2)) % 4];
				if (px[i] !== want[0] || px[i + 1] !== want[1] || px[i + 2] !== want[2] || px[i + 3] !== 255) { o.noise = true; }
			}
			if (o.noise) { note('randomises canvas reads'); }
		} catch (e) { o.error = String(e && e.message); }
		return o;
	}

	function webglSignals(which) {
		var o = {};
		if (webglBlocked) { return { unsupported: true }; } // LibreWolf shows an icon for WebGL
		try {
			var c = document.createElement('canvas');
			var gl = c.getContext(which) || c.getContext('experimental-' + which);
			if (!gl) { return { unsupported: true }; }
			o.version = gl.getParameter(gl.VERSION);
			o.shadingLanguage = gl.getParameter(gl.SHADING_LANGUAGE_VERSION);
			o.vendor = gl.getParameter(gl.VENDOR);
			o.renderer = gl.getParameter(gl.RENDERER);
			var dbg = gl.getExtension('WEBGL_debug_renderer_info');
			if (dbg) {
				o.unmaskedVendor = gl.getParameter(dbg.UNMASKED_VENDOR_WEBGL);
				o.unmaskedRenderer = gl.getParameter(dbg.UNMASKED_RENDERER_WEBGL);
			}
			o.maxTextureSize = gl.getParameter(gl.MAX_TEXTURE_SIZE);
			o.maxViewport = (function () { try { return Array.prototype.join.call(gl.getParameter(gl.MAX_VIEWPORT_DIMS), 'x'); } catch (e) { return ''; } })();
			o.maxRenderbuffer = gl.getParameter(gl.MAX_RENDERBUFFER_SIZE);
			o.maxVertexAttribs = gl.getParameter(gl.MAX_VERTEX_ATTRIBS);
			o.aliasedLineWidth = (function () { try { return Array.prototype.join.call(gl.getParameter(gl.ALIASED_LINE_WIDTH_RANGE), ','); } catch (e) { return ''; } })();
			try { o.extensions = (gl.getSupportedExtensions() || []).join(','); } catch (e) {}
			// precision formats
			try {
				var p = gl.getShaderPrecisionFormat(gl.FRAGMENT_SHADER, gl.HIGH_FLOAT);
				o.fragHighFloat = p ? (p.precision + ',' + p.rangeMin + ',' + p.rangeMax) : '';
			} catch (e) {}
			// render a triangle and hash the pixels
			try {
				var buf = new Uint8Array(4);
				gl.clearColor(0.2, 0.4, 0.6, 1); gl.clear(gl.COLOR_BUFFER_BIT);
				gl.readPixels(0, 0, 1, 1, gl.RGBA, gl.UNSIGNED_BYTE, buf);
				o.pixelHash = shortHash(Array.prototype.join.call(buf, ','));
			} catch (e) {}
		} catch (e) { o.error = String(e && e.message); }
		return o;
	}

	// Renders a constant 0.5. Any other sample means the browser alters audio reads.
	function audioNoise(OAC) {
		return new Promise(function (resolve) {
			try {
				var ctx = new OAC(1, 256, 44100), src = ctx.createConstantSource(), done = false;
				src.offset.value = 0.5; src.connect(ctx.destination); src.start(0);
				ctx.oncomplete = function (ev) {
					if (done) { return; } done = true;
					var b = ev.renderedBuffer.getChannelData(0), bad = false;
					for (var i = 0; i < b.length; i++) { if (b[i] !== 0.5) { bad = true; break; } }
					resolve(bad);
				};
				ctx.startRendering();
				setTimeout(function () { if (!done) { done = true; resolve(false); } }, 700);
			} catch (e) { resolve(false); }
		});
	}

	function audioSignals() {
		// OfflineAudioContext render sum -- stable per audio stack.
		return new Promise(function (resolve) {
			var o = {};
			try {
				var OAC = window.OfflineAudioContext || window.webkitOfflineAudioContext;
				if (!OAC) { return resolve({ unsupported: true }); }
				var ctx = new OAC(1, 44100, 44100);
				var osc = ctx.createOscillator();
				osc.type = 'triangle'; osc.frequency.value = 10000;
				var comp = ctx.createDynamicsCompressor();
				try {
					comp.threshold.value = -50; comp.knee.value = 40; comp.ratio.value = 12;
					comp.attack.value = 0; comp.release.value = 0.25;
				} catch (e) {}
				osc.connect(comp); comp.connect(ctx.destination);
				osc.start(0);
				ctx.startRendering();
				var done = false;
				ctx.oncomplete = function (ev) {
					if (done) { return; } done = true;
					try {
						var buf = ev.renderedBuffer.getChannelData(0);
						var sum = 0;
						for (var i = 4500; i < 5000; i++) { sum += Math.abs(buf[i]); }
						o.sum = sum.toString();
						o.hash = shortHash(o.sum);
						try { o.sampleRate = ctx.sampleRate; } catch (e) {}
					} catch (e) { o.error = String(e && e.message); }
					audioNoise(OAC).then(function (bad) {
						if (bad) { o.noise = true; note('randomises audio reads'); }
						resolve(o);
					});
				};
				setTimeout(function () { if (!done) { done = true; resolve({ timeout: true }); } }, 1500);
			} catch (e) { resolve({ error: String(e && e.message) }); }
		});
	}

	function fontSignals() {
		var o = {};
		try {
			var baseFonts = ['monospace', 'sans-serif', 'serif'];
			var testString = 'mmmmmmmmmmlli-WWW-éçà';
			var testSize = '72px';
			var list = [
				'Arial', 'Arial Black', 'Arial Narrow', 'Arial Rounded MT Bold', 'Bahnschrift',
				'Calibri', 'Cambria', 'Candara', 'Comic Sans MS', 'Consolas', 'Constantia',
				'Corbel', 'Courier New', 'Ebrima', 'Franklin Gothic Medium', 'Gabriola',
				'Gadugi', 'Georgia', 'Impact', 'Ink Free', 'Javanese Text', 'Leelawadee UI',
				'Lucida Console', 'Lucida Sans Unicode', 'MS Gothic', 'MS PGothic', 'MV Boli',
				'Malgun Gothic', 'Marlett', 'Microsoft Himalaya', 'Microsoft JhengHei',
				'Microsoft New Tai Lue', 'Microsoft PhagsPa', 'Microsoft Sans Serif',
				'Microsoft Tai Le', 'Microsoft YaHei', 'Microsoft Yi Baiti', 'MingLiU-ExtB',
				'Mongolian Baiti', 'Myanmar Text', 'Nirmala UI', 'Palatino Linotype',
				'Segoe Print', 'Segoe Script', 'Segoe UI', 'Segoe UI Emoji', 'Segoe UI Symbol',
				'SimSun', 'Sitka', 'Sylfaen', 'Symbol', 'Tahoma', 'Times New Roman',
				'Trebuchet MS', 'Verdana', 'Webdings', 'Wingdings', 'Yu Gothic',
				// macOS / Linux common
				'American Typewriter', 'Andale Mono', 'Apple Chancery', 'Apple Color Emoji',
				'AppleGothic', 'Avenir', 'Avenir Next', 'Baskerville', 'Big Caslon',
				'Chalkboard', 'Cochin', 'Copperplate', 'Didot', 'Futura', 'Geneva',
				'Gill Sans', 'Helvetica', 'Helvetica Neue', 'Hoefler Text', 'Lucida Grande',
				'Menlo', 'Monaco', 'Optima', 'Papyrus', 'San Francisco', 'Skia',
				'DejaVu Sans', 'DejaVu Serif', 'Liberation Sans', 'Liberation Serif',
				'Ubuntu', 'Cantarell', 'Droid Sans', 'Noto Sans', 'Noto Color Emoji',
				'Roboto', 'FreeSans', 'FreeSerif'
			];
			var span = document.createElement('span');
			span.style.position = 'absolute'; span.style.left = '-9999px';
			span.style.fontSize = testSize; span.style.lineHeight = 'normal';
			span.textContent = testString;
			var baseline = {};
			var h = document.getElementsByTagName('body')[0] || document.documentElement;
			var measure = document.createElement('div');
			measure.appendChild(span);
			h.appendChild(measure);
			for (var b = 0; b < baseFonts.length; b++) {
				span.style.fontFamily = baseFonts[b];
				baseline[baseFonts[b]] = { w: span.offsetWidth, hh: span.offsetHeight };
			}
			var detected = [];
			for (var f = 0; f < list.length; f++) {
				var found = false;
				for (var b2 = 0; b2 < baseFonts.length; b2++) {
					span.style.fontFamily = '"' + list[f] + '",' + baseFonts[b2];
					if (span.offsetWidth !== baseline[baseFonts[b2]].w || span.offsetHeight !== baseline[baseFonts[b2]].hh) {
						found = true; break;
					}
				}
				if (found) { detected.push(list[f]); }
			}
			h.removeChild(measure);
			o.installed = detected.join(',');
			o.count = detected.length;
		} catch (e) { o.error = String(e && e.message); }
		return o;
	}

	function cssMediaSignals() {
		var o = {};
		function mm(q) { try { return window.matchMedia(q).matches; } catch (e) { return null; } }
		o.prefersColorScheme = mm('(prefers-color-scheme: dark)') ? 'dark' : (mm('(prefers-color-scheme: light)') ? 'light' : 'no-pref');
		o.prefersReducedMotion = mm('(prefers-reduced-motion: reduce)');
		o.prefersContrast = mm('(prefers-contrast: more)') ? 'more' : (mm('(prefers-contrast: less)') ? 'less' : 'no-pref');
		o.forcedColors = mm('(forced-colors: active)');
		o.invertedColors = mm('(inverted-colors: inverted)');
		o.hover = mm('(hover: hover)');
		o.anyHover = mm('(any-hover: hover)');
		o.pointer = mm('(pointer: fine)') ? 'fine' : (mm('(pointer: coarse)') ? 'coarse' : 'none');
		o.colorGamut = mm('(color-gamut: rec2020)') ? 'rec2020' : (mm('(color-gamut: p3)') ? 'p3' : (mm('(color-gamut: srgb)') ? 'srgb' : '?'));
		o.dynamicRange = mm('(dynamic-range: high)') ? 'high' : 'standard';
		o.monochrome = mm('(monochrome)');
		return o;
	}

	function cssFeatureSignals() {
		var o = {};
		try {
			var feats = [
				'display: grid', 'display: flex', 'gap: 1px', 'aspect-ratio: 1',
				'backdrop-filter: blur(1px)', 'color: color(display-p3 1 1 1)',
				'width: 1cqw', 'inset: 0', 'accent-color: red', 'scrollbar-width: thin',
				'-webkit-touch-callout: none', '-moz-user-select: none',
				'contain: paint', 'content-visibility: auto', 'overflow: clip'
			];
			var supported = [];
			for (var i = 0; i < feats.length; i++) {
				try { if (window.CSS && CSS.supports(feats[i])) { supported.push(feats[i]); } } catch (e) {}
			}
			o.supports = supported.join('|');
			// system font / colours
			var el = document.createElement('div');
			el.style.cssText = 'color: ActiveText; font: -apple-system-body';
			document.documentElement.appendChild(el);
			var cs = getComputedStyle(el);
			o.systemColor = cs.color;
			document.documentElement.removeChild(el);
		} catch (e) { o.error = String(e && e.message); }
		return o;
	}

	function domRectSignals() {
		var o = {};
		try {
			var d = document.createElement('div');
			d.style.cssText = 'position:absolute;left:-9999px;width:100.3px;height:50.7px;' +
				'padding:3.1px;border:1.2px solid;transform:rotate(11.3deg) scale(1.03);font-size:17px';
			d.textContent = 'fingerprint';
			document.documentElement.appendChild(d);
			var r = d.getBoundingClientRect();
			o.rect = [r.width, r.height, r.top, r.left, r.right, r.bottom].map(function (n) { return Math.round(n * 1000) / 1000; }).join(',');
			o.hash = shortHash(o.rect);
			document.documentElement.removeChild(d);
		} catch (e) { o.error = String(e && e.message); }
		return o;
	}

	function voiceSignals() {
		return new Promise(function (resolve) {
			var o = {};
			try {
				if (!window.speechSynthesis) { return resolve({ unsupported: true }); }
				var got = function () {
					var vs = speechSynthesis.getVoices() || [];
					o.count = vs.length;
					var all = vs.map(function (v) { return v.name + ':' + v.lang + (v['default'] ? '*' : ''); });
					o.voices = all.join(',');
					// hashed over the first 40 as before, so existing stable ids and fingerprint bans still match
					o.hash = shortHash(all.slice(0, 40).join(','));
					resolve(o);
				};
				var vs0 = speechSynthesis.getVoices();
				if (vs0 && vs0.length) { return got(); }
				if (speechSynthesis.addEventListener) { speechSynthesis.addEventListener('voiceschanged', got); }
				else { speechSynthesis.onvoiceschanged = got; }
				setTimeout(function () { if (o.count === undefined) { got(); } }, 800);
			} catch (e) { resolve({ error: String(e && e.message) }); }
		});
	}

	function incognitoSignals() {
		// Best-effort, SILENT private-browsing detection (no permission prompt):
		//   Firefox private windows disable service workers.
		//   Chromium incognito sharply caps the Storage quota.
		// Heuristic by nature, so we keep the raw signals alongside the guess.
		return new Promise(function (resolve) {
			var o = { 'private': null, method: '', storageQuota: null, serviceWorker: ('serviceWorker' in navigator) };
			try {
				var ua = (navigator.userAgent || '').toLowerCase();
				var isFirefox = ua.indexOf('firefox') > -1;
				var brands = '';
				try { brands = (navigator.userAgentData && (navigator.userAgentData.brands || []).map(function (b) { return b.brand; }).join(',')) || ''; } catch (e) {}
				var isChromium = !!window.chrome || /chromium|google chrome/i.test(brands) || (ua.indexOf('chrome') > -1 && ua.indexOf('edg') === -1 && ua.indexOf('opr') === -1);

				if (isFirefox) {
					o['private'] = !('serviceWorker' in navigator);
					o.method = 'firefox:no-serviceworker';
					return resolve(o);
				}
				if (navigator.storage && navigator.storage.estimate) {
					var done = false;
					navigator.storage.estimate().then(function (est) {
						if (done) { return; } done = true;
						o.storageQuota = est && est.quota ? est.quota : 0;
						if (isChromium) {
							// Normal Chromium hands out tens of GB; incognito is capped
							// well under ~1.5 GB on typical devices.
							o['private'] = o.storageQuota > 0 && o.storageQuota < 1.5e9;
							o.method = 'chromium:storage-quota';
						} else {
							o.method = 'storage-quota-only';
						}
						resolve(o);
					})['catch'](function () { if (!done) { done = true; resolve(o); } });
					setTimeout(function () { if (!done) { done = true; resolve(o); } }, 1000);
				} else {
					resolve(o);
				}
			} catch (e) { resolve(o); }
		});
	}

	function miscSignals() {
		var o = {};
		probe(o, 'plugins', function () {
			var p = [];
			for (var i = 0; i < navigator.plugins.length; i++) { p.push(navigator.plugins[i].name); }
			return p.join(',');
		});
		probe(o, 'mimeTypes', function () {
			var m = [];
			for (var i = 0; i < navigator.mimeTypes.length; i++) { m.push(navigator.mimeTypes[i].type); }
			return m.join(',');
		});
		probe(o, 'touchSupport', function () { return ('ontouchstart' in window) + ',' + (navigator.maxTouchPoints || 0); });
		probe(o, 'gamepads', function () { return (navigator.getGamepads ? 'yes' : 'no'); });
		probe(o, 'hardwareConcurrency', function () { return navigator.hardwareConcurrency; });
		probe(o, 'jsHeapLimit', function () { return window.performance && performance.memory ? performance.memory.jsHeapSizeLimit : null; });
		probe(o, 'timingResolution', function () {
			var a = performance.now(), b = performance.now();
			return (b - a);
		});
		probe(o, 'cookieEnabled', function () { return navigator.cookieEnabled; });
		probe(o, 'localStorage', function () { return !!window.localStorage; });
		probe(o, 'sessionStorage', function () { return !!window.sessionStorage; });
		probe(o, 'indexedDB', function () { return !!window.indexedDB; });
		// API presence bitmap (stable across a browser build)
		probe(o, 'apiSurface', function () {
			var apis = ['Promise', 'Proxy', 'Reflect', 'WeakRef', 'BigInt', 'SharedArrayBuffer',
				'Atomics', 'WebAssembly', 'OffscreenCanvas', 'ReportingObserver', 'Scheduler',
				'CSSStyleSheet', 'GPU', 'Serial', 'Bluetooth', 'USB', 'HID', 'PaymentRequest',
				'CredentialsContainer', 'Notification', 'ServiceWorker', 'SpeechRecognition',
				'webkitSpeechRecognition', 'ApplePaySession', 'chrome', 'InstallTrigger'];
			var bits = '';
			for (var i = 0; i < apis.length; i++) { bits += (apis[i] in window) ? '1' : '0'; }
			return bits;
		});
		probe(o, 'intlListFormat', function () { return typeof Intl.ListFormat; });
		return o;
	}

	function integritySignals() {
		var o = {};
		checkToStringTampered();
		var checks = {
			'canvas.toDataURL': function () { return HTMLCanvasElement.prototype.toDataURL; },
			'canvas.getContext': function () { return HTMLCanvasElement.prototype.getContext; },
			'audio.createAnalyser': function () { return (window.AudioContext || window.webkitAudioContext) && (window.AudioContext || window.webkitAudioContext).prototype.createAnalyser; },
			'getImageData': function () { return CanvasRenderingContext2D.prototype.getImageData; }
		};
		for (var k in checks) {
			if (checks.hasOwnProperty(k)) {
				try {
					var fn = checks[k]();
					if (fn && !isNative(fn)) { note('an extension replaces ' + k); o[k] = 'patched'; }
					else { o[k] = fn ? 'native' : 'absent'; }
				} catch (e) { o[k] = 'err'; }
			}
		}
		// navigator property getter tampering
		try {
			var d = Object.getOwnPropertyDescriptor(Navigator.prototype, 'userAgent');
			if (d && d.get && !isNative(d.get)) { lie('navigator.userAgent getter patched'); }
		} catch (e) {}
		return o;
	}

	/* ---- cross-signal coherence (anti-ban-evasion) ----------------- */

	// Compares signals that MUST agree on a genuine browser. An evader who edits
	// one value (timezone, platform, core count, GPU) but not the others leaves a
	// contradiction here. Reads only already-collected signals -- no new probe, no
	// prompt -- and feeds staff a plain pass/fail map plus lie() tells. Not part of
	// the durable `stable` hash, so existing fingerprint identities keep matching.
	function coherenceSignals(c) {
		var o = {};
		var nav = c.nav || {}, scr = c.screen || {}, loc = c.locale || {}, ua = c.uaData || {}, gl = c.webgl || {};
		var uaStr = (nav.userAgent || '').toLowerCase();

		// Timezone: the numeric offset must match the named IANA zone. Spoofing one
		// (VPN helpers, "timezone changer" extensions) but not the other is a classic tell.
		probe(o, 'timezoneMatch', function () {
			var tz = loc.timezone;
			if (!tz || typeof tz !== 'string') { return null; }
			var reported = new Date().getTimezoneOffset();
			var parts = {}, dtf = new Intl.DateTimeFormat('en-US', {
				timeZone: tz, hour12: false, year: 'numeric', month: '2-digit', day: '2-digit',
				hour: '2-digit', minute: '2-digit', second: '2-digit'
			});
			dtf.formatToParts(new Date()).forEach(function (p) { parts[p.type] = p.value; });
			var asUtc = Date.UTC(+parts.year, +parts.month - 1, +parts.day, +parts.hour, +parts.minute, +parts.second);
			var derived = Math.round((Date.now() - asUtc) / 60000);
			var ok = Math.abs(derived - reported) <= 1;
			if (!ok) { lie('timezone offset (' + reported + ') contradicts zone ' + tz + ' (' + derived + ')'); }
			return ok;
		});

		// Low-entropy client hints must agree with the UA string's platform.
		probe(o, 'clientHintsMatch', function () {
			if (!ua || typeof ua.platform !== 'string' || ua.platform === '') { return null; }
			var p = ua.platform.toLowerCase(), ok = true;
			if (p === 'windows' && uaStr.indexOf('windows') === -1) { ok = false; }
			if (p === 'macos' && uaStr.indexOf('mac os') === -1) { ok = false; }
			if (p === 'android' && uaStr.indexOf('android') === -1) { ok = false; }
			if ((p === 'linux') && uaStr.indexOf('linux') === -1) { ok = false; }
			if (typeof ua.mobile === 'boolean') {
				var uaMobile = uaStr.indexOf('mobile') > -1;
				if (ua.mobile !== uaMobile) { ok = false; }
			}
			if (!ok) { lie('client-hints platform (' + ua.platform + '/' + ua.mobile + ') contradicts UA'); }
			return ok;
		});

		// GPU renderer must not contradict the claimed OS.
		probe(o, 'rendererMatch', function () {
			var r = (gl.unmaskedRenderer || gl.renderer || '').toLowerCase();
			if (!r) { return null; }
			var ok = true;
			if (uaStr.indexOf('windows') > -1 && (r.indexOf('apple') > -1 || r.indexOf('metal') > -1)) { ok = false; }
			if (uaStr.indexOf('mac os') > -1 && uaStr.indexOf('iphone') === -1 && r.indexOf('direct3d') > -1) { ok = false; }
			if (!ok) { lie('WebGL renderer (' + (gl.unmaskedRenderer || gl.renderer) + ') contradicts UA platform'); }
			return ok;
		});

		// Hardware counts must be plausible for a real browser.
		probe(o, 'hardwareSane', function () {
			var ok = true, hc = nav.hardwareConcurrency, dm = nav.deviceMemory;
			if (typeof hc === 'number' && (hc < 1 || hc > 1024 || hc !== Math.floor(hc))) {
				ok = false; lie('implausible hardwareConcurrency: ' + hc);
			}
			if (typeof dm === 'number' && [0.25, 0.5, 1, 2, 4, 8, 16, 32, 64].indexOf(dm) === -1) {
				ok = false; lie('implausible deviceMemory: ' + dm);
			}
			return ok;
		});

		// A viewport/screen of zero is a headless / misconfigured-automation tell.
		probe(o, 'viewportSane', function () {
			var ok = !((scr.width === 0 && scr.height === 0) || (scr.innerWidth === 0 && scr.innerHeight === 0));
			if (!ok) { lie('zero screen/viewport size'); }
			return ok;
		});

		// Browser and system language often differ honestly (an English browser on a French
		// system), so this is only a remark.
		probe(o, 'sameLanguage', function () {
			var navLang = (nav.language || '').toLowerCase().split('-')[0];
			var resolved = (Intl.DateTimeFormat().resolvedOptions().locale || '').toLowerCase().split('-')[0];
			return (navLang && resolved) ? (navLang === resolved ? 'yes' : navLang + '/' + resolved) : null;
		});

		var fails = 0, checked = 0;
		for (var k in o) { if (o[k] === false) { fails++; checked++; } else if (o[k] === true) { checked++; } }
		o.checked = checked;
		o.contradictions = fails;
		return o;
	}

	// Which privacy protection this browser shows, in words. A label for staff, not a penalty.
	function privacySignals(c) {
		var label = '', ua = ((c.nav || {}).userAgent || '').toLowerCase(), firefox = ua.indexOf('firefox') > -1;
		var tz = (c.locale || {}).timezone;
		try {
			if (navigator.brave) { label = 'Brave'; }
			else if (firefox && c.timerResolution && c.timerResolution.coarse) {
				label = (tz === 'UTC' || tz === 'Atlantic/Reykjavik') ? 'Tor Browser or LibreWolf (fingerprint resistance on)' : 'Firefox with fingerprint resistance on';
			} else if ((c.canvas || {}).noise || (c.audio || {}).noise) {
				label = firefox ? 'Firefox with fingerprint protection' : 'Browser or extension that randomises fingerprints';
			}
		} catch (e) {}
		return { label: label, notes: NOTES.slice() };
	}

	/* ---- assemble + send ------------------------------------------- */

	function assemble(components) {
		// Stable subset: the signals most durable across browser updates.
		var stableParts = [
			JSON.stringify(components.webgl && (components.webgl.unmaskedRenderer || components.webgl.renderer)),
			JSON.stringify(components.canvas && components.canvas.hash),
			JSON.stringify(components.audio && components.audio.hash),
			JSON.stringify(components.fonts && components.fonts.installed),
			JSON.stringify(components.screen && [components.screen.width, components.screen.height, components.screen.colorDepth, components.screen.devicePixelRatio]),
			JSON.stringify(components.locale && components.locale.timezone),
			JSON.stringify(components.nav && [components.nav.platform, components.nav.hardwareConcurrency, components.nav.deviceMemory, components.nav.maxTouchPoints]),
			JSON.stringify(components.voices && components.voices.hash)
		];
		var stable = hash(stableParts.join('~'));

		components.privacy = privacySignals(components);

		// Precise identity vector (dteg-precision.js): a per-group sub-hash map the
		// server scores for similarity, so the same device near-matches across
		// sightings even when one signal drifts. Lives inside `components` only --
		// NOT in stableParts above, so the stable hash / existing identities are
		// untouched.
		if (window.DTEG && typeof window.DTEG.precise === 'function') {
			var pr = window.DTEG.precise(components);
			if (pr) { components.precise = pr; }
		}

		var fp = hash(JSON.stringify(components));
		var trust = trustScore();
		return { fp: fp, stable: stable, trust: trust, lies: LIES.slice(), components: components };
	}

	function setCookie(name, value) {
		try {
			var secure = location.protocol === 'https:' ? '; Secure' : '';
			document.cookie = name + '=' + value + '; path=/; max-age=' + (60 * 60 * 24 * 730) + '; SameSite=Lax' + secure;
		} catch (e) {}
	}

	function send(payload) {
		try {
			var body = JSON.stringify(payload);
			fetch('/fp.php', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: body,
				credentials: 'same-origin',
				// browsers refuse keepalive bodies over 64 KiB, which would lose the whole report
				keepalive: new Blob([body]).size < 60000
			}).then(function (res) {
				// Normal case: 204 no content. A JSON body means this visitor is banned
				// (IP/range or fingerprint) - show the ban page (static boards never hit PHP).
				if (!res || !res.ok || res.status === 204) { return; }
				var ct = res.headers.get('content-type') || '';
				if (ct.indexOf('application/json') === -1) { return; }
				return res.json().then(function (j) {
					if (j && j.banned && j.url) {
						// forget "already sent" (on the ban page too), so the next page view is checked again
						try { sessionStorage.removeItem('imgboard_fp_sent'); } catch (e) {}
						if (location.pathname !== '/banned.php') { location.replace(j.url); }
					}
				});
			})['catch'](function () {});
		} catch (e) {}
	}

	function run() {
		var t0 = performance.now();
		var components = {};
		// synchronous groups
		components.nav = navSignals();
		components.screen = screenSignals();
		components.locale = localeSignals();
		components.math = mathSignals();
		components.errors = errorSignals();
		components.canvas = canvas2dSignals();
		components.webgl = webglSignals('webgl');
		components.webgl2 = webglSignals('webgl2');
		components.fonts = fontSignals();
		components.cssMedia = cssMediaSignals();
		components.cssFeatures = cssFeatureSignals();
		components.domRect = domRectSignals();
		components.misc = miscSignals();
		var ti = performance.now();
		components.integrity = integritySignals();
		components.integrityMs = Math.round((performance.now() - ti) * 100) / 100; // how long Integrity ran (bot timing tell)
		components.uaData = uaDataSignals(); // low-entropy client hints (synchronous)
		components.coherence = coherenceSignals(components); // cross-signal spoof check (no new collection)

		// Fast async groups that feed the STABLE hash: an OfflineAudioContext
		// render (no microphone), the speech-voice list, and the private-browsing
		// probe. The cookie is set as soon as these finish so posts are stamped
		// without waiting on the slow detection probes below.
		var fastJobs = [
			audioSignals().then(function (r) { components.audio = r; }),
			voiceSignals().then(function (r) { components.voices = r; }),
			incognitoSignals().then(function (r) { components.incognito = r; })
		];

		// Extra collectors registered by the other dteg-*.js files (headless,
		// cpu, props are sync; webgpu/extensions/permissions are async and
		// can take a couple of seconds - not part of the stable hash).
		var slowJobs = [];
		for (var i = 0; i < EXTRA.length; i++) {
			(function (ex) {
				try {
					var r = ex.fn();
					if (r && typeof r.then === 'function') { slowJobs.push(Promise.resolve(r).then(function (v) { components[ex.name] = v; })['catch'](function () {})); }
					else { components[ex.name] = r; }
				} catch (e) {}
			})(EXTRA[i]);
		}

		var settle = function (arr) { return Promise.all(arr.map(function (p) { return Promise.resolve(p)['catch'](function () {}); })); };

		settle(fastJobs).then(function () {
			// Stable hash is ready -> stamp the cookie now, as before.
			var early = assemble(components);
			setCookie('imgboard_fp', early.stable);

			// Send once per session, re-sent each 10-minute bucket so an address change
			// (VPN hop, new network) is recorded. fp.php upserts ON DUPLICATE KEY, so later
			// (richer) sends update the same row instead of adding a sighting.
			var marker = 'imgboard_fp_sent';
			var bucketOf = function (r) { return r.stable + ':' + Math.floor(Date.now() / 600000); };
			var sendOncePerBucket = function (r) {
				var cur = null;
				try { cur = sessionStorage.getItem(marker); } catch (e) {}
				if (cur === bucketOf(r)) { return; }
				send(r);
				try { sessionStorage.setItem(marker, bucketOf(r)); } catch (e) {}
			};

			// Capture the visitor IMMEDIATELY (this is crucial for raid fingerprinting)
			// -- even a sub-second bounce, before the slow detection probes finish --
			// with the fast-signal payload (the stable hash is
			// already final here, so identity / fingerprint-ban matching is correct). The
			// unload beacons are wired up front too, so leaving the page always reports the
			// latest snapshot even if the visitor never lingers.
			window.__imgboardFPResult = { fp: early.fp, stable: early.stable, trust: early.trust, lies: early.lies };
			sendOncePerBucket(early);

			// One complete report per 10-minute bucket. Leaving the page reports again only when
			// that one is missing, or once when the visitor has typed or moved since.
			var fullMarker = 'imgboard_fp_full', slowDone = false, refreshed = false;
			var fullSent = function (r) { try { return sessionStorage.getItem(fullMarker) === bucketOf(r); } catch (e) { return false; } };
			var markFull = function (r) { try { sessionStorage.setItem(fullMarker, bucketOf(r)); } catch (e) {} };

			var beacon = function () {
				if (refreshed || (fullSent(early) && !slowDone)) { return; }
				refreshed = slowDone;
				try {
					if (window.DTEG._behavior) { components.behavior = window.DTEG._behavior(); }
					components.collectMs = Math.round((performance.now() - t0) * 100) / 100;
					var r = assemble(components);
					setCookie('imgboard_fp', r.stable);
					window.__imgboardFPResult = { fp: r.fp, stable: r.stable, trust: r.trust, lies: r.lies };
					var body = JSON.stringify(r);
					// sendBeacon returns false when the body is too large for it
					if (!(navigator.sendBeacon && navigator.sendBeacon('/fp.php', new Blob([body], { type: 'application/json' })))) { send(r); }
				} catch (e) {}
			};
			window.addEventListener('pagehide', beacon);
			document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden') { beacon(); } });

			// When the slow probes finish, upsert the full payload, then one later refresh so
			// accumulated input behaviour reaches staff.
			settle(slowJobs).then(function () {
				if (window.DTEG._behavior) { try { components.behavior = window.DTEG._behavior(); } catch (e) {} }
				components.collectMs = Math.round((performance.now() - t0) * 100) / 100; // total DTEG run time
				var result = assemble(components);
				setCookie('imgboard_fp', result.stable);
				window.__imgboardFPResult = { fp: result.fp, stable: result.stable, trust: result.trust, lies: result.lies };
				if (fullSent(result)) { refreshed = true; return; }
				slowDone = true;
				markFull(result);
				var body = JSON.stringify(result);
				if (!(navigator.sendBeacon && navigator.sendBeacon('/fp.php', new Blob([body], { type: 'application/json' })))) { send(result); }
				setTimeout(beacon, 20000);
			}); // settle(slowJobs)
		}); // settle(fastJobs)
	}

	if (document.readyState === 'complete' || document.readyState === 'interactive') {
		setTimeout(run, 0);
	} else {
		window.addEventListener('DOMContentLoaded', function () { setTimeout(run, 0); });
	}
})();
