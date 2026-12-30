/*
 * Detegrity (DTEG) -- which browser this really is.
 * -------------------------------------------------
 * The User-Agent is only a claim: LibreWolf and Tor Browser say Firefox, Vivaldi says Chrome.
 * This looks at what the browser can do instead. Every engine version adds features, so the
 * newest one present gives the version, and each brand switches some features on or off.
 * inc/mod/dteg-browser.php turns the result into a name.
 *
 * It only asks whether a name exists. No feature is ever used, so nothing here can show a
 * prompt, an icon or a message. It is not part of the stable hash.
 */
(function () {
	'use strict';
	var D = window.DTEG;
	if (!D) { return; }

	// version:features first shipped in it. A.b = on the prototype, A:b = on the object itself.
	var ADDED = {
		blink: '90:AbstractRange,CustomStateSet;91:CSSCounterStyleRule;92:Array.at,String.at;93:Object:hasOwn,AbortSignal:abort;' +
			'94:Ink,Scheduler;95:URLPattern,css contain-intrinsic-width;' +
			'96:HTMLScriptElement:supports,PerformanceEventTiming.interactionId;97:Array.findLast,css font-synthesis;' +
			'98:AbortSignal.reason,WritableStreamDefaultController.signal;99:CSSLayerBlockRule,CSSLayerStatementRule;' +
			'100:CSSMathClamp,AbortSignal.throwIfAborted;101:CSSFontPaletteValuesRule,css font-palette;102:Navigation,NavigateEvent;' +
			'103:Element.role,ElementInternals.role;104:css scale,css rotate;105:Highlight,CSSContainerRule;' +
			'107:Element.ariaBrailleLabel,ElementInternals.ariaBrailleLabel;108:ContentVisibilityAutoStateChangeEvent,CSS:vb;' +
			'109:MathMLElement,PerformanceResourceTiming.responseStatus;110:Array.with,HTMLIFrameElement.credentialless;' +
			'111:ViewTransition,ArrayBuffer.resize;112:RegExp.unicodeSets,CSSStyleRule.cssRules;' +
			'113:Headers.getSetCookie,URLSearchParams.size;114:ToggleEvent,JSON:rawJSON;115:ViewTimeline,ScrollTimeline;' +
			'116:TaskSignal:any,AbortSignal:any;117:CSSStartingStyleRule,Map:groupBy;118:CSSScopeRule,CSS:ic;' +
			'119:Promise:withResolvers;120:URL:canParse,HTMLDetailsElement.name;121:TextFormat,EditContext;' +
			'122:Set.union,URLPattern.hasRegExpGroups;123:PageRevealEvent,NavigationActivation;124:PageSwapEvent,ShadowRoot.clonable;' +
			'125:CSSPositionTryRule,NotRestoredReasons;126:CloseWatcher,CSSViewTransitionRule;' +
			'127:ChapterInformation,Symbol:asyncDispose;128:CaretPosition,Promise:try;129:SnapEvent,Scheduler.yield;' +
			'130:CSSNestedDeclarations,css text-wrap-mode;131:CSSMarginRule,Request.duplex;132:Request.bytes,Response.bytes;' +
			'133:Atomics:pause,Element.moveBefore;134:DisposableStack,SuppressedError;135:Observable,Subscriber;' +
			'136:RegExp:escape,SVGAElement.rel;137:Selection.direction,css reading-flow;138:Viewport,QuotaExceededError;' +
			'139:CSSFunctionRule,CSSFunctionDescriptors;140:Uint8Array.toHex,ToggleEvent.source;' +
			'141:IDBRecord,NavigationPrecommitController;142:InterestEvent,SVGAElement.download;' +
			'143:PerformanceResourceTiming.contentEncoding,css font-language-override;144:Temporal,Blob.bytes;' +
			'145:CrashReportContext,PerformanceTimingConfidence;146:Sanitizer,TimelineTrigger;' +
			'147:Math:sumPrecise,Element.startViewTransition;148:PerformanceResourceTiming.contentType;' +
			'149:CSSPseudoElement,Element.pseudo;150:SVGElement.focusGroup,HTMLElement.focusGroup;' +
			'151:PerformanceSoftNavigation,InteractionContentfulPaint;152:NodeRange,ShadowRoot.referenceTarget;' +
			'153:Iterator:zip,HTMLElement.autocorrect;154:FontFace.width,Iterator.includes;155:css margin-trim;' +
			'157:TrustedHTMLParserOptions,ElementGeometryUpdateEvent;158:SVGTextPathElement.side,OfflineAudioContext.close;' +
			'159:Sanitizer.setJavascriptURLs;160:css corner',
		gecko: '90:Array.at,String.at;91:HTMLInputElement.oncancel;92:Object:hasOwn,FontFace.sizeAdjust;' +
			'93:ElementInternals,Intl:supportedValuesOf;94:HTMLElement.enterKeyHint,ShadowRoot.delegatesFocus;96:css color-scheme;' +
			'97:CSSLayerBlockRule,CSSLayerStatementRule;98:HTMLDialogElement,ElementInternals.form;' +
			'100:WritableStream,WritableStreamDefaultWriter;101:CSSStyleSheet.replace,PerformanceMark.detail;' +
			'102:TransformStream,ReadableStreamBYOBReader;103:PerformanceMeasure.detail,css backdrop-filter;' +
			'104:Array.findLast,SVGStyleElement.disabled;105:TextDecoderStream,TextEncoderStream;' +
			'106:HTMLMetaElement.media,Element.checkVisibility;107:CSSFontPaletteValuesRule,css font-palette;' +
			'108:HTMLSourceElement.width;109:Document.onscrollend,CSSKeyframesRule.length;110:CSSContainerRule,ReadableStream.values;' +
			'111:HTMLFormElement.rel,HTMLElement.translate;112:Path2D.roundRect,HTMLElement.inert;' +
			'113:CompressionStream,DecompressionStream;114:CSSImportRule.supportsText,SVGImageElement.crossOrigin;' +
			'115:Array.with,URL:canParse;116:RegExp.unicodeSets,HTMLInputElement.dirName;' +
			'117:ReadableStream:from,CSSStyleRule.cssRules;118:TextMetrics.emHeightAscent,css font-synthesis-position;' +
			'119:Map:groupBy,Element.role;120:ToggleEvent,UserActivation;121:Promise:withResolvers,HTMLIFrameElement.loading;' +
			'122:LargestContentfulPaint,ArrayBuffer.detached;123:ShadowRoot.clonable,Element.setHTMLUnsafe;' +
			'124:AbortSignal:any,css text-wrap-mode;125:ContentVisibilityAutoStateChangeEvent,HTMLElement.popover;' +
			'126:CustomStateSet,URL:parse;127:Set.union;128:CSSPropertyRule,Blob.bytes;129:TextEvent,Float16Array;' +
			'130:HTMLDetailsElement.name;131:FragmentDirective,Iterator.map;132:CSSNestedDeclarations,HTMLLinkElement.fetchPriority;' +
			'133:Uint8Array.toHex,Request.keepalive;134:Promise:try,RegExp:escape;135:JSON:rawJSON;' +
			'136:HTMLElement.autocorrect,Element.ariaOwnsElements;137:Atomics:pause,Math:sumPrecise;138:Error:isError;' +
			'139:Temporal,Date.toTemporalInstant;140:Highlight,HighlightRegistry;141:DisposableStack,SuppressedError;' +
			'142:Scheduler,TaskSignal;144:CommandEvent,ViewTransition;145:Atomics:waitAsync,ToggleEvent.source;' +
			'146:CSSScopeRule,css math-shift;147:Navigation,NavigateEvent;148:Sanitizer,TrustedHTML;' +
			'149:CloseWatcher,HTMLInputElement.colorSpace;150:CSSFontFaceDescriptors,Element.ariaNotify;' +
			'151:CSSContainerRule.conditions,HTMLTemplateElement.shadowRootSlotAssignment;' +
			'152:MathMLElement.nonce,SVGTextPathElement.side;153:IDBRecord,HTMLAreaElement.type;154:Iterator.join,css text-box;' +
			'155:FontFace.width,Promise:allKeyed;158:Sanitizer.setJavascriptURLs,PerformanceResourceTiming.deliveryType;' +
			'159:ViewTimeline,ScrollTimeline;161:CSSSkew,CSSScale;162:PageSwapEvent,PageRevealEvent',
		webkit: '14:BigInt,BlobEvent;15:SubmitEvent,FormDataEvent;15.2:Atomics;15.4:Lock,LockManager;15.5:HTMLElement.inert;' +
			'16:CSSContainerRule,Array.with;16.2:CSSFontFeatureValuesRule;16.4:Report,CSSSkew;16.5:CSSStyleRule.cssRules;' +
			'17:ToggleEvent,CSSCounterStyleRule;17.2:Highlight,HighlightRegistry;17.4:CSSScopeRule,CustomStateSet;' +
			'17.5:CSSStartingStyleRule,CSSImportRule.supportsText;18:ViewTransition,ContentVisibilityAutoStateChangeEvent;' +
			'18.2:Float16Array,PageSwapEvent;18.4:CookieStore,CookieChangeEvent;18.5:FontFace.width;26:URLPattern,TrustedHTML;' +
			'26.2:Navigation,EventCounts;26.4:ReadableStreamBYOBReader,ReadableStreamBYOBRequest;26.5:ToggleEvent.source;' +
			'27:HTMLSelectedContentElement,ReadableStream:from;27.3:Temporal,IDBRecord'
	};

	function has(key) {
		try {
			if (key.slice(0, 4) === 'css ') { return CSS.supports(key.slice(4), 'initial'); }
			var part = key.split(/[.:]/), base = window[part[0]];
			if (part.length === 1) { return part[0] in window; }
			return key.indexOf(':') > 0 ? part[1] in base : part[1] in base.prototype;
		} catch (e) { return false; }
	}

	function engine() {
		if ('mozInnerScreenX' in window) { return 'gecko'; }
		if ('webkitRequestFileSystem' in window || 'webkitMediaStream' in window) { return 'blink'; }
		if ('GestureEvent' in window || 'webkitConvertPointFromNodeToPage' in window || 'WebKitMediaKeys' in window) { return 'webkit'; }
		return '';
	}

	// The version that fits best: most features up to it there, fewest later ones. `next` is the
	// first later version whose features are not there, `early` the later ones switched on anyway.
	function date(name) {
		var o = { newest: null, next: null, missing: [], early: [] }, seen = [], best = 0, sum = 0, at = -1, i;
		ADDED[name].split(';').forEach(function (row) {
			var colon = row.indexOf(':');
			seen.push([row.slice(0, colon), row.slice(colon + 1).split(',').some(has)]);
		});
		for (i = 0; i < seen.length; i++) {
			sum += seen[i][1] ? 1 : -1;
			if (sum > best) { best = sum; at = i; }
		}
		if (at < 0) { return o; }
		o.newest = seen[at][0];
		for (i = 0; i < seen.length; i++) {
			if (i < at && !seen[i][1]) { o.missing.push(seen[i][0]); }
			if (i > at && seen[i][1]) { o.early.push(seen[i][0]); }
			if (i > at && !seen[i][1] && o.next === null) { o.next = seen[i][0]; }
		}
		return o;
	}

	function traces() {
		var w = window, n = navigator, found = [];
		var look = {
			rtc: 'RTCPeerConnection' in w, worker: 'serviceWorker' in n, push: 'PushManager' in w,
			midi: 'MIDIAccess' in w, passkey: 'PublicKeyCredential' in w, codecs: 'VideoDecoder' in w,
			speech: 'SpeechRecognition' in w || 'webkitSpeechRecognition' in w, voices: 'speechSynthesis' in w,
			serial: 'serial' in n, model: 'LanguageModel' in w, files: 'showOpenFilePicker' in w,
			network: 'connection' in n, gpc: 'globalPrivacyControl' in n, gpcOn: n.globalPrivacyControl === true,
			adAuction: 'joinAdInterestGroup' in n, chrome: 'chrome' in w, safari: 'safari' in w,
			brave: 'brave' in n, opera: 'opr' in w, duckduckgo: 'duckduckgo' in n || 'duckduckgo' in w,
			corners: has('css corner-shape'), timelines: 'ViewTimeline' in w, chromeIos: '__gCrWeb' in w,
			firefoxIos: '__firefox__' in w
		};
		try { look.arc = getComputedStyle(document.documentElement).getPropertyValue('--arc-palette-title') !== ''; } catch (e) {}
		for (var k in look) { if (look[k]) { found.push(k); } }
		return found;
	}

	D.register('engine', function () {
		var name = engine(), o = name ? date(name) : {};
		o.name = name;
		o.secure = window.isSecureContext === true; // plain http hides many features
		o.traces = traces();
		return o;
	});
})();
