// ==UserScript==
// @name         Soyjak Party Enhancer
// @namespace    https://soyjak.st/
// @version      0.9.2
// @icon         https://www.google.com/s2/favicons?domain=soyjak.st&sz=64
// @description  Thread watcher with live new-reply alerts, (You) markers, mass reply/mass quote and saved drafts, plus site filters on the catalog (file hash, subject, comment) and quote/formatting helpers.
// @author       Doot
// @homepageURL  https://greasyfork.org/en/scripts/612049-soyjak-party-enhancer
// @match        https://soyjak.st/*
// @match        https://www.soyjak.st/*
// @match        https://soyjak.party/*
// @match        https://www.soyjak.party/*
// @grant        none
// @run-at       document-start
// @noframes
// @license      Apache-2.0
// @downloadURL https://update.greasyfork.org/scripts/612049/Soyjak%20Party%20Enhancer.user.js
// @updateURL https://update.greasyfork.org/scripts/612049/Soyjak%20Party%20Enhancer.meta.js
// ==/UserScript==
const INTEGRITY = (() => {
  const state = { mode: 'on', blocked: 0 }, listeners = new Set();
  const api = { state, hits: () => 0, onChange: fn => listeners.add(fn) };
  let on = true;
  try {
    const st = JSON.parse(localStorage.getItem('sjtw:settings'));
    if (st) {
      if (typeof st.integrityOn === 'boolean') on = st.integrityOn;
      else if (typeof st.integrityMode === 'string') on = st.integrityMode !== 'block';
    }
  } catch {  }
  let once = false;
  try { once = sessionStorage.getItem('sjtw:integrityOnce') === '1'; sessionStorage.removeItem('sjtw:integrityOnce'); } catch {  }
  if (on || window.top !== window.self) return api;
  if (once) { state.mode = 'once'; return api; }
  const isIntegrity = u => {
    try { const x = new URL(String(u), location.href); return x.origin === location.origin && x.pathname.startsWith('/_integrity/'); } catch { return false; }
  };
  state.mode = 'blocked';
  const root = () => document.documentElement;
  const mark = () => { const r = root(); if (r) r.dataset.sjtwIntegrity = state.mode; };
  const watch = new MutationObserver(records => {
    for (const r of records) for (const n of r.addedNodes) {
      if (n.nodeName !== 'SCRIPT' || n.dataset.sjtwOwn || !n.src || !isIntegrity(n.src)) continue;
      n.type = 'javascript/blocked';
      n.remove();
      state.blocked++;
    }
    mark();
  });
  watch.observe(document, { childList: true, subtree: true });
  const PATCH = `(() => {
    const root = document.documentElement;
    if (!root || root.dataset.sjtwPatched) return;
    root.dataset.sjtwPatched = '1';
    const parse = u => { try { return new URL(String(u), location.href); } catch (e) { return null; } };
    const shard = x => !!x && x.hostname.endsWith('.p.soyjak.st');
    const integ = x => !!x && x.origin === location.origin && x.pathname.startsWith('/_integrity/');
    const stop = u => {
      if (root.dataset.sjtwIntegrity !== 'blocked') return false;
      const x = parse(u);
      if (shard(x)) return true;
      if (integ(x)) { root.dataset.sjtwHits = String((+root.dataset.sjtwHits || 0) + 1); return true; }
      return false;
    };
    const EMPTY = 'data:text/javascript,';
    const d = Object.getOwnPropertyDescriptor(HTMLScriptElement.prototype, 'src');
    if (d && d.set) Object.defineProperty(HTMLScriptElement.prototype, 'src', Object.assign({}, d, { set(v) { d.set.call(this, stop(v) ? EMPTY : v); } }));
    const sa = Element.prototype.setAttribute;
    Element.prototype.setAttribute = function (n, v) { if (this instanceof HTMLScriptElement && String(n).toLowerCase() === 'src' && stop(v)) v = EMPTY; return sa.call(this, n, v); };
    const f = window.fetch;
    if (f) window.fetch = function (i) { if (stop(i instanceof Request ? i.url : i)) return Promise.reject(new TypeError('Failed to fetch')); return f.apply(this, arguments); };
    const op = XMLHttpRequest.prototype.open;
    XMLHttpRequest.prototype.open = function (m, u) { const a = [...arguments]; if (stop(u)) a[1] = 'data:,'; return op.apply(this, a); };
    if (navigator.sendBeacon) { const sb = navigator.sendBeacon.bind(navigator); navigator.sendBeacon = function (u, b) { return stop(u) ? false : sb(u, b); }; }
    if (window.Worker) { const W = window.Worker; const P = function (u, o) { if (stop(u)) throw new DOMException('Blocked', 'SecurityError'); return new W(u, o); }; P.prototype = W.prototype; window.Worker = P; }
  })();`;
  const inject = () => {
    const r = root();
    if (!r) return false;
    mark();
    const sc = document.createElement('script');
    sc.dataset.sjtwOwn = '1';
    sc.textContent = PATCH;
    (document.head || r).append(sc);
    sc.remove();
    if (!r.dataset.sjtwPatched) { try { window.wrappedJSObject?.eval(PATCH); } catch {  } }
    if (!r.dataset.sjtwPatched) { try { Function(PATCH)(); } catch {  } }
    return true;
  };
  if (!inject()) new MutationObserver((_, mo) => { if (inject()) mo.disconnect(); }).observe(document, { childList: true });
  api.hits = () => state.blocked + +(root()?.dataset.sjtwHits || 0);
  return api;
})();
function sjtwMain() {
  'use strict';
  let framed;
  try { framed = window.top !== window.self || window.frameElement != null; } catch { framed = true; }
  if (framed) return;
  if (/\/src\//.test(location.pathname)) return;
  if (window.__sjtwLoaded || document.getElementById('sjtw')) return;
  window.__sjtwLoaded = true;
  const VERSION = typeof GM_info !== 'undefined' ? GM_info.script.version : '?';
  const KEY = 'sjtw:threads';
  const LOCK = 'sjtw:pollLock';
  const META = 'sjtw:meta';
  const UI = 'sjtw:ui';
  const SETTINGS = 'sjtw:settings';
  const PENDING = 'sjtw:pending';
  const QUIET = 'sjtw:quiet';
  const OWN = 'sjtw:own';
  const LOCK_TTL = 5000;
  const SETTINGS_REV = 10;
  const LOAD_MS = 20_000;
  const GAP_MS = 400;
  const BLOCK_MS = 30_000;
  const BLOCK_MAX_MS = 5 * 60_000;
  const CHECK_SECS = 5;
  const QUIET_MAX_MS = 60_000;
  const MISS_MS = 20_000;
  const PENDING_MS = 5 * 60_000;
  const UNDO_MS = 8000;
  const TAB_ID = Math.random().toString(36).slice(2);
  const DEFAULTS = {
    live: true,
    sort: 'added',
    width: 265,
    fontSize: 12,
    titleBadge: true,
    notify: false,
    sound: true,
    alertYouOnly: false,
    unreadLine: true,
    hotkeys: true,
    lockPanel: true,
    showStatus: false,
    autoRemove404: true,
    autoWatchReply: false,
    autoWatchCreate: true,
    massReply: true,
    emailOptions: true,
    coverPassword: true,
    quoteButtons: true,
    massReplyStyle: 'lines',
    massReplyKeep: false,
    saveDraft: false,
    catalogSiteFilters: true,
    markYou: false,
    watcher: true,
    catalogMenu: true,
    commentGuides: true,
    stripMeta: true,
    cooldownSend: false,
    cooldownSecs: 10,
    getWatch: false,
    getMode: 'auto',
    getDigits: 5,
    getTarget: 0,
    getNear: 100,
    getBigNear: 1000,
    getSound: true,
    gallery: true,
    followNew: true,
    integrityOn: true,
  };
  const readJSON = (k, fallback) => { try { return JSON.parse(localStorage.getItem(k)) ?? fallback; } catch { return fallback; } };
  const writeJSON = (k, v) => {
    try { localStorage.setItem(k, JSON.stringify(v)); }
    catch (e) { console.warn('[thread watcher] could not save', k, e); }
  };
  const load = () => readJSON(KEY, {});
  const save = t => writeJSON(KEY, t);
  function update(fn) { const t = load(); fn(t); save(t); render(); }
  const loadUI = () => readJSON(UI, {});
  const saveUI = u => writeJSON(UI, u);
  const loadMeta = () => readJSON(META, {});
  const patchMeta = p => writeJSON(META, { ...loadMeta(), ...p });
  const loadSettings = () => {
    const stored = readJSON(SETTINGS, {});
    if ((stored.rev || 0) < 5) delete stored.markYou;
    if ((stored.rev || 0) < 6) delete stored.cooldownSend;
    if ((stored.rev || 0) < 7) delete stored.blockIntegrity;
    if (!('integrityOn' in stored)) stored.integrityOn = stored.integrityMode !== 'block';
    delete stored.integrityMode;
    delete stored.blockIntegrity;
    return { ...DEFAULTS, ...stored, rev: SETTINGS_REV };
  };
  let S = loadSettings();
  const saveSettings = s => { S = { ...DEFAULTS, ...s, rev: SETTINGS_REV }; writeJSON(SETTINGS, S); };
  const THREAD_RE = /^\/([^/]+)\/(res|thread)\/(\d+)(?:[+-]\w+)?\.html/;
  const here = (() => {
    const m = location.pathname.match(THREAD_RE);
    return m ? { board: m[1], dir: m[2], no: +m[3] } : null;
  })();
  const keyOf = (board, no) => `${board}/${no}`;
  const hereKey = here ? keyOf(here.board, here.no) : null;
  function pageUrl(w) {
    try {
      const u = new URL(w.url || `/${w.board}/thread/${w.no}.html`, location.origin);
      return u.origin === location.origin ? u.href : null;
    } catch {
      return null;
    }
  }
  const threadLink = w => (pageUrl(w) || '#') + (w.unread && !w.dead && w.seenNo ? `#${w.seenNo}` : '');
  function cleanEntry(w) {
    const board = String(w?.board ?? ''), no = +w?.no;
    if (!/^[^/\\?#%.\s]+$/.test(board) || !Number.isSafeInteger(no) || no <= 0) return null;
    const num = v => (+v > 0 && Number.isFinite(+v) ? +v : 0);
    const dir = /\/res\//.test(w.url) ? 'res' : 'thread';
    return {
      board, no, url: `/${board}/${dir}/${no}.html`, jsonUrl: `/${board}/${dir}/${no}.json`,
      subject: String(w.subject || '').slice(0, 80),
      seenNo: w.seenNo == null ? null : num(w.seenNo), lastNo: w.lastNo == null ? null : num(w.lastNo),
      unread: num(w.unread), you: num(w.you), replies: num(w.replies), dead: !!w.dead, mute: !!w.mute,
      added: num(w.added) || Date.now(), checked: num(w.checked), lastTime: num(w.lastTime),
    };
  }
  function ownPosts(board) {
    const nos = src => {
      const v = readJSON(src, {})[board];
      if (Array.isArray(v)) return v;
      if (v && typeof v === 'object') return Object.keys(v);
      return [];
    };
    return new Set([...nos('own_posts'), ...nos(OWN)].map(Number).filter(Number.isInteger));
  }
  function recordOwn(board, no) {
    const all = readJSON(OWN, {});
    all[board] = [...(all[board] || []).filter(n => n !== no), no].slice(-200);
    writeJSON(OWN, all);
  }
  function maxPostNo(root) {
    let max = 0;
    root.querySelectorAll('div.post[id^="reply_"], div.post[id^="op_"]').forEach(p => {
      const n = +p.id.split('_')[1];
      if (n > max) max = n;
    });
    return max;
  }
  function threadInfo(op) {
    const thread = op.closest('div.thread') || op.parentElement;
    const no = +(thread.id || '').replace('thread_', '') || +op.id.replace('op_', '');
    if (!no) return null;
    const board = thread.dataset.board || location.pathname.split('/')[1];
    const link = op.querySelector('.intro a.post_no')?.getAttribute('href') || '';
    const m = new URL(link || location.href, location.origin).pathname.match(THREAD_RE);
    const dir = m ? m[2] : (here?.dir || 'thread');
    const subject = (op.querySelector('.subject')?.textContent ||
      op.querySelector('.body')?.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 80);
    return {
      board, no, subject, thread,
      url: `/${board}/${dir}/${no}.html`,
      jsonUrl: `/${board}/${dir}/${no}.json`,
    };
  }
  function makeToggle(info) {
    const a = document.createElement('a');
    a.className = 'sjtw-toggle';
    a.href = 'javascript:void(0)';
    a.dataset.key = keyOf(info.board, info.no);
    a.addEventListener('click', e => {
      e.preventDefault();
      e.stopPropagation();
      toggleWatch(info);
    });
    return a;
  }
  function addToggles() {
    document.querySelectorAll('div.post.op').forEach(op => {
      const intro = op.querySelector('.intro');
      if (!intro || intro.querySelector('.sjtw-toggle')) return;
      const info = threadInfo(op);
      if (!info) return;
      intro.append(' ', makeToggle(info));
    });
    addCatalogToggles();
    refreshToggles();
  }
  const IS_CATALOG = /catalog/i.test(location.pathname);
  const BOARD_LABEL_RE = /^\/[^/\s]+\/$/;
  function addCatalogToggles() {
    if (!IS_CATALOG) return;
    document.querySelectorAll('a[href]').forEach(thumb => {
      if (!thumb.querySelector('img')) return;
      const m = thumb.origin === location.origin && thumb.pathname.match(THREAD_RE);
      if (!m) return;
      const card = thumb.closest('.mix, .thread, .catalog-thread, li') || thumb.parentElement;
      if (card.querySelector('.sjtw-toggle')) return;
      const [, board, dir, no] = m;
      let subject = card.querySelector('.subject')?.textContent || '';
      if (!subject) {
        const box = (card.querySelector('.replies') || card).cloneNode(true);
        box.querySelectorAll('strong, a, img').forEach(n => n.remove());
        subject = box.textContent;
      }
      const toggle = makeToggle({
        board, no: +no, thread: null,
        subject: subject.trim().replace(/\s+/g, ' ').slice(0, 80),
        url: `/${board}/${dir}/${no}.html`,
        jsonUrl: `/${board}/${dir}/${no}.json`,
      });
      toggle.classList.add('sjtw-catalog-toggle');
      const label = [...card.querySelectorAll('a, span, div, p')]
        .find(n => n !== thumb && !n.contains(thumb) && BOARD_LABEL_RE.test(n.textContent.trim()));
      const spot = label || card.querySelector('.replies strong, strong');
      if (spot) spot.after(' ', toggle); else card.append(toggle);
      const btn = document.createElement('span');
      btn.className = 'post-btn sjtw-cbtn';
      btn.textContent = '▶';
      btn.title = 'Thread menu';
      btn.dataset.board = board;
      btn.dataset.no = no;
      toggle.after(' ', btn);
    });
  }
  const catalogCards = () => {
    const cards = new Map();
    document.querySelectorAll('a[href]').forEach(thumb => {
      const m = thumb.querySelector('img') && thumb.origin === location.origin && thumb.pathname.match(THREAD_RE);
      if (!m) return;
      cards.set(thumb.closest('.mix, .thread, .catalog-thread, li') || thumb.parentElement, { board: m[1], no: m[3] });
    });
    return cards;
  };
  let siteFilterRaw, siteFilterTests = [], siteOpTests = [], siteHidden = {};
  function loadSiteFilters() {
    let raw = null;
    try { raw = localStorage.getItem('postFilter'); } catch {  }
    if (raw === siteFilterRaw) return;
    siteFilterRaw = raw;
    siteFilterTests = []; siteHidden = {};
    let data; try { data = JSON.parse(raw); } catch { return; }
    siteOpTests = [];
    for (const f of data?.generalFilter || []) {
      if (!f || !f.value) continue;
      const type = String(f.type).toLowerCase().replace(/[^a-z]/g, '');
      try {
        if (/^(comment|subject)$/.test(type)) {
          if (f.regex) { const rx = new RegExp(f.value, 'i'); siteFilterTests.push(s => rx.test(s)); }
          else { const v = String(f.value).toLowerCase(); siteFilterTests.push(s => s.toLowerCase().includes(v)); }
        } else if (/^(filehash|hash|md5|filename|name|trip|tripcode|id)$/.test(type)) {
          const field = /hash|md5/.test(type) ? 'hash' : /^filename$/.test(type) ? 'filename' : /trip/.test(type) ? 'trip' : type;
          const rx = f.regex ? new RegExp(f.value, 'i') : null;
          const v = String(f.value).trim().toLowerCase();
          siteOpTests.push({ field, test: s => rx ? rx.test(s) : (field === 'hash' ? s.toLowerCase() === v : s.toLowerCase().includes(v)) });
        }
      } catch {  }
    }
    siteHidden = data?.postFilter || {};
  }
  const catalogOps = {};
  const catalogOpsLoading = new Set(), catalogOpsOff = {};
  function loadCatalogOps(board) {
    if (board in catalogOps || catalogOpsLoading.has(board) || Date.now() < (catalogOpsOff[board] || 0)) return;
    catalogOpsLoading.add(board);
    fetch(`${location.origin}/${board}/catalog.json`, { credentials: 'same-origin', cache: 'no-store' })
      .then(r => {
        if (!r.ok || new URL(r.url, location.href).origin !== location.origin) throw new Error('bad catalog response');
        return r.json();
      })
      .then(pages => {
        const m = {};
        for (const p of pages) for (const t of p.threads || []) m[t.no] = t;
        catalogOps[board] = m;
        applyCatalogFilter();
      })
      .catch(() => { catalogOpsOff[board] = Date.now() + 5 * 60_000; })
      .finally(() => { catalogOpsLoading.delete(board); });
  }
  function opFieldValues(op, field) {
    if (field === 'filename') return op.filename ? [op.filename + (op.ext || ''), op.filename] : [];
    return op[field] ? [String(op[field])] : [];
  }
  const opMatches = (op, tests) => tests.some(t => t.field !== 'hash' && opFieldValues(op, t.field).some(t.test));
  const HASH_KEY = 'sjtwOpHash';
  let opHash = {};
  try { opHash = JSON.parse(localStorage.getItem(HASH_KEY)) || {}; } catch {  }
  const FILE_KEY = 'sjtwOpFile';
  let opFile = {};
  try { opFile = JSON.parse(localStorage.getItem(FILE_KEY)) || {}; } catch {  }
  const hashSeen = new Set(), hashQueue = [];
  let hashBusy = 0, hashSave;
  async function loadOpHash(info) {
    const k = `${info.board}/${info.no}`;
    const path = `/${info.board}/thread/${info.no}.html`;
    const f = document.createElement('iframe');
    f.className = 'sjtw-probe';
    f.tabIndex = -1;
    f.setAttribute('aria-hidden', 'true');
    f.setAttribute('sandbox', 'allow-same-origin');
    f.style.cssText = 'display:none';
    setSrc(f, location.origin + path);
    document.body.append(f);
    try {
      const got = await new Promise((resolve, reject) => {
        const t0 = Date.now();
        const timer = setInterval(() => {
          let doc = null;
          try { doc = f.contentDocument; } catch {  }
          if (doc && doc.location?.pathname === path) {
            const el = doc.querySelector('.filehash');
            if (el) {
              clearInterval(timer);
              const name = doc.querySelector('a.filename-download-link[download]')?.getAttribute('download')
                || doc.querySelector('.fileinfo a')?.textContent.trim() || '';
              return resolve({ hash: [el.textContent.trim().toLowerCase()], name: name ? [name] : [] });
            }
            if (/^404\b/.test(doc.title) || (doc.readyState === 'complete' && doc.querySelector('div.post.op'))) {
              clearInterval(timer); return resolve({ hash: [], name: [] });
            }
          }
          if (Date.now() - t0 > 20000) { clearInterval(timer); reject(new Error('timed out (a bot check?)')); }
        }, 50);
      });
      opHash[k] = got.hash;
      opFile[k] = got.name;
    } catch (err) {
      if (!loadOpHash.warned) { loadOpHash.warned = true; console.warn('[enhancer] could not read a thread for its file hash:', k, String(err)); }
      hashPauseUntil = Date.now() + 30000;
      setTimeout(() => hashSeen.delete(k), 30000);
    } finally {
      f.remove();
    }
  }
  let hashPauseUntil = 0, hashWake;
  function pumpHashes() {
    const wait = hashPauseUntil - Date.now();
    if (wait > 0) {
      if (!hashWake) hashWake = setTimeout(() => { hashWake = 0; pumpHashes(); }, wait + 100);
      return;
    }
    while (hashBusy < 10 && hashQueue.length) {
      hashBusy++;
      loadOpHash(hashQueue.shift()).then(() => {
        hashBusy--;
        if (!hashSave) hashSave = setTimeout(() => {
          hashSave = 0;
          const keys = Object.keys(opHash);
          if (keys.length > 3000) keys.slice(0, keys.length - 3000).forEach(x => { delete opHash[x]; delete opFile[x]; });
          try {
            localStorage.setItem(HASH_KEY, JSON.stringify(opHash));
            localStorage.setItem(FILE_KEY, JSON.stringify(opFile));
          } catch {  }
        }, 2000);
        applySoon();
        pumpHashes();
      });
    }
  }
  function hashesOf(info, tests, card) {
    const wantName = tests.some(t => t.field === 'filename');
    if (!wantName && !tests.some(t => t.field === 'hash')) return null;
    const k = `${info.board}/${info.no}`;
    const r = card.getBoundingClientRect();
    const near = r.height > 0 && r.bottom > -1000 && r.top < innerHeight + 3000;
    if (near && !(k in opHash && (!wantName || k in opFile)) && !hashSeen.has(k)) {
      hashSeen.add(k);
      if (r.bottom > 0 && r.top < innerHeight) hashQueue.unshift(info); else hashQueue.push(info);
      pumpHashes();
    }
    return { hash: opHash[k] || [], name: opFile[k] || [] };
  }
  let soonTimer;
  const applySoon = (ms = 40) => { clearTimeout(soonTimer); soonTimer = setTimeout(applyCatalogFilter, ms); };
  if (IS_CATALOG) addEventListener('scroll', () => applySoon(120), { passive: true });
  const HID_KEY = 'sjtwHiddenThreads';
  let ownHidden = {};
  try { ownHidden = JSON.parse(localStorage.getItem(HID_KEY)) || {}; } catch {  }
  const saveHidden = () => { try { localStorage.setItem(HID_KEY, JSON.stringify(ownHidden)); } catch {  } };
  function updateHiddenBar(cards) {
    let n = 0;
    cards.forEach(info => { if (ownHidden[info.board]?.[info.no]) n++; });
    let bar = document.getElementById('sjtw-hidbar');
    if (!n) { bar?.remove(); return; }
    if (!bar) {
      bar = document.createElement('div');
      bar.id = 'sjtw-hidbar';
      Object.assign(bar.style, themeStyle());
      document.body.append(bar);
      bar.addEventListener('click', e => {
        if (!e.target.closest('a')) return;
        e.preventDefault();
        ownHidden = {};
        saveHidden();
        applyCatalogFilter();
      });
    }
    bar.innerHTML = `${n} thread${n === 1 ? '' : 's'} hidden [<a href="javascript:void(0)">show all</a>]`;
  }
  function applyCatalogFilter() {
    if (!IS_CATALOG) return;
    if (S.catalogSiteFilters) loadSiteFilters();
    const cards = catalogCards();
    if (S.catalogSiteFilters && siteOpTests.some(t => t.field !== 'hash' && t.field !== 'filename')) cards.forEach(info => loadCatalogOps(info.board));
    const plan = [];
    cards.forEach((info, c) => {
      const op = catalogOps[info.board]?.[info.no];
      const hashes = S.catalogSiteFilters ? hashesOf(info, siteOpTests, c) : null;
      const hide = !!ownHidden[info.board]?.[info.no] || (S.catalogSiteFilters && (!!siteHidden[info.board]?.[info.no]
        || siteFilterTests.some(t => t(c.textContent.replace(/\s+/g, ' ').slice(0, 20000)))
        || (op && opMatches(op, siteOpTests))
        || (hashes && siteOpTests.some(t => (t.field === 'hash' && hashes.hash.some(t.test))
          || (t.field === 'filename' && hashes.name.some(t.test))))));
      plan.push([c, hide]);
    });
    plan.forEach(([c, hide]) => {
      if (hide) { if (!c.dataset.sjtwHid) { c.style.display = 'none'; c.dataset.sjtwHid = '1'; } }
      else if (c.dataset.sjtwHid) { c.style.display = ''; delete c.dataset.sjtwHid; }
    });
    updateHiddenBar(cards);
  }
  const closeCMenu = () => {
    document.getElementById('sjtw-cmenu')?.remove();
    document.querySelectorAll('.sjtw-cbtn').forEach(b => b.classList.remove('post-btn-open'));
  };
  async function opFileValue(info, kind) {
    const k = `${info.board}/${info.no}`;
    const store = kind === 'hash' ? opHash : opFile;
    if (!store[k]?.length) await loadOpHash(info);
    return store[k]?.[0] || null;
  }
  function addSiteFilter(type, value) {
    let data = {};
    try { data = JSON.parse(localStorage.getItem('postFilter')) || {}; } catch {  }
    if (!Array.isArray(data.generalFilter)) data.generalFilter = [];
    if (!data.postFilter) data.postFilter = {};
    const v = String(value).toLowerCase();
    if (!data.generalFilter.some(f => f.type === type && String(f.value).toLowerCase() === v)) {
      data.generalFilter.push({ type, value, regex: false });
    }
    try { localStorage.setItem('postFilter', JSON.stringify(data)); } catch {  }
  }
  function openCMenu(btn) {
    closeCMenu();
    btn.classList.add('post-btn-open');
    const card = btn.closest('.mix, .thread, .catalog-thread, li') || btn.parentElement;
    const info = { board: btn.dataset.board, no: btn.dataset.no };
    const menu = document.createElement('div');
    menu.className = 'post-menu';
    menu.id = 'sjtw-cmenu';
    const list = document.createElement('ul');
    menu.append(list);
    const row = (parent, label, fn, subs) => {
      const li = document.createElement('li');
      const text = document.createElement('span');
      text.textContent = label;
      li.append(text);
      if (subs) {
        const arrow = document.createElement('span');
        arrow.className = 'post-menu-arrow';
        arrow.textContent = '»';
        const sub = document.createElement('ul');
        subs.forEach(([l, f]) => row(sub, l, f));
        li.append(arrow, sub);
      } else {
        li.addEventListener('click', e => { e.stopPropagation(); fn(text); });
      }
      parent.append(li);
    };
    const filterBy = (kind, type, missing) => async text => {
      text.textContent = 'Reading the thread…';
      const value = await opFileValue(info, kind);
      if (!value) { text.textContent = missing; return; }
      addSiteFilter(type, value); closeCMenu(); applyCatalogFilter();
    };
    const url = `${location.origin}/${info.board}/thread/${info.no}.html`;
    const open = u => () => { window.open(u, '_blank', 'noopener'); closeCMenu(); };
    const toggle = card.querySelector('.sjtw-toggle');
    if (toggle && S.watcher) row(list, toggle.textContent === '[Unwatch]' ? 'Remove from watch list' : 'Add to watch list', () => { toggle.click(); closeCMenu(); });
    row(list, 'Hide thread', () => {
      (ownHidden[info.board] ||= {})[info.no] = Date.now();
      saveHidden(); closeCMenu(); applyCatalogFilter();
    });
    row(list, 'Add filter', null, [
      ['Filename', filterBy('name', 'filename', 'No file name found')],
      ['File Hash', filterBy('hash', 'filehash', 'No image to filter')],
    ]);
    row(list, 'Archive thread', null, [
      ['View on archived.st', open(`https://archived.st/${info.board}/thread/${info.no}.html`)],
      ['Archive on megalodon.jp', open(`https://megalodon.jp/?url=${encodeURIComponent(url)}`)],
      ['Archive on archive.today', open(`https://archive.ph/?run=1&url=${encodeURIComponent(url)}`)],
      ['Archive on Ghostarchive', open(`https://ghostarchive.org/search?term=${encodeURIComponent(url)}`)],
    ]);
    const r = btn.getBoundingClientRect();
    menu.style.left = `${Math.max(4, r.left + scrollX)}px`;
    menu.style.top = `${r.bottom + scrollY}px`;
    document.body.append(menu);
  }
  document.addEventListener('click', e => {
    const btn = e.target.closest?.('.sjtw-cbtn');
    if (btn) { e.preventDefault(); e.stopPropagation(); openCMenu(btn); return; }
    if (!e.target.closest?.('#sjtw-cmenu')) closeCMenu();
  }, true);
  function refreshToggles() {
    const t = load();
    document.querySelectorAll('.sjtw-toggle').forEach(a => {
      const label = t[a.dataset.key] ? '[Unwatch]' : '[Watch]';
      if (a.textContent !== label) a.textContent = label;
    });
  }
  function watchThread(info, minSeenNo = null) {
    if (!S.watcher) return;
    const k = keyOf(info.board, info.no);
    if (load()[k]) return;
    update(t => {
      if (t[k]) return;
      let max = info.thread ? maxPostNo(info.thread) : null;
      if (minSeenNo != null) max = Math.max(max || 0, minSeenNo);
      t[k] = {
        board: info.board, no: info.no, url: info.url, jsonUrl: info.jsonUrl,
        subject: info.subject, seenNo: max, lastNo: max, unread: 0, you: 0,
        replies: info.thread ? info.thread.querySelectorAll('div.post.reply').length : 0,
        dead: false, added: Date.now(), checked: 0, lastTime: 0,
      };
      patchMeta({ lastPoll: 0 });
    });
    refreshToggles();
  }
  function unwatch(k) {
    const old = load()[k];
    if (!old) return;
    update(t => { delete t[k]; });
    refreshToggles();
    offerUndo('Unwatched.', { [k]: old });
  }
  function toggleWatch(info) {
    const k = keyOf(info.board, info.no);
    if (load()[k]) unwatch(k); else watchThread(info);
  }
  function toggleMute(k) {
    update(t => { if (t[k]) t[k].mute = !t[k].mute; });
  }
  function markAllRead() {
    const old = Object.fromEntries(Object.entries(load()).filter(([, w]) => w.unread));
    if (!Object.keys(old).length) return;
    update(t => {
      for (const k in old) {
        if (t[k]) Object.assign(t[k], { seenNo: Math.max(t[k].seenNo || 0, t[k].lastNo || 0), unread: 0, you: 0 });
      }
    });
    offerUndo('Marked as read.', old);
  }
  function watchCurrentThread(minSeenNo = null) {
    if (!here) return;
    const op = document.querySelector('div.post.op');
    const info = op ? threadInfo(op) : {
      board: here.board, no: here.no, subject: '', thread: null,
      url: `/${here.board}/${here.dir}/${here.no}.html`,
      jsonUrl: `/${here.board}/${here.dir}/${here.no}.json`,
    };
    if (info) watchThread(info, minSeenNo);
  }
  function madeSince(pending, post) {
    const made = Date.parse(post?.querySelector('.intro time')?.getAttribute('datetime'));
    return !made || made > pending.ts - 60_000;
  }
  const AUTO_DONE = 'sjtw:autoWatched';
  function autoWatchOnce(minSeenNo = null) {
    if (!here) return;
    const done = readJSON(AUTO_DONE, []);
    if (done.includes(hereKey)) return;
    writeJSON(AUTO_DONE, [...done, hereKey].slice(-300));
    watchCurrentThread(minSeenNo);
  }
  function watchOwnNewThread() {
    if (!S.autoWatchCreate || !here) return;
    const op = document.querySelector('div.thread div.post.op') || document.querySelector('div.post.op');
    if (!op || !ownPosts(here.board).has(here.no)) return;
    const made = Date.parse(op.querySelector('.intro time')?.getAttribute('datetime'));
    if (!(Date.now() - made < 10 * 60_000)) return;
    autoWatchOnce();
  }
  function landPending() {
    const pending = readJSON(PENDING, null);
    if (!pending) return;
    if (!(Date.now() - pending.ts < PENDING_MS)) return localStorage.removeItem(PENDING);
    if (!document.querySelector('div.post.op') || pending.board !== here?.board) return;
    if (pending.type === 'create') {
      const mine = pending.no ? pending.no === here.no : madeSince(pending, document.querySelector('div.post.op'));
      if (!mine) return;
      localStorage.removeItem(PENDING);
      recordOwn(here.board, here.no);
      if (S.autoWatchCreate) autoWatchOnce();
    } else if (pending.no === here.no) {
      localStorage.removeItem(PENDING);
      clearDraft(hereKey);
      const post = document.getElementById(`reply_${location.hash.slice(1)}`);
      if (post && madeSince(pending, post)) recordOwn(here.board, +location.hash.slice(1));
      if (S.autoWatchReply) watchCurrentThread();
    }
  }
  function setupAutoWatch() {
    landPending();
    watchOwnNewThread();
    let submitted = null;
    const onPosted = res => {
      const postNo = +res?.id || null;
      const board = submitted?.board || here?.board || location.pathname.split('/')[1];
      const thread = submitted ? submitted.no : here?.no;
      if (!board) return;
      if (postNo) recordOwn(board, postNo);
      if (thread && hereKey === keyOf(board, thread)) clearDraft(hereKey);
      if (!thread) {
        writeJSON(PENDING, { type: 'create', board, no: postNo, ts: Date.now() });
      } else if (S.autoWatchReply && hereKey === keyOf(board, thread)) {
        watchCurrentThread(postNo);
      }
    };
    document.addEventListener('ajax_after_post', e => { if (e.detail) onPosted(e.detail); });
    window.jQuery?.(document).on('ajax_after_post', (e, res) => { if (res) onPosted(res); });
    const notePosting = form => {
      if (!(form instanceof HTMLFormElement)) return;
      const action = form.getAttribute('action') || '';
      if (!/post\.php/i.test(action) && !form.querySelector('textarea[name="body"]')) return;
      const threadInput = form.querySelector('input[name="thread"]');
      const boardInput = form.querySelector('input[name="board"]');
      const board = boardInput?.value || here?.board || location.pathname.split('/')[1];
      if (!board) return;
      submitted = { board, no: +threadInput?.value || null };
      if (submitted.no && hereKey === keyOf(board, submitted.no)) clearDraft(hereKey);
      const { no } = submitted;
      writeJSON(PENDING, { type: no ? 'reply' : 'create', board, no, ts: Date.now() });
      if (no && S.autoWatchReply && hereKey === keyOf(board, no)) watchCurrentThread();
    };
    document.addEventListener('submit', e => notePosting(e.target), true);
    document.addEventListener('click', e => {
      const btn = e.target.closest?.('input[type="submit"], button[type="submit"], button:not([type])');
      if (btn?.form) notePosting(btn.form);
    }, true);
  }
  function drawUnreadLine(w) {
    if (w.seenNo == null) return;
    const own = ownPosts(here.board);
    const first = [...document.querySelectorAll('div.post.reply[id^="reply_"]')].find(p => {
      const no = +p.id.split('_')[1];
      return no > w.seenNo && !own.has(no);
    });
    if (!first) return;
    if (!S.unreadLine) return first;
    document.querySelectorAll('.sjtw-first-new').forEach(p => p.classList.remove('sjtw-first-new'));
    first.classList.add('sjtw-first-new');
    return first;
  }
  function followHash(firstNew) {
    const no = location.hash.slice(1);
    if (!firstNew || !/^\d+$/.test(no)) return;
    if (![no, `reply_${no}`, `op_${no}`].some(id => document.getElementById(id))) firstNew.scrollIntoView({ block: 'center' });
  }
  function markHereSeen(arrived = false) {
    if (!here || document.hidden) return;
    const w = load()[hereKey];
    if (!w) return;
    const firstNew = arrived ? drawUnreadLine(w) : null;
    if (arrived === 'load') followHash(firstNew);
    const max = maxPostNo(document);
    const caughtUp = max >= (w.lastNo || 0);
    if (max <= w.seenNo && !(caughtUp && w.unread)) return;
    update(t => {
      const cur = t[hereKey];
      if (!cur) return;
      cur.seenNo = Math.max(cur.seenNo, max);
      cur.lastNo = Math.max(cur.lastNo || 0, max);
      if (caughtUp) cur.unread = cur.you = 0;
      cur.replies = document.querySelectorAll('div.post.reply').length;
    });
  }
  let audioCtx;
  const beep = (toYou = false) => tones(toYou ? [880, 1175] : [880]);
  function tones(freqs) {
    if (navigator.userActivation && !navigator.userActivation.hasBeenActive) return;
    try {
      audioCtx ||= new AudioContext();
      audioCtx.resume();
      freqs.forEach((freq, i) => {
        const o = audioCtx.createOscillator(), g = audioCtx.createGain(), at = audioCtx.currentTime + i * 0.16;
        o.frequency.value = freq;
        g.gain.setValueAtTime(0.08, at);
        g.gain.exponentialRampToValueAtTime(0.0001, at + 0.25);
        o.connect(g).connect(audioCtx.destination);
        o.start(at);
        o.stop(at + 0.25);
      });
    } catch {  }
  }
  function notifyNew(k, w, n, you) {
    if (!S.notify || !('Notification' in window) || Notification.permission !== 'granted') return;
    try {
      const note = new Notification(`/${w.board}/ ${w.no}: ${n} new repl${n === 1 ? 'y' : 'ies'}${you ? ` (${you} to you)` : ''}`, {
        body: w.subject || '', tag: k, icon: '/favicon.ico',
      });
      note.onclick = () => {
        note.close();
        window.focus();
        if (k !== hereKey && !window.open(threadLink(w), '_blank')) location.href = threadLink(w);
      };
    } catch {  }
  }
  function tryLead() {
    const lock = readJSON(LOCK, null);
    const now = Date.now();
    const stale = !lock || now - lock.ts > LOCK_TTL;
    const steal = lock?.hidden && !document.hidden;
    if (stale || steal || lock.id === TAB_ID) {
      if (stale || steal || lock.hidden !== document.hidden || now - lock.ts > 2000) {
        writeJSON(LOCK, { id: TAB_ID, ts: now, hidden: document.hidden });
      }
      return true;
    }
    return false;
  }
  const isLeader = () => readJSON(LOCK, null)?.id === TAB_ID;
  const sleep = ms => new Promise(r => setTimeout(r, ms));
  let polling = false;
  const recordOk = () => patchMeta({ lastOk: Date.now(), lastErr: null, blocks: 0, blockedUrl: null });
  const recordErr = msg => { patchMeta({ lastErr: { msg, ts: Date.now() } }); renderStatus(); };
  let frame;
  function loadPage(url, scripts = false) {
    frame?.remove();
    const f = frame = document.createElement('iframe');
    f.id = 'sjtw-frame';
    f.tabIndex = -1;
    f.setAttribute('aria-hidden', 'true');
    if (!scripts) f.setAttribute('sandbox', 'allow-same-origin');
    f.style.cssText = scripts
      ? 'position:fixed;left:-9999px;width:800px;height:600px;border:0'
      : 'display:none';
    const path = new URL(url).pathname;
    return new Promise((resolve, reject) => {
      let waited = 0, lastTick = Date.now(), done = false;
      const finish = (fn, value) => {
        done = true;
        clearInterval(timer);
        f.remove();
        fn(value);
      };
      const tick = () => {
        if (done) return;
        waited += Math.min(5000, Date.now() - lastTick);
        lastTick = Date.now();
        let doc = null;
        try { doc = f.contentDocument; } catch {  }
        if (doc && doc.location?.pathname === path) {
          if (/^404\b/.test(doc.title)) return finish(resolve, null);
          if (doc.querySelector('div.post.op') && (doc.querySelector('footer') || doc.readyState === 'complete')) {
            return finish(resolve, parseThread(doc));
          }
          if (!scripts && doc.readyState === 'complete') {
            if (INTEGRITY.state.mode === 'blocked') return finish(reject, Object.assign(new Error('this thread needs integrity.js, which is off'), { blocked: url }));
            return finish(resolve, loadPage(url, true));
          }
        }
        if (waited > LOAD_MS) {
          const why = doc ? `thread page did not load (${doc.title || 'no title'})` : 'thread page cannot be framed';
          finish(reject, Object.assign(new Error(why), { blocked: url }));
        }
      };
      const timer = setInterval(tick, 200);
      f.addEventListener('load', tick);
      setSrc(f, url);
      document.body.append(f);
    });
  }
  let fetchOffUntil = 0;
  async function fetchPage(url) {
    if (Date.now() < fetchOffUntil) return undefined;
    const ctl = new AbortController();
    const timer = setTimeout(() => ctl.abort(), LOAD_MS);
    let status = 0;
    try {
      const res = await fetch(url, { credentials: 'same-origin', cache: 'no-store', signal: ctl.signal });
      status = res.status;
      if (new URL(res.url, location.href).origin !== location.origin) throw new Error('left the site');
      const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
      if (res.status === 404 && /^404\b/.test(doc.title)) return null;
      if (res.ok && doc.querySelector('div.post.op')) return parseThread(doc);
    } catch (e) {
      if (!navigator.onLine) throw e;
    } finally {
      clearTimeout(timer);
    }
    if ([403, 429, 503].includes(status)) fetchOffUntil = Date.now() + 10 * 60_000;
    return undefined;
  }
  function handleBlock(url, why) {
    const blocks = (loadMeta().blocks || 0) + 1;
    patchMeta({
      blocks, blockedUrl: url,
      backoffUntil: Date.now() + Math.min(BLOCK_MAX_MS, BLOCK_MS * 2 ** (blocks - 1)),
    });
    recordErr(why);
  }
  function parseThread(doc) {
    const op = doc.querySelector('div.post.op');
    return [op, ...doc.querySelectorAll('div.post.reply[id^="reply_"]')].map(el => ({
      no: +el.id.split('_')[1],
      time: Date.parse(el.querySelector('.intro time')?.getAttribute('datetime')) / 1000 || 0,
      quotes: [...el.querySelectorAll('.body a')].map(a => +a.textContent.match(/^>>(\d+)/)?.[1]).filter(Boolean),
      subject: el === op
        ? (el.querySelector('.subject')?.textContent || el.querySelector('.body')?.textContent || '')
          .replace(/\s+/g, ' ').trim().slice(0, 80)
        : '',
    }));
  }
  async function checkThread(k, w) {
    const none = { gained: 0, you: 0 };
    const targetUrl = pageUrl(w);
    if (!targetUrl) throw new Error(`${w?.url || k} is not a valid URL`);
    let posts = await fetchPage(targetUrl);
    if (posts === undefined) posts = await loadPage(targetUrl);
    recordOk();
    if (!posts) {
      update(t => {
        if (!t[k]) return;
        t[k].misses = (t[k].misses || 0) + 1;
        if (t[k].misses < 2) return;
        if (S.autoRemove404) delete t[k];
        else { t[k].dead = true; t[k].checked = Date.now(); }
      });
      refreshToggles();
      return none;
    }
    const last = posts[posts.length - 1];
    const replies = posts.length - 1;
    const known = load()[k];
    if (!known || (known.lastNo === last.no && known.replies === replies && !known.misses &&
      (known.subject || !posts[0].subject))) return none;
    const own = ownPosts(w.board);
    let gained = 0, you = 0, snapshot;
    update(t => {
      const cur = t[k];
      if (!cur) return;
      if (cur.seenNo == null) cur.seenNo = last.no;
      const fresh = posts.filter(p => p.no > cur.seenNo && !own.has(p.no));
      const quoting = fresh.filter(p => p.quotes.some(q => own.has(q))).length;
      gained = Math.max(0, fresh.length - (cur.unread || 0));
      you = Math.max(0, quoting - (cur.you || 0));
      Object.assign(cur, {
        unread: fresh.length, you: quoting, replies, checked: Date.now(),
        lastNo: last.no, lastTime: last.time * 1000, subject: cur.subject || posts[0].subject,
      });
      delete cur.misses;
      snapshot = { ...cur };
    });
    if (!snapshot || snapshot.mute || (k === hereKey && !document.hidden)) return none;
    if (S.alertYouOnly ? you : gained) notifyNew(k, snapshot, gained, you);
    return { gained, you };
  }
  const loadQuiet = () => readJSON(QUIET, {});
  function setQuiet(k, wait) {
    const watched = load();
    const q = Object.fromEntries(Object.entries(loadQuiet()).filter(([key]) => watched[key]));
    if (watched[k]) q[k] = { at: Date.now() + wait, wait, ts: Date.now() };
    writeJSON(QUIET, q);
  }
  async function poll() {
    if (polling || !S.watcher) return;
    polling = true;
    patchMeta({ lastPoll: Date.now() });
    let gained = 0, you = 0, opened = 0;
    try {
      const schedule = loadQuiet();
      const keys = Object.keys(load()).sort((a, b) => (schedule[a]?.at || 0) - (schedule[b]?.at || 0));
      for (const k of keys) {
        const q = loadQuiet()[k];
        if (q && Date.now() < q.at - 1000) continue;
        if (opened) await sleep(GAP_MS);
        if (!isLeader()) break;
        const w = load()[k];
        if (!w || w.dead) continue;
        if (k === hereKey && !document.hidden && !w.unread) continue;
        opened++;
        try {
          const found = await checkThread(k, w);
          gained += found.gained;
          you += found.you;
          const cur = load()[k];
          const same = cur && cur.lastNo === w.lastNo && cur.replies === w.replies && !cur.misses;
          setQuiet(k, cur?.misses ? MISS_MS : same ? Math.min(QUIET_MAX_MS, (q?.wait || CHECK_SECS * 1000) * 2) : CHECK_SECS * 1000);
        } catch (e) {
          console.warn('[thread watcher] check failed', k, e);
          setQuiet(k, Math.min(BLOCK_MAX_MS, Math.max(BLOCK_MS, (q?.wait || 0) * 2)));
          if (e.blocked && navigator.onLine) {
            handleBlock(e.blocked, e.message);
            break;
          }
          recordErr(navigator.onLine ? (e.message || 'request failed') : 'offline');
        }
      }
    } finally {
      polling = false;
      panel.classList.remove('busy');
      renderStatus();
    }
    if (S.sound && (S.alertYouOnly ? you : gained)) beep(you > 0);
  }
  function forcePoll() {
    localStorage.removeItem(QUIET);
    patchMeta({ lastPoll: 0, backoffUntil: 0 });
    if (tryLead()) poll();
  }
  const css = `
    #sjtw { position: fixed; right: 12px; top: 12px;
      z-index: 100; min-width: 160px;
      padding: 0 3px 5px; border: 1px solid; box-sizing: border-box; }
    #sjtw.dragging { opacity: .85; }
    #sjtw .sjtw-head { position: relative; display: flex; align-items: center; gap: 3px; padding: 2px 0 3px; font-weight: bold;
      cursor: move; user-select: none; touch-action: none; white-space: nowrap; }
    #sjtw.locked .sjtw-head { cursor: pointer; }
    #sjtw .sjtw-title { flex: 1; text-align: center; overflow: hidden; text-overflow: ellipsis; }
    #sjtw .sjtw-btn { cursor: pointer; opacity: .65; font-weight: normal; padding: 0 1px; }
    #sjtw .sjtw-btn:hover { opacity: 1; }
    #sjtw.err .sjtw-title::after { content: ' \\26A0'; }
    #sjtw .sjtw-notice { display: block; text-align: center; font-weight: bold; }
    #sjtw [hidden], #sjtw.collapsed .sjtw-list, #sjtw.collapsed .sjtw-undo, #sjtw.collapsed .sjtw-foot { display: none; }
    #sjtw .sjtw-foot { display: none; text-align: center; white-space: nowrap; }
    #sjtw.status:not(.collapsed) .sjtw-foot { display: block; }
    #sjtw .sjtw-foot input { margin: 0; vertical-align: middle; }
    #sjtw .sjtw-gear, #sjtw .sjtw-readall { visibility: hidden; }
    #sjtw .sjtw-readall { position: absolute; right: 1.7em; }
    #sjtw .sjtw-head:hover .sjtw-btn, #sjtw .sjtw-btn:focus-visible { visibility: visible; }
    @media (hover: none) { #sjtw .sjtw-btn { visibility: visible; } }
    #sjtw .sjtw-reload { display: flex; }
    #sjtw .sjtw-reload g { transform-origin: 8px 8px; }
    #sjtw .sjtw-reload g path:first-child { stroke: var(--sjtw-bg, #fff); }
    #sjtw .sjtw-reload g path:last-child { fill: var(--sjtw-bg, #fff); }
    #sjtw.busy .sjtw-reload g { animation: sjtw-spin 1s linear infinite; }
    @keyframes sjtw-spin { to { transform: rotate(360deg); } }
    #sjtw .sjtw-undo { text-align: center; }
    #sjtw.collapsed { padding-bottom: 0; }
    #sjtw .sjtw-list { list-style: none; margin: 0; padding: 0; max-height: 50vh; overflow-y: auto; }
    #sjtw .sjtw-list li { display: flex; gap: 4px; align-items: baseline; white-space: nowrap; }
    #sjtw .sjtw-list li { position: relative; }
    #sjtw .sjtw-mute { position: absolute; right: 0; top: 0; bottom: 0; display: flex; align-items: center; padding: 0 2px;
      background: var(--sjtw-bg); cursor: pointer; visibility: hidden; }
    #sjtw .sjtw-mute path { opacity: .65; }
    #sjtw .sjtw-mute:hover path { opacity: 1; }
    #sjtw .sjtw-mute .off { display: none; }
    #sjtw li.muted .sjtw-mute .on { display: none; }
    #sjtw li.muted .sjtw-mute .off { display: inline; }
    #sjtw li.muted .sjtw-mute { position: static; margin-left: auto; background: none; }
    #sjtw li:hover .sjtw-mute, #sjtw li.muted .sjtw-mute, #sjtw .sjtw-mute:focus-visible { visibility: visible; }
    #sjtw li.dead .sjtw-mute { display: none; }
    @media (hover: none) { #sjtw .sjtw-mute { visibility: visible; position: static; margin-left: auto; background: none; } }
    #sjtw .sjtw-list li.flash { animation: sjtw-flash 2.5s ease-out; }
    @keyframes sjtw-flash { from { background: rgba(255,190,0,.55); } to { background: transparent; } }
    #sjtw .sjtw-x { cursor: pointer; }
    #sjtw .sjtw-link { flex: 0 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; text-decoration: none; }
    #sjtw li.unread .sjtw-link { font-weight: bold; }
    #sjtw li.dead .sjtw-link { text-decoration: line-through; }
    #sjtw .sjtw-empty { opacity: .7; text-align: center; font-style: italic; }
    @media (prefers-reduced-motion: reduce) { #sjtw * { animation: none !important; } }
    .sjtw-first-new { box-shadow: 0 -2px 0 #d00 !important; }
    .sjtw-pick-link.sjtw-on { font-weight: bold; }
    .sjtw-pick { display: none; margin: 0 3px 0 0; vertical-align: middle; cursor: pointer; }
    body.sjtw-massmode .sjtw-pick { display: inline-block; }
    .sjtw-cq, .sjtw-guide, .sjtw-guide div, .sjtw-menu, .sjtw-menu div { float: none; text-align: left; }
    .sjtw-guide div { padding-left: 0; }
    #sjtw-gallery { position: fixed !important; top: 0 !important; right: 0 !important; bottom: 0 !important;
      left: 0 !important; width: 100% !important; height: 100% !important; max-width: none !important;
      max-height: none !important; margin: 0 !important; padding: 0 !important; border: 0 !important;
      box-sizing: border-box; flex-direction: column; background: #111; color: #eee; font: 13px sans-serif;
      outline: none; transform: none; filter: none; overscroll-behavior: contain; }
    #sjtw-gallery[open] { display: flex; }
    #sjtw-gallery::backdrop { background: #111; }
    .sjtw-gmedia img.sjtw-gthumb { min-width: min(60vmin, 100%); height: auto; }
    .sjtw-gmedia { position: relative; }
    .sjtw-gframe { display: block; width: calc(100vw - 110px); height: calc(100vh - 130px); border: 0; background: #111;
      color-scheme: dark; }
    .sjtw-gcover { position: absolute; inset: 0; }
    .sjtw-gnote { position: absolute; left: 50%; bottom: 10px; transform: translateX(-50%); padding: 4px 10px;
      background: rgba(0, 0, 0, .7); border-radius: 4px; white-space: nowrap; }
    .sjtw-galopen body { visibility: hidden !important; } 
    #sjtw-gallery a { color: #9cf; }
    .sjtw-gbar { display: flex; align-items: center; gap: 10px; padding: 6px 10px; white-space: nowrap; }
    .sjtw-gname { overflow: hidden; text-overflow: ellipsis; max-width: 45vw; }
    .sjtw-gsp { flex: 1; }
    .sjtw-gdl, .sjtw-gx { font-size: 18px; line-height: 1; text-decoration: none; }
    .sjtw-gstage { position: relative; flex: 1; min-height: 0; display: flex; align-items: center; justify-content: center; }
    .sjtw-gmedia { display: flex; max-width: calc(100% - 110px); max-height: 100%; }
    .sjtw-gmedia img, .sjtw-gmedia video { max-width: 100%; max-height: calc(100vh - 130px); object-fit: contain; }
    .sjtw-gprev, .sjtw-gnext { position: absolute; top: 0; bottom: 0; width: 55px; display: flex; align-items: center;
      justify-content: center; font-size: 42px; text-decoration: none; color: #fff !important; opacity: .45; }
    .sjtw-gprev { left: 0; } .sjtw-gnext { right: 0; }
    .sjtw-gprev:hover, .sjtw-gnext:hover { opacity: 1; background: rgba(255, 255, 255, .05); }
    .sjtw-gstrip { position: relative; flex: none; display: flex; align-items: center; gap: 4px; box-sizing: border-box; height: 78px;
      padding: 4px 10px; overflow-x: auto; overflow-y: hidden; }
    .sjtw-gstrip img { height: 56px; width: auto; flex: none; opacity: .5; cursor: pointer; border: 2px solid transparent; }
    .sjtw-gstrip img.on { opacity: 1; border-color: #9cf; }
    .sjtw-flashpost { animation: sjtw-flashpost 1.4s ease-out 1; }
    @keyframes sjtw-flashpost { from { outline: 3px solid #e8b000; } to { outline: 3px solid transparent; } }
    .sjtw-integ { margin-left: 6px; font-size: .8em; opacity: .75; white-space: nowrap; }
    .sjtw-integ.warn { color: #d00; opacity: 1; }
    #sjtw-get { position: fixed; left: 8px; bottom: 8px; z-index: 9998; max-width: 250px; padding: 3px 8px 4px;
      border: 1px solid; font-size: 11px; line-height: 1.45; box-shadow: 0 1px 4px rgba(0, 0, 0, .2); }
    #sjtw-get .sjtw-gh { font-weight: bold; cursor: pointer; user-select: none; }
    #sjtw-get .sjtw-gm { opacity: .75; }
    #sjtw-get b, #sjtw-get .sjtw-gn { font-variant-numeric: tabular-nums; }
    #sjtw-get .sjtw-gleft { color: #d00; font-weight: bold; }
    #sjtw-get.near { border-color: #d00; }
    #sjtw-get.got { animation: sjtw-getflash 1s ease-in-out 3; }
    @keyframes sjtw-getflash { 50% { box-shadow: 0 0 0 3px #e8b000; } }
    @media (prefers-reduced-motion: reduce) { #sjtw-get { animation: none !important; } }
    .sjtw-nowatch #sjtw, .sjtw-nowatch .sjtw-toggle, .sjtw-nocmenu .sjtw-cbtn { display: none !important; }
    .sjtw-cq { margin: 2px 0; padding-left: 0; font-size: .85em; }
    .sjtw-cq > * + * { margin-left: .6em; }
    th > .sjtw-cq { display: flex; flex-direction: column; align-items: center; gap: 1px; margin: 4px 0 0;
      padding-top: 3px; border-top: 1px solid rgba(128, 128, 128, .4); font-size: .75em; font-weight: normal;
      line-height: 1.3; white-space: nowrap; opacity: .8; }
    th > .sjtw-cq > * + * { margin-left: 0; }
    th > .sjtw-cq:hover { opacity: 1; }
    .sjtw-fw { position: relative; display: block; max-width: 100%; }
    .sjtw-fw > input { vertical-align: top; }
    .sjtw-eo { position: absolute; z-index: 1; display: flex; align-items: center; padding: 0 .5em 0 .4em;
      font-size: .75em; line-height: 1; white-space: nowrap; }
    .sjtw-eolink { opacity: .65; transition: opacity .15s; }
    .sjtw-fw:hover .sjtw-eolink, .sjtw-fw:focus-within .sjtw-eolink { opacity: 1; }
    .sjtw-menu { position: absolute; top: calc(100% + 3px); right: 0; z-index: 50; min-width: 9em; padding: 2px 0;
      border: 1px solid; box-shadow: 0 2px 6px rgba(0, 0, 0, .25); font-size: 1.3333em; line-height: 1.35;
      text-align: left; cursor: default; }
    .sjtw-mi { padding: 1px 10px 1px 4px; white-space: nowrap; cursor: pointer; }
    .sjtw-mi::before { content: ''; display: inline-block; width: 1.2em; }
    .sjtw-mi.sjtw-on::before { content: '✓'; }
    .sjtw-mi:hover { background: rgba(128, 128, 128, .25); }
    form[name="postcontrols"] .delete { position: relative; z-index: 50; }
    .sjtw-guide { margin-top: 3px; padding: 3px 5px; border: 1px solid; box-sizing: border-box; font-size: .9em;
      max-height: 200px; overflow-y: auto; max-width: 520px; }
    .sjtw-wf details { margin: 4px 0; }
    .sjtw-wf summary { cursor: pointer; font-weight: bold; }
    .sjtw-wf p { margin: 4px 0; }
    .sjtw-wfbody { max-height: 240px; overflow-y: auto; margin-top: 3px; }
    .sjtw-wft { width: 100%; border-collapse: collapse; font-size: .9em; }
    .sjtw-wft th, .sjtw-wft td { text-align: left; vertical-align: top; padding: 1px 6px 1px 0;
      border-bottom: 1px solid rgba(128, 128, 128, .35); }
    .sjtw-wft tr[hidden] { display: none; }
    .sjtw-gins.sjtw-on { font-weight: bold; }
    .sjtw-gsearch { display: block; width: 100%; box-sizing: border-box; margin: 0 0 3px; }
    .sjtw-grow { display: flex; gap: 10px; padding: 1px 0; }
    .sjtw-grow > div { flex: 0 0 10em; min-width: 0; overflow-wrap: anywhere; }
    .sjtw-grow a { font-family: monospace; }
    #sjtw-idmenu { position: fixed; z-index: 100; padding: 3px 8px; border: 1px solid; box-sizing: border-box;
      white-space: nowrap; max-width: calc(100vw - 8px); }
    .sjtw-cbtn { cursor: pointer; user-select: none; display: inline-block; margin-left: 12px !important; padding: 0 4px; }
    #sjtw-cmenu { z-index: 100; }
    #sjtw-hidbar { position: fixed; left: 50%; transform: translateX(-50%); bottom: 8px; z-index: 100; border: 1px solid; padding: 2px 8px; }
    .poster_id { cursor: pointer; }
    #sjtw-mass { position: fixed; left: 50%; bottom: 12px; transform: translateX(-50%); z-index: 100;
      padding: 3px 8px; border: 1px solid; white-space: nowrap; box-sizing: border-box; max-width: calc(100vw - 24px); }
    #sjtw-mass[hidden] { display: none; }
    .sjtw-modal { position: fixed; inset: 0; z-index: 10000; background: rgba(0,0,0,.4);
      display: flex; align-items: center; justify-content: center; padding: 16px; }
    .sjtw-dialog { width: 360px; max-width: 100%; max-height: 90vh; overflow-y: auto; padding: 8px 12px;
      border: 1px solid; box-sizing: border-box; }
    .sjtw-dialog.sjtw-embedded { width: auto; max-width: 420px; max-height: none; overflow: visible;
      padding: 0; border: 0; background: none; color: inherit; }
    .sjtw-embedded h3 { text-align: left; font-size: .9em; }
    .sjtw-dialog h3 { margin: 0 0 8px; text-align: center; font-size: 1.1em; }
    .sjtw-dialog fieldset { border: 1px solid; border-color: inherit; margin: 0 0 8px; padding: 4px 8px; }
    .sjtw-dialog legend { font-weight: bold; padding: 0 4px; }
    .sjtw-dialog .sjtw-section > legend { font-size: 1.1em; }
    .sjtw-dialog .sjtw-section fieldset:last-child { margin-bottom: 0; }
    .sjtw-dialog label { display: flex; align-items: center; gap: 6px; margin: 3px 0; }
    .sjtw-dialog label.num { justify-content: space-between; }
    .sjtw-dialog input[type=number] { width: 70px; }
    .sjtw-dialog .sjtw-tools { display: flex; flex-wrap: wrap; gap: 6px; }
    .sjtw-dialog .sjtw-actions { display: flex; gap: 6px; margin-top: 4px; }
    .sjtw-dialog .sjtw-actions .spacer { flex: 1; }
    .sjtw-dialog button { cursor: pointer; }
    .sjtw-dialog .sjtw-credits { margin-top: 8px; padding-top: 6px; border-top: 1px solid; border-color: inherit;
      font-size: .85em; opacity: .75; overflow-wrap: anywhere; }
    .sjtw-dialog .sjtw-hint { font-size: .9em; opacity: .7; margin: -2px 0 4px 22px; }
  `;
  function themeColors() {
    const solid = c => c && c !== 'transparent' && !/^rgba\(.*,\s*0\)$/.test(c);
    let el = document.querySelector('div.post.reply:not(.highlighted)'), probe = null;
    if (!el) {
      probe = el = document.createElement('div');
      el.className = 'post reply sjtw-probe';
      el.style.cssText = 'position:absolute;left:-9999px;top:0;visibility:hidden';
      document.body.append(el);
    }
    const cs = getComputedStyle(el), body = getComputedStyle(document.body);
    const bg = [cs.backgroundColor, body.backgroundColor].find(solid) || '#d6daf0';
    const border = [cs.borderRightColor, cs.borderBottomColor].find(c => solid(c) && c !== cs.color) || '#b7c5d9';
    const color = cs.color || body.color;
    probe?.remove();
    const rgb = bg.match(/\d+(\.\d+)?/g);
    const dark = !bg.startsWith('#') && rgb && (0.299 * rgb[0] + 0.587 * rgb[1] + 0.114 * rgb[2]) / 255 < 0.5;
    return { bg, border, color, scheme: dark ? 'dark' : 'light' };
  }
  let panel, theme;
  function applyTheme() {
    theme = themeColors();
    Object.assign(panel.style, { background: theme.bg, borderColor: theme.border, color: theme.color });
    panel.style.setProperty('--sjtw-bg', theme.bg);
    panel.style.colorScheme = theme.scheme;
    const ff = document.getElementById('sjtw-fontfix');
    const fix = theme.scheme === 'dark' ? 'form textarea[name="body"] { font: 13.3333px monospace !important; }' : '';
    if (ff && ff.textContent !== fix) ff.textContent = fix;
    const bar = document.getElementById('sjtw-mass');
    if (bar) Object.assign(bar.style, themeStyle());
    const dialog = document.querySelector('.sjtw-dialog:not(.sjtw-embedded)');
    if (dialog) Object.assign(dialog.style, themeStyle());
    document.querySelectorAll('.sjtw-guide, #sjtw-idmenu, #sjtw-get').forEach(el => Object.assign(el.style, themeStyle()));
    document.querySelectorAll('#sjtw-hidbar').forEach(el => Object.assign(el.style, themeStyle()));
  }
  const themeStyle = () => ({ background: theme.bg, borderColor: theme.border, color: theme.color, colorScheme: theme.scheme });
  function asButton(el, fn) {
    el.tabIndex = 0;
    el.setAttribute('role', 'button');
    if (el.title) el.setAttribute('aria-label', el.title);
    el.addEventListener('click', fn);
    el.addEventListener('keydown', e => {
      if (e.key !== 'Enter' && e.key !== ' ') return;
      e.preventDefault();
      fn(e);
    });
  }
  function buildPanel() {
    const style = document.createElement('style');
    style.textContent = css;
    document.head.append(style);
    const fontFix = document.createElement('style');
    fontFix.id = 'sjtw-fontfix';
    document.head.append(fontFix);
    panel = document.createElement('div');
    panel.id = 'sjtw';
    applyTheme();
    panel.innerHTML = `
      <div class="sjtw-head">
        <span class="sjtw-btn sjtw-gear" title="Settings">⚙</span>
        <span class="sjtw-title" title="Soyjak Party Enhancer v${VERSION}"></span>
        <span class="sjtw-btn sjtw-readall" title="Mark all as read" hidden>✓</span>
        <span class="sjtw-btn sjtw-reload" title="Refresh"><svg viewBox="0 0 16 16" width="1.15em" height="1.15em">
          <rect width="16" height="16" rx="3" fill="currentColor" opacity=".75"/>
          <g><path d="M11.5 8a3.5 3.5 0 1 1-1.2-2.64" fill="none" stroke="#fff" stroke-width="1.8"/>
          <path d="M12.6 3v4.4H8.2z" fill="#fff"/></g></svg></span>
      </div>
      <a class="sjtw-notice" target="_blank" rel="noopener" hidden>Load failed: click to open thread</a>
      <ul class="sjtw-list"></ul>
      <div class="sjtw-undo" hidden><span></span> [<a href="javascript:void(0)">Undo</a>]</div>
      <div class="sjtw-foot">[<a href="javascript:void(0)" class="sjtw-refresh">Update</a>]
        (<label><input type="checkbox" class="sjtw-auto"> Auto</label>) <span class="sjtw-timer"></span></div>`;
    document.body.append(panel);
    applyAppearance();
    applyUI();
    const head = panel.querySelector('.sjtw-head');
    head.addEventListener('pointerdown', e => {
      if (e.button !== 0 || e.target.closest('.sjtw-btn')) return;
      const r = panel.getBoundingClientRect();
      const dx = e.clientX - r.left, dy = e.clientY - r.top;
      const sx = e.clientX, sy = e.clientY;
      let moved = false, slid = false;
      head.setPointerCapture(e.pointerId);
      const onMove = ev => {
        if (!moved && Math.hypot(ev.clientX - sx, ev.clientY - sy) < 4) return;
        if (S.lockPanel) { slid = true; return; }
        moved = true;
        panel.classList.add('dragging');
        setPanelXY(ev.clientX - dx, ev.clientY - dy);
      };
      const onUp = () => {
        head.removeEventListener('pointermove', onMove);
        head.removeEventListener('pointerup', onUp);
        head.removeEventListener('pointercancel', onUp);
        panel.classList.remove('dragging');
        if (moved) {
          const p = panel.getBoundingClientRect();
          pos = anchor(p.left, p.top);
          placePanel();
          saveUI({ ...loadUI(), pos });
        } else if (!slid) {
          toggleCollapsed();
        }
      };
      head.addEventListener('pointermove', onMove);
      head.addEventListener('pointerup', onUp);
      head.addEventListener('pointercancel', onUp);
    });
    const title = panel.querySelector('.sjtw-title');
    title.tabIndex = 0;
    title.setAttribute('role', 'button');
    title.addEventListener('keydown', e => {
      if (e.key !== 'Enter' && e.key !== ' ') return;
      e.preventDefault();
      toggleCollapsed();
    });
    window.addEventListener('resize', placePanel);
    const refresh = () => {
      document.getElementById('update_thread')?.click();
      panel.classList.add('busy');
      forcePoll();
      if (!polling) panel.classList.remove('busy');
    };
    const reload = panel.querySelector('.sjtw-reload');
    asButton(reload, refresh);
    reload.addEventListener('pointerenter', () => { reload.title = `Refresh (${statusText(true) || 'auto-check is off'})`; });
    panel.querySelector('.sjtw-refresh').addEventListener('click', refresh);
    panel.querySelector('.sjtw-auto').addEventListener('change', e => {
      const site = siteUpdater();
      if (!site) saveSettings({ ...S, live: e.target.checked });
      else if (site.auto.checked !== e.target.checked) site.auto.click();
      renderStatus();
    });
    asButton(panel.querySelector('.sjtw-gear'), openSettings);
    asButton(panel.querySelector('.sjtw-readall'), markAllRead);
  }
  let undoTimer;
  function offerUndo(text, entries) {
    const line = panel.querySelector('.sjtw-undo');
    const done = () => { line.hidden = true; placePanel(); };
    line.querySelector('span').textContent = text;
    line.querySelector('a').onclick = () => {
      clearTimeout(undoTimer);
      update(t => {
        for (const [k, w] of Object.entries(entries)) {
          t[k] = { ...(t[k] || w), seenNo: w.seenNo, lastNo: w.lastNo, unread: w.unread, you: w.you };
        }
      });
      refreshToggles();
      done();
    };
    line.hidden = false;
    placePanel();
    clearTimeout(undoTimer);
    undoTimer = setTimeout(done, UNDO_MS);
  }
  function toggleCollapsed() {
    saveUI({ ...loadUI(), collapsed: !panel.classList.contains('collapsed') });
    applyUI();
  }
  function applyUI() {
    const ui = loadUI();
    panel.classList.toggle('collapsed', !!ui.collapsed);
    panel.querySelector('.sjtw-title').setAttribute('aria-expanded', String(!ui.collapsed));
    renderHead();
    pos = ui.pos && 'x' in ui.pos ? ui.pos : null;
    if (pos) placePanel(); else defaultPosition();
  }
  function applyFeatureClasses() {
    const root = document.documentElement.classList;
    root.toggle('sjtw-nowatch', !S.watcher && !!optionsForm);
    root.toggle('sjtw-nocmenu', !S.catalogMenu);
  }
  function applyAppearance() {
    panel.style.maxWidth = `min(${S.width}px, calc(100vw - 24px))`;
    panel.style.fontSize = `${S.fontSize}px`;
    panel.classList.toggle('status', S.showStatus);
    panel.classList.toggle('locked', S.lockPanel);
    applyFeatureClasses();
    placePanel();
  }
  let pos = null;
  const viewWidth = () => document.documentElement.clientWidth || window.innerWidth;
  const clamp = (v, max) => Math.min(Math.max(0, v), Math.max(0, max));
  function anchor(left, top) {
    const gapRight = viewWidth() - left - panel.offsetWidth;
    return gapRight < left ? { x: gapRight, y: top, right: true } : { x: left, y: top, right: false };
  }
  function setPanelXY(x, y, right = false) {
    x = `${clamp(x, viewWidth() - panel.offsetWidth)}px`;
    y = `${clamp(y, window.innerHeight - panel.offsetHeight)}px`;
    Object.assign(panel.style, { left: right ? 'auto' : x, right: right ? x : 'auto', top: y, bottom: 'auto' });
  }
  function placePanel() {
    if (pos && !panel.classList.contains('dragging')) setPanelXY(pos.x, pos.y, pos.right);
  }
  const EDGE_GAP = 12;
  function defaultPosition() {
    const bar = document.querySelector('.boardlist:not(.bottom)');
    let barBottom = 0;
    if (bar) {
      barBottom = /fixed|sticky/.test(getComputedStyle(bar).position)
        ? bar.getBoundingClientRect().bottom
        : bar.offsetTop + bar.offsetHeight;
    }
    Object.assign(panel.style, {
      left: '', bottom: '', right: `${EDGE_GAP}px`,
      top: `${Math.max(EDGE_GAP, Math.round(barBottom) + 8)}px`,
    });
  }
  function resetPosition() {
    pos = null;
    saveUI({ ...loadUI(), pos });
    defaultPosition();
  }
  const SORTERS = {
    unread: ([, a], [, b]) => (b.unread > 0) - (a.unread > 0) || a.dead - b.dead || b.added - a.added,
    activity: ([, a], [, b]) => a.dead - b.dead || (b.lastTime || b.added) - (a.lastTime || a.added),
    added: ([, a], [, b]) => b.added - a.added,
    board: ([, a], [, b]) => a.board.localeCompare(b.board) || a.no - b.no,
  };
  function ago(ms) {
    const s = Math.max(0, Math.round((Date.now() - ms) / 1000));
    if (s < 60) return `${s}s ago`;
    if (s < 3600) return `${Math.floor(s / 60)}m ago`;
    if (s < 86400) return `${Math.floor(s / 3600)}h ago`;
    return `${Math.floor(s / 86400)}d ago`;
  }
  function renderHead() {
    const count = panel.classList.contains('collapsed') && totalUnreadCache;
    panel.querySelector('.sjtw-title').textContent = `Thread Watcher${count ? ` (${count})` : ''}`;
  }
  const rows = new Map();
  function makeRow(k) {
    const row = document.createElement('li');
    const x = document.createElement('span');
    x.className = 'sjtw-x';
    x.textContent = '×';
    x.title = 'Unwatch';
    asButton(x, () => unwatch(k));
    const mute = document.createElement('span');
    mute.className = 'sjtw-mute';
    mute.innerHTML = `<svg viewBox="0 0 16 16" width="1em" height="1em" fill="none" stroke="currentColor" stroke-width="1.5">
      <path d="M2 6h2.5L8 3v10L4.5 10H2z" fill="currentColor"/>
      <path class="on" d="M10.5 5.5a3.5 3.5 0 0 1 0 5M12.5 3.5a6.4 6.4 0 0 1 0 9"/><path class="off" d="M10.5 6l4 4M14.5 6l-4 4"/></svg>`;
    asButton(mute, () => toggleMute(k));
    const link = document.createElement('a');
    link.className = 'sjtw-link';
    row.addEventListener('pointerenter', () => {
      const w = load()[k];
      if (!w) return;
      const checked = loadQuiet()[k]?.ts || w.checked;
      link.title = `${w.subject || `No.${w.no}`}\n${w.replies} replies` +
        (w.you ? ` · ${w.you} to you` : '') +
        (w.lastTime ? ` · last post ${ago(w.lastTime)}` : '') +
        (checked ? ` · checked ${ago(checked)}` : '');
    });
    row.addEventListener('animationend', () => row.classList.remove('flash'));
    row.append(x, link, mute);
    return row;
  }
  const sorted = t => Object.entries(t).sort(SORTERS[S.sort] || SORTERS.added);
  let lastUnread = null;
  let activeCount = 0, totalUnreadCache = 0;
  function render() {
    if (!panel) return;
    const list = sorted(load());
    activeCount = list.filter(([, w]) => !w.dead).length;
    totalUnreadCache = list.reduce((s, [, w]) => s + (w.dead ? 0 : w.unread), 0);
    renderHead();
    panel.querySelector('.sjtw-readall').hidden = !totalUnreadCache;
    const body = panel.querySelector('.sjtw-list');
    const wanted = list.map(([k, w]) => {
      if (!rows.has(k)) rows.set(k, makeRow(k));
      const row = rows.get(k), link = row.querySelector('.sjtw-link'), mute = row.lastChild, fresh = w.unread && !w.dead;
      row.classList.toggle('muted', !!w.mute);
      mute.title = w.mute ? 'Unmute' : 'Mute alerts for this thread';
      mute.setAttribute('aria-label', mute.title);
      row.classList.toggle('unread', !!fresh);
      row.classList.toggle('dead', !!w.dead);
      if (lastUnread && w.unread > (lastUnread[k] ?? 0)) row.classList.add('flash');
      link.href = threadLink(w);
      const text = `${fresh ? `(${w.unread}) ${w.you ? '(You) ' : ''}` : ''}/${w.board}/ - ${w.subject || `No.${w.no}`}`;
      if (link.textContent !== text) link.textContent = text;
      return row;
    });
    if (!wanted.length) {
      const d = document.createElement('li');
      d.className = 'sjtw-empty';
      d.textContent = 'Click [Watch] on a thread to add it.';
      wanted.push(d);
    }
    const watched = new Set(list.map(([k]) => k));
    for (const k of rows.keys()) if (!watched.has(k)) rows.delete(k);
    [...body.children].forEach(el => { if (!wanted.includes(el)) el.remove(); });
    wanted.forEach((el, i) => { if (body.children[i] !== el) body.insertBefore(el, body.children[i] || null); });
    lastUnread = Object.fromEntries(list.map(([k, w]) => [k, w.unread]));
    applyTitle(totalUnreadCache);
    placePanel();
  }
  function siteUpdater() {
    const secs = document.getElementById('update_secs');
    const auto = document.getElementById('auto_update_status');
    const link = document.getElementById('update_thread');
    return secs && auto && link && auto.checked && !auto.disabled ? { secs, auto, link } : null;
  }
  let followed;
  function followUpdater() {
    const site = siteUpdater();
    if (!site || site.secs === followed) return;
    followed = site.secs;
    let prev = '';
    new MutationObserver(() => {
      const text = site.secs.textContent;
      const fired = /^updating/i.test(text) && text !== prev;
      prev = text;
      renderStatus();
      if (!fired || !S.watcher || !S.live || (loadMeta().backoffUntil || 0) > Date.now()) return;
      if (!document.hidden) writeJSON(LOCK, { id: TAB_ID, ts: Date.now(), hidden: false });
      if (tryLead() && navigator.onLine) poll();
    }).observe(site.secs, { childList: true, characterData: true, subtree: true });
    site.auto.addEventListener('change', renderStatus);
  }
  function statusText(long = false) {
    const meta = loadMeta();
    const now = Date.now();
    const wait = ms => Math.max(0, Math.ceil((ms - now) / 1000));
    const site = siteUpdater();
    const err = long && meta.lastErr ? `, last error: ${meta.lastErr.msg}` : '';
    if (!navigator.onLine) return 'offline';
    if (meta.backoffUntil > now) return (long ? `retrying in ${wait(meta.backoffUntil)}s` : `retry ${wait(meta.backoffUntil)}`) + err;
    if (site) return long ? `follows this page's updater: ${site.secs.textContent}` + err : site.secs.textContent;
    if (!S.live || !activeCount) return '';
    const secs = wait((meta.lastPoll || 0) + CHECK_SECS * 1000);
    return long ? `next check in ${secs}s` + err : String(secs);
  }
  function renderStatus() {
    const meta = loadMeta();
    const site = siteUpdater();
    const el = panel.querySelector('.sjtw-timer');
    const text = statusText(), tip = meta.lastErr ? `v${VERSION} ${meta.lastErr.msg}` : `v${VERSION}`;
    if (el.textContent !== text) el.textContent = text;
    if (el.title !== tip) el.title = tip;
    const auto = panel.querySelector('.sjtw-auto'), autoOn = site ? site.auto.checked : S.live;
    if (auto.checked !== autoOn) auto.checked = autoOn;
    panel.classList.toggle('err', !!meta.lastErr && Date.now() - meta.lastErr.ts < 120_000);
    const notice = panel.querySelector('.sjtw-notice');
    notice.hidden = !(meta.blocks && meta.blockedUrl);
    if (!notice.hidden && notice.getAttribute('href') !== meta.blockedUrl) notice.href = meta.blockedUrl;
  }
  const BADGE_RE = /^★\d+ /;
  function applyTitle(total) {
    const base = document.title.replace(BADGE_RE, '');
    const want = S.watcher && S.titleBadge && total ? `★${total} ${base}` : base;
    if (document.title !== want) document.title = want;
  }
  function createSettingsForm(embedded, close) {
    const holder = document.createElement('div');
    holder.innerHTML = `
      <form class="sjtw-dialog${embedded ? ' sjtw-embedded' : ''}">
        <h3>Soyjak Party Enhancer settings<small style="opacity:.6;font-weight:normal">v${VERSION}</small></h3>
        <fieldset><legend>Enhancements</legend>
          <label><input type="checkbox" name="quoteButtons"> Quote buttons [&gt;] [&lt;] [^]</label>
          <div class="sjtw-hint">Replaces [Quote] on thread pages and adds the same three under the "Comment" label. On a post they quote its text (or the part you selected); there they put the character in front of every line of what you typed (or just the selected part). Turning this off brings [Quote] back after a reload.</div>
          <label><input type="checkbox" name="commentGuides"> Formatting and emoji guides by the comment box</label>
          <label><input type="checkbox" name="gallery"> Image gallery</label>
          <div class="sjtw-hint">[Gallery] on a thread's first post (or Alt+G on any page with posts) shows every image and video full-screen. Left and right arrows or the side arrows to flip, Home and End for the first and last, Esc or a click beside the picture to close. Click a thumbnail in the strip to jump to it, and the post number to go to that post.</div>
          <label><input type="checkbox" name="followNew"> Follow new posts</label>
          <div class="sjtw-hint">When you are at the bottom of a thread, the page scrolls along as new posts come in. Scroll up and it stops; it never moves while you are selecting text.</div>
          <label><input type="checkbox" name="emailOptions"> Posting options menu in the email field</label>
          <label><input type="checkbox" name="coverPassword"> Hide the posting password</label>
          <div class="sjtw-hint">Shows dots instead of the password in the posting form, like the delete form does. Use your browser's eye button to see it.</div>
          <label><input type="checkbox" name="saveDraft"> Keep unsent replies as drafts</label>
          <label><input type="checkbox" name="markYou"> Add (You) to quotes of your posts</label>
          <label><input type="checkbox" name="catalogSiteFilters"> Apply the site's filters to the catalog</label>
          <div class="sjtw-hint">The site's Filters tab only works on the index and in threads. This also hides catalog threads you hid with "Hide post" and threads matching your Comment or Subject filters (plain text or regex, ignoring capitals). Name, tripcode, ID, filename and file hash filters are matched against each thread's OP, read from the board's catalog data.</div>
          <label><input type="checkbox" name="catalogMenu"> Thread menu (&#9654;) on catalog threads</label>
          <div class="sjtw-hint">Watch, hide, filter by filename or file hash, and archive a thread from the catalog.</div>
        </fieldset>
        <fieldset><legend>Posting</legend>
          <label><input type="checkbox" name="stripMeta"> Strip metadata from attached images</label>
          <div class="sjtw-hint">JPEG, PNG, WebP and GIF files lose their EXIF (camera, GPS location, dates), XMP, IPTC, comments and text data the moment you add them, by the file picker, drag and drop or paste. The picture itself is not re-compressed and animation is kept. A JPEG keeps only which way up it goes, so phone photos don't turn sideways. HEIC/AVIF (some phone photos) and other formats are left untouched — convert them to JPEG first if you need them scrubbed.</div>
          <label><input type="checkbox" name="integrityOn"> Let integrity.js run</label>
          <div class="sjtw-hint">integrity.js is the site's fingerprinting/datamining check (canvas, hardware, extensions, WebRTC, key and mouse logging). <b>On</b> (the default) lets it run normally &mdash; the site's behaviour, and the only way posting works, since the site checks its fingerprint to let you post. <b>Off</b> blocks it completely for browsing &mdash; most private, but <b>you can't post</b> (the post is refused, "Integrity payload missing"/"check failed"); use the &quot;reload with it on&quot; link by the Post button to switch it on for a single page when you need to post. Changing this takes effect from the next page you open.</div>
          <label><input type="checkbox" name="cooldownSend"> Send after the cooldown</label>
          <label class="num">Cooldown (seconds) <input type="number" name="cooldownSecs" min="1" max="600"></label>
          <div class="sjtw-hint">Press Post before the wait since your last post is over and the button counts down, then sends your post once by itself. Press it again to cancel. If the site still refuses the post for posting too fast, it is tried once more after the cooldown. Set this to the site's wait between posts. Off by default: the site's rules forbid bots and automated posting scripts, and even though this only sends a post you wrote, once, staff could see it that way. Your call.</div>
        </fieldset>
        <fieldset><legend>GET watcher</legend>
          <label><input type="checkbox" name="getWatch"> Show the GET watcher on board pages</label>
          <label class="num">Watch for
            <select name="getMode">
              <option value="auto">The next GET and the next big one</option>
              <option value="kind">Only the next of one kind</option>
              <option value="number">One number I choose</option>
            </select>
          </label>
          <label class="num sjtw-getkind">Kind <select name="getDigits"><option value="2">dubs (…11)</option><option value="3">trips (…111)</option><option value="4">quads (…1111)</option><option value="5">quints (…11111)</option><option value="6">hexes (…111111)</option><option value="7">septs (…1111111)</option><option value="8">octs (…11111111)</option><option value="9">nints (…111111111)</option><option value="10">decs (…1111111111)</option></select></label>
          <label class="num sjtw-getnum">My number <input type="text" name="getTarget" inputmode="numeric" placeholder="e.g. 20,033,333" size="14"></label>
          <label class="num">Alert when the next GET is this close <input type="number" name="getNear" min="1" max="100000"></label>
          <label class="num">Alert when a big GET is this close <input type="number" name="getBigNear" min="1" max="1000000"></label>
          <label><input type="checkbox" name="getSound"> Beep when it's close and when it's taken</label>
          <div class="sjtw-hint">Watch for the next GET and the next big one, only the next of one kind (say, every trips), or one number you choose (like 20,033,333). A small box shows the board's newest post number, the next GET (2 dubs, 3 trips, 4 quads, 5 quints, 6 hexes, 7 septs, 8 octs, 9 nints, 10 decs) and the next big one: a round number, a number of one repeated digit, a sequential one like 12345678, or on /soy/ the million that ends a Soy Age. It also shows how fast the board is moving and roughly when each comes up. Once someone gets it, it links to the post. It reads the board's first page now and then, more often as the GET nears, shared between your tabs. It never posts for you. Saged posts in threads off the first page can hide the true count, so near a GET it may run a little behind. Click its title to fold it.</div>
        </fieldset>
        <fieldset><legend>Mass Reply</legend>
          <label><input type="checkbox" name="massReply"> Enable mass reply</label>
          <div class="sjtw-hint">Click [Mass Reply] on the thread's first post to put a backlink (&gt;&gt;no) to every post in the thread &mdash; the OP included, your own posts excluded &mdash; in the reply box. [Mass Quote], right next to it, instead quotes every post's full text as greentext (the OP included, your own excluded). Click a poster ID to get a Mass Reply button for just that ID's posts. Shift-click [Mass Reply] or [Mass Quote] to pick posts by hand instead (Shift-click the boxes for a range). In that mode the bar at the bottom can also tick every post by the same poster ID, every reply to the ticked posts, or invert the selection; Reply backlinks them all and Quote text quotes their text.</div>
          <label class="num">Quote format
            <select name="massReplyStyle">
              <option value="lines">One per line</option>
              <option value="inline">All on one line</option>
            </select>
          </label>
          <label><input type="checkbox" name="massReplyKeep"> Keep posts ticked after replying</label>
        </fieldset>
        <fieldset><legend>Wordfilters &amp; posting options</legend>
          <div class="sjtw-wf"></div>
        </fieldset>
        <fieldset class="sjtw-section"><legend>Thread Watcher</legend>
          <label><input type="checkbox" name="watcher"> Enable the thread watcher</label>
          <div class="sjtw-hint">Off hides the panel and the [Watch] links and stops checking threads. Your watch list is kept. These settings stay in the site's [Options] window.</div>
        <fieldset><legend>Checking</legend>
          <label><input type="checkbox" name="live"> Auto-check watched threads</label>
          <div class="sjtw-hint">Follows the thread updater's count, or every ${CHECK_SECS} seconds without it. Quiet threads slow to once a minute.</div>
          <label><input type="checkbox" name="autoWatchReply"> Auto-watch threads you reply to</label>
          <label><input type="checkbox" name="autoWatchCreate"> Auto-watch threads you create</label>
          <label><input type="checkbox" name="autoRemove404"> Remove threads automatically when they 404</label>
        </fieldset>
        <fieldset><legend>Alerts</legend>
          <label><input type="checkbox" name="titleBadge"> Show new-reply count in the tab title</label>
          <label><input type="checkbox" name="notify"> Desktop notifications</label>
          <label><input type="checkbox" name="sound"> Play a sound</label>
          <div class="sjtw-hint">Sound only plays after you've clicked somewhere on the page.</div>
          <label><input type="checkbox" name="alertYouOnly"> Only alert when someone replies to you</label>
          <label><input type="checkbox" name="unreadLine"> Mark the first unread post in a thread</label>
        </fieldset>
        <fieldset><legend>Panel</legend>
          <label class="num">Sort by
            <select name="sort">
              <option value="unread">New replies first</option>
              <option value="activity">Latest activity</option>
              <option value="added">Recently watched</option>
              <option value="board">Board / thread number</option>
            </select>
          </label>
          <label class="num">Max width (px) <input type="number" name="width" min="200" max="700" step="5"></label>
          <label class="num">Font size (px) <input type="number" name="fontSize" min="9" max="20"></label>
          <label><input type="checkbox" name="showStatus"> Show the update countdown</label>
          <label><input type="checkbox" name="lockPanel"> Lock the panel in place</label>
          <div class="sjtw-hint">It can't be dragged by accident; click its title to fold or unfold it. Untick to move it, then tick again to lock it there.</div>
          <label><input type="checkbox" name="hotkeys"> Keyboard shortcuts</label>
          <div class="sjtw-hint">Alt+W watches this thread, Alt+N opens the next unread one.</div>
          <div class="sjtw-tools"><button type="button" data-act="resetpos">Reset position</button></div>
        </fieldset>
        <fieldset><legend>Watch list</legend>
          <div class="sjtw-tools">
            <button type="button" data-act="export">Export</button>
            <button type="button" data-act="import">Import</button>
            <button type="button" data-act="readall">Mark all read</button>
            <button type="button" data-act="prune">Remove 404'd threads</button>
            <button type="button" data-act="clearall">Unwatch all</button>
          </div>
        </fieldset>
        </fieldset>
        <div class="sjtw-actions">
          <button type="button" data-act="defaults">Defaults</button>
          <span class="spacer"></span>
          <button type="button" data-act="cancel">Cancel</button>
          <button type="submit">Save</button>
        </div>
        <div class="sjtw-credits">
          <b>Soyjak Party Enhancer</b> v${VERSION}, made by Doot.<br>
          Copyright &copy; 2026 Doot.<br>
          Licensed under the
          <a href="https://www.apache.org/licenses/LICENSE-2.0" target="_blank" rel="noopener noreferrer">Apache License, Version 2.0</a>.
          You may use, modify and redistribute it under those terms.<br>
          It is provided "AS IS", WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, express or implied.
          Not affiliated with or endorsed by soyjak.party or its staff.
        </div>
      </form>`;
    const form = holder.firstElementChild;
    buildWordfilterGuide(form.querySelector('.sjtw-wf'));
    if (embedded) {
      form.querySelector('[data-act="cancel"]').remove();
    } else {
      form.setAttribute('role', 'dialog');
      form.setAttribute('aria-modal', 'true');
      form.setAttribute('aria-label', 'Soyjak Party Enhancer settings');
      Object.assign(form.style, themeStyle());
    }
    const syncGetFields = () => {
      const mode = form.elements.getMode.value;
      form.querySelector('.sjtw-getkind').hidden = mode === 'number';
      form.querySelector('.sjtw-getnum').hidden = mode !== 'number';
    };
    form.elements.getMode.addEventListener('change', syncGetFields);
    const fill = s => {
      for (const [k, v] of Object.entries(s)) {
        const input = form.elements[k];
        if (!input) continue;
        if (input.type === 'checkbox') input.checked = !!v;
        else input.value = k === 'getTarget' ? (v ? fmtNo(v) : '') : v;
      }
      syncGetFields();
    };
    fill(S);
    form._fill = () => fill(S);
    form.addEventListener('click', async e => {
      const act = e.target.closest('button[data-act]')?.dataset.act;
      if (act === 'cancel') close();
      else if (act === 'defaults') fill(DEFAULTS);
      else if (act === 'resetpos') resetPosition();
      else if (act === 'readall') markAllRead();
      else if (act === 'prune') update(t => { for (const k in t) if (t[k].dead) delete t[k]; });
      else if (act === 'export') {
        const json = JSON.stringify(load());
        try { await navigator.clipboard.writeText(json); alert('Watch list copied to clipboard.'); }
        catch { prompt('Copy your watch list:', json); }
      } else if (act === 'import') {
        const raw = prompt('Paste an exported watch list:');
        if (!raw) return;
        try {
          const incoming = JSON.parse(raw);
          let n = 0;
          update(t => {
            for (const raw of Object.values(incoming)) {
              const w = cleanEntry(raw);
              const k = w && keyOf(w.board, w.no);
              if (!w || t[k]) continue;
              t[k] = w; n++;
            }
          });
          refreshToggles();
          alert(`Imported ${n} thread${n === 1 ? '' : 's'}.`);
        } catch { alert("That doesn't look like an exported watch list."); }
      } else if (act === 'clearall') {
        const old = load();
        if (!Object.keys(old).length || !confirm('Stop watching every thread?')) return;
        save({});
        render();
        refreshToggles();
        offerUndo('Unwatched all.', old);
      }
    });
    form.addEventListener('submit', async e => {
      e.preventDefault();
      const f = form.elements;
      const num = (name, min, max) => Math.min(max, Math.max(min, Math.round(+f[name].value) || DEFAULTS[name]));
      const next = {
        width: num('width', 200, 700), fontSize: num('fontSize', 9, 20), sort: f.sort.value,
        cooldownSecs: num('cooldownSecs', 1, 600), getDigits: num('getDigits', 2, 10), getNear: num('getNear', 1, 100000),
        getMode: ['auto', 'kind', 'number'].includes(f.getMode.value) ? f.getMode.value : 'auto',
        getTarget: Math.min(Number.MAX_SAFE_INTEGER, +String(f.getTarget.value).replace(/\D/g, '') || 0),
        getBigNear: num('getBigNear', 1, 1000000),
        massReplyStyle: f.massReplyStyle.value === 'inline' ? 'inline' : 'lines',
      };
      for (const [k, v] of Object.entries(DEFAULTS)) {
        if (typeof v !== 'boolean') continue;
        const el = f[k];
        if (el && 'checked' in el) next[k] = el.checked;
      }
      if (next.notify && 'Notification' in window && Notification.permission !== 'granted') {
        const perm = await Notification.requestPermission();
        if (perm !== 'granted') {
          next.notify = false;
          alert('Notifications are blocked for soyjak.st in your browser settings.');
        }
      }
      if (next.sound && !S.sound) beep();
      saveSettings(next);
      coverPassword();
      addEmailTools();
      addQuoteButtons();
      addCommentTools();
      addPickers();
      markYouLinks();
      applyCatalogFilter();
      applyAppearance();
      render();
      refreshGetTargets();
      renderGet();
      addGalleryLink();
      if (!embedded) return close();
      const btn = form.querySelector('button[type=submit]');
      btn.textContent = 'Saved ✓';
      setTimeout(() => { btn.textContent = 'Save'; }, 1500);
    });
    return form;
  }
  function openSettingsModal() {
    if (document.querySelector('.sjtw-modal')) return;
    const modal = document.createElement('div');
    modal.className = 'sjtw-modal';
    const opener = document.activeElement;
    const close = () => {
      modal.remove();
      document.removeEventListener('keydown', onKey);
      if (opener?.isConnected) opener.focus?.();
    };
    const onKey = e => { if (e.key === 'Escape') close(); };
    document.addEventListener('keydown', onKey);
    modal.addEventListener('pointerdown', e => { if (e.target === modal) close(); });
    const form = createSettingsForm(false, close);
    modal.append(form);
    document.body.append(modal);
    form.elements.live.focus();
  }
  let optionsForm = null;
  function placeOptionsTab(icon) {
    const text = n => n.textContent.trim().toLowerCase();
    const others = [...icon.parentElement.children].filter(n => n !== icon);
    const nsfw = others.find(n => text(n).includes('nsfw'));
    const filters = others.find(n => text(n) === 'filters');
    if (nsfw) { if (icon.nextElementSibling !== nsfw) nsfw.before(icon); }
    else if (filters && icon.previousElementSibling !== filters) filters.after(icon);
  }
  function setupOptionsTab() {
    if (optionsForm) return true;
    const list = document.getElementById('options_tablist');
    const win = document.getElementById('options_div');
    if (!list || !win) return false;
    try {
      const icon = document.createElement('div');
      icon.className = 'options_tab_icon';
      icon.id = 'sjtw-options-icon';
      icon.innerHTML = '<i class="fa fa-cog"></i><div>Enhancer</div>';
      const content = document.createElement('div');
      content.className = 'options_tab';
      content.style.display = 'none';
      const title = document.createElement('h2');
      title.textContent = 'Enhancer';
      optionsForm = createSettingsForm(true);
      content.append(title, optionsForm);
      win.append(content);
      list.append(icon);
      icon.addEventListener('click', () => {
        [...win.children].forEach(t => { if (t !== content && t.classList.contains('options_tab')) t.style.display = 'none'; });
        list.querySelectorAll('.options_tab_icon').forEach(n => n.classList.toggle('active', n === icon));
        content.style.display = 'block';
      });
      list.addEventListener('click', e => {
        const other = e.target.closest('.options_tab_icon');
        if (!other || other === icon || content.style.display === 'none') return;
        content.style.display = 'none';
        const i = [...list.children].filter(n => n !== icon).indexOf(other);
        const target = [...win.children].filter(n => n.classList.contains('options_tab') && n !== content)[i];
        setTimeout(() => {
          if (target && getComputedStyle(target).display === 'none') target.style.display = 'block';
          list.querySelectorAll('.options_tab_icon').forEach(n => n.classList.toggle('active', n === other));
        }, 50);
      });
      placeOptionsTab(icon);
      new MutationObserver(() => placeOptionsTab(icon)).observe(list, { childList: true });
      applyFeatureClasses();
      return true;
    } catch (e) {
      optionsForm = null;
      console.warn('[enhancer] could not add the Options tab', e);
      return false;
    }
  }
  function openSettings() {
    if (setupOptionsTab()) {
      optionsForm._fill();
      const handler = document.getElementById('options_handler');
      if (handler && getComputedStyle(handler).display === 'none') {
        const btn = [...document.querySelectorAll('.boardlist a')]
          .find(a => a.title === 'Options' || /^\[?options\]?$/i.test(a.textContent.trim()));
        if (!btn) return openSettingsModal();
        btn.click();
      }
      document.getElementById('sjtw-options-icon').click();
    } else {
      openSettingsModal();
    }
  }
  function openNextUnread() {
    const list = sorted(load());
    const at = list.findIndex(([k]) => k === hereKey);
    const next = [...list.slice(at + 1), ...list.slice(0, at + 1)].find(([k, w]) => k !== hereKey && w.unread && !w.dead);
    if (next) location.href = threadLink(next[1]);
  }
  document.addEventListener('keydown', e => {
    if (!S.hotkeys || !S.watcher || !e.altKey || e.ctrlKey || e.metaKey || e.shiftKey || e.repeat) return;
    if (e.target.closest?.('input, textarea, select, [contenteditable]')) return;
    if (e.code === 'KeyW' && here) {
      if (load()[hereKey]) unwatch(hereKey); else watchCurrentThread();
    } else if (e.code === 'KeyN') openNextUnread();
    else return;
    e.preventDefault();
  });
  const DRAFT = 'sjtw:drafts';
  const DRAFT_MAX = 30;
  const DRAFT_TTL = 7 * 86_400_000;
  let draftTimer;
  function replyBox() {
    const boxes = [...document.querySelectorAll('textarea[name="body"]')];
    return boxes.filter(t => t.offsetParent).pop() || boxes[0] || null;
  }
  function clearDraft(k) {
    clearTimeout(draftTimer);
    const d = readJSON(DRAFT, {});
    if (!(k in d)) return;
    delete d[k];
    writeJSON(DRAFT, d);
  }
  function saveDraft(text) {
    if (!S.saveDraft || !here) return;
    const d = readJSON(DRAFT, {}), now = Date.now();
    if (text.trim()) d[hereKey] = { text, ts: now }; else delete d[hereKey];
    const keep = Object.entries(d).filter(([, v]) => now - v.ts < DRAFT_TTL)
      .sort((a, b) => b[1].ts - a[1].ts).slice(0, DRAFT_MAX);
    writeJSON(DRAFT, Object.fromEntries(keep));
  }
  const picks = () => [...document.querySelectorAll('div.thread .sjtw-pick')];
  function ensureBar() {
    let bar = document.getElementById('sjtw-mass');
    if (bar) return bar;
    bar = document.createElement('div');
    bar.id = 'sjtw-mass';
    bar.hidden = true;
    bar.innerHTML = `<b>Mass Reply</b> <span class="sjtw-count"></span>
      [<a href="javascript:void(0)" data-act="reply" title="Put quotes of the ticked posts in the reply box">Reply</a>]
      Quote text: [<a href="javascript:void(0)" data-act="quote" data-ch="&gt;" title="Quote the ticked posts with &gt;">&gt;</a>]
      [<a href="javascript:void(0)" data-act="quote" data-ch="&lt;" title="Quote the ticked posts with &lt;">&lt;</a>]
      [<a href="javascript:void(0)" data-act="quote" data-ch="^" title="Quote the ticked posts with ^">^</a>]
      [<a href="javascript:void(0)" data-act="all" title="Tick every post except your own">All</a>]
      [<a href="javascript:void(0)" data-act="id" title="Also tick every post by the same poster ID as the ticked ones">Same ID</a>]
      [<a href="javascript:void(0)" data-act="replies" title="Also tick every post that replies to a ticked one">Replies</a>]
      [<a href="javascript:void(0)" data-act="invert" title="Swap ticked and unticked">Invert</a>]
      [<a href="javascript:void(0)" data-act="clear">Clear</a>]
      [<a href="javascript:void(0)" data-act="close" title="Leave mass reply mode">Close</a>]`;
    bar.addEventListener('click', e => {
      const link = e.target.closest('a[data-act]');
      if (!link) return;
      e.preventDefault();
      massAction(link.dataset.act, link.dataset.ch);
    });
    document.body.append(bar);
    applyTheme();
    return bar;
  }
  let massMode = false, massLink = null, massQuoteLink = null, massLinks = null;
  function setMassMode(on) {
    massMode = on;
    if (!on) picks().forEach(c => { c.checked = false; });
    syncBar();
  }
  function syncBar() {
    const bar = ensureBar();
    document.body.classList.toggle('sjtw-massmode', massMode);
    if (massLink) {
      const label = massMode ? '[Mass Reply ✓]' : '[Mass Reply]';
      if (massLink.textContent !== label) massLink.textContent = label;
      massLink.classList.toggle('sjtw-on', massMode);
    }
    if (massQuoteLink) {
      const label = massMode ? '[Mass Quote ✓]' : '[Mass Quote]';
      if (massQuoteLink.textContent !== label) massQuoteLink.textContent = label;
      massQuoteLink.classList.toggle('sjtw-on', massMode);
    }
    const n = picks().filter(c => c.checked).length;
    bar.hidden = !massMode;
    bar.querySelector('.sjtw-count').textContent = `(${n} selected)`;
  }
  const QUOTE_CHARS = ['>', '<', '^'];
  function insertReply(text) {
    const box = replyBox();
    if (!box) return;
    box.value += (box.value && !box.value.endsWith('\n') ? '\n' : '') + text;
    box.focus();
    box.setSelectionRange(box.value.length, box.value.length);
    box.dispatchEvent(new Event('input', { bubbles: true }));
  }
  function postText(post, useSelection) {
    const body = post.querySelector('.body');
    const sel = window.getSelection();
    if (useSelection && body && sel && !sel.isCollapsed && body.contains(sel.anchorNode) && body.contains(sel.focusNode)) {
      return sel.toString();
    }
    return body?.innerText ?? '';
  }
  const withQuote = (ch, line) => ch + (ch === '>' && /^>\d/.test(line) ? ' ' : '') + line;
  function quoteBlock(post, ch, useSelection) {
    const no = +post.id.split('_')[1];
    const out = [];
    postText(post, useSelection).replace(/[\r\u200B]/g, '').split('\n').forEach(raw => {
      let l = raw.trim();
      const refs = [];
      for (let m; (m = l.match(/^>>(?:>\/\w+\/)?\d+(?:\s*\(You\))?\s*/i));) {
        refs.push(m[0].replace(/\s*\(You\)/i, '').trim());
        l = l.slice(m[0].length);
      }
      if (refs.length) out.push(withQuote(ch, refs.join(' ')) + '\n');
      if (l.trim()) out.push(withQuote(ch, l.trim()) + '\n');
    });
    return `>>${no}\n${out.join('')}`;
  }
  function prefixLines(text, ch) {
    return text.replace(/\r/g, '').split('\n').map(l => {
      const t = l.trimEnd();
      return !t.trim() || t.startsWith('>>') ? t : withQuote(ch, t);
    }).join('\n');
  }
  function quoteComment(box, ch) {
    if (!box) return;
    const hasSel = box.selectionStart !== box.selectionEnd;
    const a = hasSel ? box.selectionStart : 0, b = hasSel ? box.selectionEnd : box.value.length;
    const quoted = prefixLines(box.value.slice(a, b), ch);
    box.value = box.value.slice(0, a) + quoted + box.value.slice(b);
    box.focus();
    box.setSelectionRange(a, a + quoted.length);
    box.dispatchEvent(new Event('input', { bubbles: true }));
  }
  const findQuoteLink = intro => [...intro.querySelectorAll('a')]
    .find(a => !a.classList.contains('sjtw-q') && /^\[?\s*quote\s*\]?$/i.test(a.textContent.trim()));
  function quoteLink(ch, cls, bracketed = false) {
    const a = document.createElement('a');
    a.className = cls;
    a.href = 'javascript:void(0)';
    a.textContent = bracketed ? `[${ch}]` : ch;
    a.dataset.ch = ch;
    a.title = `Quote with ${ch}`;
    return a;
  }
  function addQuoteButtons() {
    if (!S.quoteButtons || !here) return;
    document.querySelectorAll('div.thread div.post.op, div.thread div.post.reply').forEach(p => {
      const intro = p.querySelector('.intro');
      if (!intro || intro.querySelector('.sjtw-quotes')) return;
      const quote = findQuoteLink(intro);
      if (!quote) return;
      const inside = quote.textContent.trim().startsWith('[');
      const span = document.createElement('span');
      span.className = 'sjtw-quotes';
      QUOTE_CHARS.forEach((ch, i) => {
        if (i) span.append(inside ? ' ' : '] [');
        span.append(quoteLink(ch, 'sjtw-q', inside));
      });
      quote.replaceWith(span);
    });
  }
  const toolsOf = box => box.closest('tr')?.querySelector('.sjtw-co')
    || (box.nextElementSibling?.classList.contains('sjtw-co') ? box.nextElementSibling : null);
  function labelOf(box) {
    const th = box.closest('tr')?.querySelector('th');
    return th && (!box.offsetParent || th.offsetParent) ? th : null;
  }
  function placeTools(box, div, label) {
    if (label) label.append(div); else box.after(div);
  }
  const guideOf = tools => {
    const box = boxOfTools(tools);
    let next = box?.nextElementSibling;
    if (next === tools) next = next.nextElementSibling;
    return next?.classList.contains('sjtw-guide') ? next : null;
  };
  function addCommentTools() {
    const cfg = `${+S.quoteButtons}${+S.commentGuides}`;
    document.querySelectorAll('textarea[name="body"]').forEach(box => {
      let tools = toolsOf(box);
      if (tools && tools.dataset.cfg !== cfg) { guideOf(tools)?.remove(); tools.remove(); tools = null; }
      if (cfg === '00') return;
      const label = labelOf(box);
      if (tools) {
        if (label ? tools.parentElement !== label : tools.previousElementSibling !== box) placeTools(box, tools, label);
        return;
      }
      const div = document.createElement('div');
      div.className = 'sjtw-cq sjtw-co';
      div.dataset.cfg = cfg;
      if (S.quoteButtons) {
        const quotes = document.createElement('span');
        quotes.title = 'Quote the comment, or the selected text';
        quotes.append('[');
        QUOTE_CHARS.forEach((ch, i) => { if (i) quotes.append('] ['); quotes.append(quoteLink(ch, 'sjtw-cqb')); });
        quotes.append(']');
        div.append(quotes);
      }
      if (S.commentGuides) {
        [['format', 'Formatting'], ['emoji', 'Emojis']].forEach(([which, name]) => {
          const a = document.createElement('a');
          a.className = 'sjtw-gtoggle';
          a.href = 'javascript:void(0)';
          a.dataset.guide = which;
          a.title = `${name} guide`;
          a.textContent = name;
          div.append(a);
        });
      }
      div._box = box;
      placeTools(box, div, label);
    });
  }
  const FORMAT_GUIDE = [
    ['Green text', '>'], ['Orange text', '<'], ['Light blue text', '^'],
    ['Glow text', '%%', '%%'], ['Sneed text', '::', '::'], ['Blue glow', ';;', ';;'],
    ['Red text', '==', '=='], ['Blue text', '--', '--'], ['Purple text', '-=', '-='],
    ['Jew text', '(((', ')))'], ['Bold', "'''", "'''"], ['Italic', "''", "''"],
    ['Strikethrough', '~~', '~~'], ['Spoiler', '**', '**'], ['Underline', '__', '__'],
    ['Code', '```', '```'], ['Big text', '+=', '=+'], ['Doll text', '-~-', '-~-'],
    ['SoyBooru image (put the post ID inside)', '[thumb]', '[/thumb]'],
    ['Big Red Bold', "==+='''", "'''=+=="], ['Jew Glow', '(((%%', '%%)))'],
    ['Big Blue', '--+=', '=+--'], ['Big Purple', '-=+=', '=+-='],
    ['Big Jew', '+=(((', ')))=+'], ['Big Green Glow', '+=%%', '%%=+'],
    ['Underlined Red', '==__', '__=='], ['Yellow Glow Bold', "::'''", "'''::"],
  ];
  const EMOJI_GUIDE = [
    [['a24'], 'A24 Slow-Burn Soyjak'], [['ack'], 'Hanging troonjak'], [['amerimutt'], 'Amerimutt'],
    [['army'], 'Feraljak as a soldier'], [['army2'], 'Wiki Swede as a soldier'], [['baby', 'babyjak'], 'Babyjak'],
    [['bernd'], 'Bernd'], [['chud'], 'Walking chudjak'], [['coal'], 'Coal'], [['cob'], 'Cobson'],
    [['colorjak'], 'Wholesome colorjak'], [['cry'], 'Crying soyjak'], [['dancingswede'], 'Dancing swede'],
    [['doctos'], 'Doctos'], [['euromutt'], 'Euromutt'], [['fact'], 'Fact sign'],
    [['feral_animated'], 'Animated feraljak'], [['feralrage'], 'Seething feraljak'], [['gem'], 'Gem'],
    [['gigachad'], 'Gigachad'], [['htsm'], 'A very surprised Hunky Twink Sex Machine'],
    [['impish'], 'Impish Soyak Ears'], [['jacobson'], 'Jacobson'], [['jew'], 'Happy merchant'],
    [['jig'], 'Dancing soyak'], [['med'], 'Markiplier Soyjak as a spinning pill'],
    [['microjaklover'], 'Science Lover Soyjak'], [['neutralplier'], 'Pixelated Neutralplier'],
    [['nojak'], 'Nojak'], [['over', 'itsover'], "Soytan, captioned IT'S OVER"], [['pepe'], 'Smug pepe'],
    [['pepetux'], 'Pepe wearing a tuxedo'], [['pepetwerk'], 'Pepe dancing'], [['perrojak'], 'Perro Rabioso Soyjak'],
    [['posteditagain'], 'Posted it again award'], [['sisa'], 'Israeli Soyjak, Oh My God She is So Attractive'],
    [['slf', 'selfish'], 'Selfish Little Fuck'], [['smug'], 'Smug soyak'], [['smugsoyak'], 'Smug soyak, arms crossed'],
    [['soot'], 'Soot'], [['soyak'], 'Soyak'], [['soyberg'], 'Dr. Soyberg'], [['soytan'], 'Soytan'],
    [['sprokejak'], 'Sprokejak'], [['squirrel', 'squirreljak'], 'Squirreljak'], [['swede'], 'Impish Soyak Ears'],
    [['though'], 'Thougher'], [['Ϫ'], 'Thrembo', true], [['transheart'], 'Transgender flag heart, as worn by shirtjak'],
    [['trio'], 'Soyjak Trio'], [['trvke'], 'Cobson holding a TRVTHNVKE sign'], [['wew'], 'Wewjak'],
    [['wholesome'], 'Wholesome Soyjak'], [['wholesomegem'], 'Wholesome Soyjak holding a gem'],
    [['wholesomeheart'], 'Wholesome Soyjak holding a heart'],
  ];
  function coverPassword() {
    document.querySelectorAll('input[name="password"]').forEach(input => {
      const postForm = input.form?.querySelector('textarea[name="body"]');
      if (S.coverPassword && postForm && input.type === 'text') {
        input.type = 'password';
        input.autocomplete = 'new-password';
        input.dataset.sjtwCover = '1';
      } else if (!S.coverPassword && input.dataset.sjtwCover) {
        input.type = 'text';
        delete input.dataset.sjtwCover;
      }
    });
  }
  const EMAIL_OPTIONS = [
    ['sage', "Posting doesn't bump the thread."],
    ['supersage', 'Sages and moves the thread to page 2. Has a cooldown of around 2-3 minutes; during the cooldown it is a plain sage.'],
    ['blacked', 'Adds a BLACKED! text next to your nameroll. Does not hide your ID. Supersages the thread.'],
    ['bleached', 'Adds a BLEACHED! text next to your nameroll. Does not hide your ID. Seems identical to bump.'],
    ['bump', 'Bumps the thread twice by skipping a post number. Probably does nothing, as a regular reply already bumps the thread.'],
    ['nonoko', 'Posting redirects back to the board index page.'],
    ['anonymous', 'Hides your ID (if enabled) and changes your name from chud to anonymous.'],
  ];
  const EMAIL_COMBOS = [
    ['anonymous sage', 'Sages and does the above.'],
    ['nonoko sage', 'Sages and redirects you to the index. Also works as "sage nonoko".'],
    ['flag, flag sage', 'Retired. They used to add your country flag; now they simply sage.'],
  ];
  const WORDFILTERS = {
    current: [
      ['## (in the Subject field)', 'im trans btw (replaces the entire subject field)'],
      ['frootcord (when making a new thread)', "Forcefully enables IDs in your thread"],
    ],
    spam: ['Skajyos', 'Bu5t', 'Foodist', 'Skibidi Farms', '==(USER WAS BANNED FOR THIS POST)=='],
    autoban: [
      ["Nickname of Skajyos's imageboard", 'Rule 10: pedophilia'],
      ["Full name of Skajyos's imageboard", 'Old rule 1, still in place'],
      ["Any of the links to Skajyos's imageboard", 'Probably for rule 1 or 3, still in place'],
      ['Any gofile drive link', 'Ban evasion'],
    ],
    archive: [
      "Mutt > 'murikan", 'Brimstone > EPIC FAIL', 'Dust > epic fail', 'Root > r00t', 'Jarty > newgrounds',
      "Shemmy > eBaum's World", 'Toss > image macro', 'Soot > Moot', 'OMGSISA > OMIGOD SMEXY', 'Geg > XD',
      'Soytan > TEH SOYTAN', 'Tsmt > seconded', 'Goon > fap', 'Kek > lulz', 'Doll > Hiroyuki', 'SoyBooru > YTMND',
      'Marge > IDK', 'Grimstone > EPIC FAIL!!', 'HWABAG > He wins all the internetz!', 'Gemmy > awesomesauce',
      'Aryan > Awesome', 'Rape/raping > raep/raeping', 'ong > for real',
    ],
    sude: [
      'Chud > anon', 'Nigger > nigra', 'Froot > Chuck Norris', 'Tranny/troon > gaiafag', 'BBC/BWC > pen0r',
      '4chan/4cuck > SomethingAwful', 'Sharty > TEH INTERWEBZ', 'Gem > win', 'Gemerald > epic win', 'Coal > aids',
      'Kill yourself/kys > kthxbai', 'Faggot > noob', 'Jew > webmaster', 'Jannies > modz', 'Fuck > phuck',
      'Dox > roflstomp', 'Based > 1337', 'Keyed > sweet', 'Seethe/seething > rage/raging',
      'Cope/coping > baww/bawwing', 'Dilate/dilating > keyboard smash', 'Ban > pwn', 'YWNBAW > GB2Gaia',
      'Twitter > Gaia', 'Discord > IRC', 'Newfag > n00b', 'Oldfag > poweruser', 'Soycuck/soicuck > diggor',
      'Nusoislutta > NEWBIE', 'Kuz > Cockmongler', 'Kolyma > internet tough guys', 'Joel > Al Gore', 'Goth > gaiafag',
    ],
  };
  function buildWordfilterGuide(host) {
    if (!host) return;
    const el = (tag, props = {}, ...kids) => { const n = Object.assign(document.createElement(tag), props); n.append(...kids); return n; };
    const para = text => el('p', { textContent: text });
    const table = (head, data) => {
      const body = el('tbody');
      for (const cells of data) {
        const tr = el('tr', {}, ...cells.map(c => el('td', { textContent: c })));
        tr.dataset.q = cells.join(' ').toLowerCase();
        body.append(tr);
      }
      return el('div', { className: 'sjtw-wfbody' },
        el('table', { className: 'sjtw-wft' }, el('thead', {}, el('tr', {}, ...head.map(h => el('th', { textContent: h })))), body));
    };
    const section = (title, open, ...kids) => {
      const d = el('details', {}, el('summary', { textContent: title }), ...kids);
      d.open = d._open = open;
      return d;
    };
    const pairs = list => list.map(s => s.split(' > '));
    const sections = [
      section('Guide: what wordfilters are', false,
        para('A wordfilter is a rule the site applies to your post after you send it. Depending on the rule, it swaps a word for another word, rejects the post as spam, or bans you. The rules run on the site, not in this script, so the script cannot turn them off and it never changes what you post.'),
        para('Three kinds of rule:'),
        para('• Replacement: a word in your post is swapped for something else when it is shown. It only changes how your post reads.'),
        para('• Spamfilter: a post containing one of the listed words is refused as spam.'),
        para('• Autoban: a post containing one of the listed things gets you banned, permanently or not, depending on the rule.'),
        para('What is active today: according to the Soyjak Wiki, the current owner removed almost all wordfilters. Only the "Current wordfilters" below are said to be active, plus the spamfilter and autoban rules. The long replacement lists are an archive of the old ones, and the /sude/ list only applies on that board.'),
        para('Staying out of trouble: do not type the spamfiltered words, do not post gofile links, and do not name or link the imageboard described in the autoban list. If a post is refused or vanishes, check these lists first. When in doubt, read the site rules before posting.'),
        para('Good to know: these lists come from the Soyjak Wiki as of December 2026 and the site can change its rules at any time without notice. The wiki does not say whether matching ignores capital letters or also catches parts of words, so treat each entry as an example, not a promise. The /sude/ page is marked as possibly outdated.'),
        para('Use the search box to look for a word. It searches every list below and opens the sections that match.')),
      section('Posting options (email field)', false,
        para('On soyjak.party, posting options go in the email box, in all lowercase. If the email field has been removed to prevent namefagging, the site shows a list of options to pick from instead. Anything you add after the options still works as normal: "sage lol" in the email field still sages the thread. In the email field, the "Options" link opens a menu that lists them and adds or removes each one when you click it.'),
        table(['Option', 'What it does'], [...EMAIL_OPTIONS, ...EMAIL_COMBOS])),
      section('Current wordfilters', false, table(['When you type', 'It becomes'], WORDFILTERS.current)),
      section('Spamfiltered words (post is refused)', false, table(['Word'], WORDFILTERS.spam.map(w => [w]))),
      section('Autoban words (you get banned)', false, table(['What', 'Why'], WORDFILTERS.autoban)),
      section('Archive: old sitewide wordfilters', false,
        para('Removed from the site. Kept by the wiki as an archive.'),
        table(['Word', 'Became'], pairs(WORDFILTERS.archive))),
      section('/sude/ wordfilters', false,
        para('These were sitewide during the 2024 April Fools and are now restricted to /sude/.'),
        table(['Word', 'Becomes'], pairs(WORDFILTERS.sude))),
    ];
    const search = el('input', { type: 'search', placeholder: 'Search wordfilters and options', className: 'sjtw-gsearch' });
    search.addEventListener('input', () => {
      const q = search.value.trim().toLowerCase();
      for (const d of sections) {
        const rows = [...d.querySelectorAll('tr[data-q]')];
        rows.forEach(r => { r.hidden = !!q && !r.dataset.q.includes(q); });
        d.open = q ? rows.some(r => !r.hidden) : d._open;
      }
    });
    host.append(search, ...sections);
  }
  function toggleOption(box, word) {
    const words = box.value.split(/\s+/).filter(Boolean);
    const at = words.indexOf(word);
    if (at >= 0) words.splice(at, 1); else words.push(word);
    box.value = words.join(' ');
    box.dispatchEvent(new Event('input', { bubbles: true }));
  }
  function placeEo(wrap) {
    const box = wrap.querySelector('input[name="email"]'), tag = wrap.querySelector('.sjtw-eo');
    if (!box || !tag || !box.offsetWidth) return;
    Object.assign(tag.style, {
      top: `${box.offsetTop + 1}px`, height: `${box.offsetHeight - 2}px`,
      right: `${wrap.clientWidth - box.offsetLeft - box.offsetWidth + 2}px`,
      background: getComputedStyle(box).backgroundColor,
    });
  }
  let eoTimer;
  addEventListener('resize', () => {
    clearTimeout(eoTimer);
    eoTimer = setTimeout(() => document.querySelectorAll('.sjtw-fw').forEach(placeEo), 150);
  });
  function addEmailTools() {
    document.querySelectorAll('input[name="email"]').forEach(box => {
      const wrap = box.parentElement?.classList.contains('sjtw-fw') ? box.parentElement : null;
      const inPostForm = box.form?.querySelector('textarea[name="body"]');
      if (!S.emailOptions || !inPostForm || box.type === 'hidden') {
        if (wrap) { closeMenus(); wrap.replaceWith(box); }
        return;
      }
      if (wrap) { placeEo(wrap); return; }
      const w = document.createElement('span');
      w.className = 'sjtw-fw';
      const tag = document.createElement('span');
      tag.className = 'sjtw-eo';
      const more = document.createElement('a');
      more.className = 'sjtw-eolink';
      more.href = 'javascript:void(0)';
      more.title = 'Posting options (sage, nonoko, ...)';
      more.textContent = 'Options ▾';
      tag.append(more);
      box.before(w);
      w.append(box, tag);
      placeEo(w);
    });
  }
  const closeMenus = () => document.querySelectorAll('.sjtw-menu').forEach(m => m.remove());
  function syncMenu(menu, box) {
    const words = box.value.split(/\s+/);
    menu.querySelectorAll('.sjtw-mi').forEach(r => r.classList.toggle('sjtw-on', words.includes(r.dataset.word)));
  }
  function openOptionsMenu(tag) {
    const had = tag.querySelector('.sjtw-menu');
    closeMenus();
    const box = tag.parentElement.querySelector('input[name="email"]');
    if (had || !box) return;
    placeEo(tag.parentElement);
    const menu = document.createElement('div');
    menu.className = 'sjtw-menu';
    Object.assign(menu.style, themeStyle());
    EMAIL_OPTIONS.forEach(([word, desc]) => {
      const row = document.createElement('div');
      row.className = 'sjtw-mi';
      row.dataset.word = word;
      row.title = desc;
      row.textContent = word;
      menu.append(row);
    });
    syncMenu(menu, box);
    tag.append(menu);
  }
  function wrapComment(box, open, close) {
    const s = box.selectionStart, e = box.selectionEnd, picked = box.value.slice(s, e);
    const text = open + picked + close;
    box.value = box.value.slice(0, s) + text + box.value.slice(e);
    const at = picked ? s + text.length : s + open.length;
    box.focus();
    box.setSelectionRange(at, at);
    box.dispatchEvent(new Event('input', { bubbles: true }));
  }
  function linePrefix(box, ch) {
    let s = box.selectionStart, e = box.selectionEnd;
    if (s === e) {
      s = box.value.lastIndexOf('\n', s - 1) + 1;
      const end = box.value.indexOf('\n', e);
      e = end < 0 ? box.value.length : end;
    }
    const text = prefixLines(box.value.slice(s, e), ch);
    box.value = box.value.slice(0, s) + text + box.value.slice(e);
    box.focus();
    box.setSelectionRange(s + text.length, s + text.length);
    box.dispatchEvent(new Event('input', { bubbles: true }));
  }
  function boxOfTools(tools) {
    if (tools._box?.isConnected) return tools._box;
    const prev = tools.previousElementSibling;
    if (prev?.matches?.('textarea')) return prev;
    const sel = 'textarea[name="body"]';
    return tools.closest('tr')?.querySelector(sel) || tools.closest('form')?.querySelector(sel);
  }
  document.addEventListener('input', e => {
    if (!e.target.matches?.('input[name="email"]')) return;
    const menu = e.target.parentElement?.querySelector('.sjtw-menu');
    if (menu) syncMenu(menu, e.target);
  });
  function boxOfGuide(panel) {
    if (!panel) return null;
    if (panel._box?.isConnected) return panel._box;
    let prev = panel.previousElementSibling;
    if (prev?.classList.contains('sjtw-cq')) prev = prev.previousElementSibling;
    if (prev?.matches?.('textarea[name="body"]')) return prev;
    return panel.closest('form')?.querySelector('textarea[name="body"]') || null;
  }
  function guideInsert(label, data, title) {
    const a = document.createElement('a');
    a.className = 'sjtw-gins';
    a.href = 'javascript:void(0)';
    a.textContent = label;
    a.title = title;
    Object.assign(a.dataset, data);
    return a;
  }
  function showGuide(tools, which) {
    const old = guideOf(tools);
    old?.remove();
    if (old?.dataset.guide === which) return;
    const panel = document.createElement('div');
    panel.className = 'sjtw-guide';
    panel.dataset.guide = which;
    Object.assign(panel.style, themeStyle());
    const list = document.createElement('div');
    const row = (left, right) => {
      const r = document.createElement('div');
      r.className = 'sjtw-grow';
      const l = document.createElement('div');
      l.append(...left);
      const d = document.createElement('span');
      d.textContent = right;
      r.append(l, d);
      return r;
    };
    if (which === 'format') {
      list.append(...FORMAT_GUIDE.map(([name, open, close]) => close === undefined
        ? row([guideInsert(`${open}text`, { prefix: open }, `Start the line with ${open}`)], `${name} (start of a line)`)
        : row([guideInsert(`${open}text${close}`, { open, close }, 'Insert, or wrap the selected text')], name)));
    } else {
      const search = document.createElement('input');
      search.type = 'search';
      search.placeholder = 'Search emojis';
      search.className = 'sjtw-gsearch';
      const draw = () => {
        const q = search.value.trim().toLowerCase();
        list.replaceChildren(...EMOJI_GUIDE
          .filter(([codes, desc]) => !q || codes.some(c => c.toLowerCase().includes(q)) || desc.toLowerCase().includes(q))
          .map(([codes, desc, raw]) => row(codes.flatMap((c, i) => {
            const text = raw ? c : `[${c}]`;
            return [...(i ? [', '] : []), guideInsert(text, { open: text, close: '' }, 'Insert at the cursor')];
          }), desc)));
      };
      search.addEventListener('input', draw);
      panel.append(search);
      draw();
    }
    panel.append(list);
    const box = boxOfTools(tools);
    panel._box = box;
    (box && tools.previousElementSibling !== box ? box : tools).after(panel);
  }
  function onQuoteClick(e) {
    if (!e.target.closest?.('.sjtw-eo')) closeMenus();
    const eo = e.target.closest?.('.sjtw-eolink');
    if (eo) { e.preventDefault(); return openOptionsMenu(eo.parentElement); }
    const item = e.target.closest?.('.sjtw-mi');
    if (item) {
      const box = item.closest('.sjtw-fw')?.querySelector('input[name="email"]');
      if (box) { toggleOption(box, item.dataset.word); syncMenu(item.parentElement, box); }
      return;
    }
    const g = e.target.closest?.('.sjtw-gtoggle, .sjtw-gins');
    if (g) {
      e.preventDefault();
      if (g.classList.contains('sjtw-gtoggle')) return showGuide(g.closest('.sjtw-cq'), g.dataset.guide);
      const box = boxOfGuide(g.closest('.sjtw-guide'));
      if (!box) return;
      if (g.dataset.prefix) linePrefix(box, g.dataset.prefix);
      else wrapComment(box, g.dataset.open, g.dataset.close);
      return;
    }
    const a = e.target.closest?.('.sjtw-q, .sjtw-cqb');
    if (!a) return;
    e.preventDefault();
    if (a.classList.contains('sjtw-cqb')) {
      const box = boxOfTools(a.closest('.sjtw-cq'));
      return box && quoteComment(box, a.dataset.ch);
    }
    const post = a.closest('div.post');
    if (post) insertReply(quoteBlock(post, a.dataset.ch, true));
  }
  function massAction(act, ch) {
    const boxes = picks();
    if (act === 'close') return setMassMode(false);
    if (act === 'clear') boxes.forEach(c => { c.checked = false; });
    else if (act === 'all') {
      const own = ownPosts(here.board);
      boxes.forEach(c => { c.checked = !own.has(+c.dataset.no); });
    } else if (act === 'invert') {
      boxes.forEach(c => { c.checked = !c.checked; });
    } else if (act === 'id') {
      const posterId = c => c.closest('div.post')?.querySelector('.poster_id')?.textContent.trim();
      const ids = new Set(boxes.filter(c => c.checked).map(posterId).filter(Boolean));
      boxes.forEach(c => { if (ids.has(posterId(c))) c.checked = true; });
    } else if (act === 'replies') {
      const picked = new Set(boxes.filter(c => c.checked).map(c => +c.dataset.no));
      boxes.forEach(c => {
        const quoted = [...c.closest('div.post').querySelectorAll('.body a')]
          .map(a => +a.textContent.match(/^>>(\d+)/)?.[1]);
        if (quoted.some(n => picked.has(n))) c.checked = true;
      });
    } else if (act === 'reply' || act === 'quote') {
      const nos = [...new Set(boxes.filter(c => c.checked).map(c => +c.dataset.no))].sort((a, b) => a - b);
      if (!nos.length || !replyBox()) return;
      let text;
      if (act === 'quote') {
        text = nos.map(n => {
          const post = document.getElementById(`reply_${n}`) || document.getElementById(`op_${n}`);
          return post ? quoteBlock(post, ch, false) : `>>${n}\n`;
        }).join('');
      } else {
        text = S.massReplyStyle === 'inline'
          ? `${nos.map(n => `>>${n}`).join(' ')}\n`
          : nos.map(n => `>>${n}\n`).join('');
      }
      insertReply(text);
      if (!S.massReplyKeep) boxes.forEach(c => { c.checked = false; });
    }
    syncBar();
  }
  function addPickers() {
    if (!S.massReply || !here) {
      document.querySelectorAll('.sjtw-pick, .sjtw-pick-link, .sjtw-pick-links').forEach(c => c.remove());
      document.getElementById('sjtw-mass')?.remove();
      document.body.classList.remove('sjtw-massmode');
      massMode = false;
      massLink = null;
      massQuoteLink = null;
      massLinks = null;
      return;
    }
    document.querySelectorAll('div.thread div.post.op, div.thread div.post.reply').forEach(p => {
      const intro = p.querySelector('.intro'), no = +p.id.split('_')[1];
      if (!intro || !no) return;
      const isOp = p.classList.contains('op');
      if (intro.querySelector('.sjtw-pick')) {
        if (isOp && massLinks?.isConnected) placePickLink(intro, massLinks);
        return;
      }
      const c = document.createElement('input');
      c.type = 'checkbox';
      c.className = 'sjtw-pick';
      c.dataset.no = no;
      c.title = 'Select for mass reply (Shift-click for a range)';
      intro.prepend(c);
      if (isOp) {
        massLink = document.createElement('a');
        massLink.className = 'sjtw-pick-link';
        massLink.href = 'javascript:void(0)';
        massLink.dataset.mode = 'reply';
        massLink.textContent = '[Mass Reply]';
        massLink.title = 'Quote every post in this thread, including the OP (Shift-click to pick posts by hand)';
        massQuoteLink = document.createElement('a');
        massQuoteLink.className = 'sjtw-pick-link';
        massQuoteLink.href = 'javascript:void(0)';
        massQuoteLink.dataset.mode = 'quote';
        massQuoteLink.textContent = '[Mass Quote]';
        massQuoteLink.title = "Quote every post's text in this thread, including the OP (Shift-click to pick posts by hand)";
        massLinks = document.createElement('span');
        massLinks.className = 'sjtw-pick-links';
        massLinks.append(massLink, ' ', massQuoteLink);
        placePickLink(intro, massLinks);
      }
    });
    syncBar();
  }
  function placePickLink(intro, link) {
    const quote = intro.querySelector('.sjtw-quotes') || findQuoteLink(intro);
    if (!quote) {
      if (link.isConnected) return;
      const watch = intro.querySelector('.sjtw-toggle');
      if (watch) watch.before(link, ' '); else intro.append(' ', link);
      return;
    }
    let after = quote;
    const next = quote.nextSibling;
    if (next?.nodeType === 3) {
      const i = next.data.indexOf(']');
      if (i >= 0 && !next.data.slice(0, i).trim()) {
        if (i + 1 < next.data.length) next.splitText(i + 1);
        after = next;
      }
    }
    const gap = link.previousSibling;
    if (link.isConnected && gap?.nodeType === 3 && !gap.data.trim() && gap.previousSibling === after) return;
    if (gap?.nodeType === 3 && !gap.data.trim()) gap.remove();
    after.after(' ', link);
  }
  const postsOf = test => [...document.querySelectorAll('div.thread div.post.op, div.thread div.post.reply')]
    .filter(test).map(p => +p.id.split('_')[1]).filter(Boolean);
  const opNo = () => { const op = document.querySelector('div.thread div.post.op'); return op ? +op.id.split('_')[1] : 0; };
  function pickNos(nos, force = []) {
    const own = ownPosts(here.board), keep = new Set(force);
    return [...new Set(nos)].filter(n => keep.has(n) || !own.has(n)).sort((a, b) => a - b);
  }
  function quoteAll(nos, force = []) {
    nos = pickNos(nos, force);
    if (!nos.length || !replyBox()) return 0;
    insertReply(S.massReplyStyle === 'inline'
      ? `${nos.map(n => `>>${n}`).join(' ')}\n`
      : nos.map(n => `>>${n}\n`).join(''));
    return nos.length;
  }
  function quoteAllText(nos, force = []) {
    nos = pickNos(nos, force);
    if (!nos.length || !replyBox()) return 0;
    insertReply(nos.map(n => {
      const post = document.getElementById(`reply_${n}`) || document.getElementById(`op_${n}`);
      return post ? quoteBlock(post, '>', false) : `>>${n}\n`;
    }).join(''));
    return nos.length;
  }
  function flashLink(link, n, noun) {
    if (!link) return;
    link.textContent = n ? `[${noun}: ${n} quoted]` : `[${noun}: nothing to quote]`;
    setTimeout(syncBar, 2000);
  }
  const hideIdMenu = () => document.getElementById('sjtw-idmenu')?.remove();
  function showIdMenu(idEl) {
    const id = idEl.textContent.trim();
    hideIdMenu();
    if (!id) return;
    const nos = postsOf(p => p.querySelector('.poster_id')?.textContent.trim() === id);
    const menu = document.createElement('div');
    menu.id = 'sjtw-idmenu';
    menu.innerHTML = `ID <b></b>: ${nos.length} post${nos.length === 1 ? '' : 's'}
      [<a href="javascript:void(0)" title="Quote every post by this ID in the reply box">Mass Reply</a>]`;
    menu.querySelector('b').textContent = id;
    menu.querySelector('a').addEventListener('click', e => {
      e.preventDefault();
      quoteAll(nos);
      hideIdMenu();
    });
    Object.assign(menu.style, themeStyle());
    const r = idEl.getBoundingClientRect();
    menu.style.left = `${Math.max(4, Math.min(r.left, viewWidth() - 260))}px`;
    menu.style.top = `${r.bottom + 4}px`;
    document.body.append(menu);
  }
  let lastPick = null;
  function onPick(e) {
    if (!e.target.closest?.('#sjtw-idmenu')) hideIdMenu();
    const idEl = e.target.closest?.('.poster_id');
    if (idEl && here && S.massReply) showIdMenu(idEl);
    const pickLink = e.target.closest?.('.sjtw-pick-link');
    if (pickLink) {
      e.preventDefault();
      if (e.shiftKey) return setMassMode(!massMode);
      const op = opNo(), force = op ? [op] : [];
      if (pickLink.dataset.mode === 'quote')
        return flashLink(massQuoteLink, quoteAllText(postsOf(() => true), force), 'Mass Quote');
      return flashLink(massLink, quoteAll(postsOf(() => true), force), 'Mass Reply');
    }
    const c = e.target;
    if (!c.matches?.('.sjtw-pick') || !c.closest('div.thread')) return;
    const boxes = picks();
    if (e.shiftKey && lastPick && boxes.includes(lastPick)) {
      const [a, b] = [boxes.indexOf(lastPick), boxes.indexOf(c)].sort((x, y) => x - y);
      for (let i = a; i <= b; i++) boxes[i].checked = c.checked;
    }
    lastPick = c;
    syncBar();
  }
  function markYouLinks() {
    if (!S.markYou) return;
    const hereBoard = here?.board || location.pathname.split('/')[1];
    const ownCache = {};
    const ownOf = b => (ownCache[b] ||= ownPosts(b));
    document.querySelectorAll('.body a:not([data-sjtw-you])').forEach(a => {
      const t = a.textContent.trim();
      let board = null, no = 0, m;
      if ((m = t.match(/^>>(\d+)$/))) { board = hereBoard; no = +m[1]; }
      else if ((m = t.match(/^>>>\/([^/\s]+)\/(\d+)$/))) { board = m[1]; no = +m[2]; }
      if (!board || !ownOf(board).has(no)) return;
      a.dataset.sjtwYou = '1';
      if (!/^\s*\(You\)/.test(a.nextSibling?.textContent || '')) a.append(' (You)');
    });
  }
  function setupEnhancements() {
    document.addEventListener('click', onPick);
    document.addEventListener('click', onQuoteClick);
    document.addEventListener('keydown', e => { if (e.key === 'Escape') { hideIdMenu(); closeMenus(); } });
    window.addEventListener('scroll', hideIdMenu, { passive: true });
    document.addEventListener('mousedown', e => { if (e.target.closest?.('.sjtw-q, .sjtw-cqb, .sjtw-gtoggle, .sjtw-gins, .sjtw-eolink, .sjtw-mi')) e.preventDefault(); });
    if (!here) return;
    const draft = readJSON(DRAFT, {})[hereKey], box = replyBox();
    if (S.saveDraft && draft && box && !box.value && Date.now() - draft.ts < DRAFT_TTL) box.value = draft.text;
    document.addEventListener('input', e => {
      if (!S.saveDraft || !e.target.matches?.('textarea[name="body"]')) return;
      clearTimeout(draftTimer);
      const text = e.target.value;
      draftTimer = setTimeout(() => saveDraft(text), 500);
    });
  }
  const GETS = 'sjtw:gets';
  const GET_BOARD = (() => {
    const seg = location.pathname.split('/')[1] || '';
    return here?.board || document.querySelector('form input[name="board"]')?.value
      || (IS_CATALOG && seg !== 'overboard' ? seg : null)
      || (seg && seg !== 'overboard' && /^[^/\s.]+$/.test(seg)
        && [...document.querySelectorAll('.boardlist a[href]')].some(a => { try { return new URL(a.href, location.origin).pathname === `/${seg}/`; } catch { return false; } })
        ? seg : null);
  })();
  const RUN_NAMES = { 2: 'dubs', 3: 'trips', 4: 'quads', 5: 'quints', 6: 'hexes', 7: 'septs', 8: 'octs', 9: 'nints', 10: 'decs' };
  const fmtNo = n => Number(n).toLocaleString('en-US');
  const escHtml = t => String(t).replace(/[&<>"']/g, c => `&#${c.charCodeAt(0)};`);
  const ordinal = n => `${n}${n % 100 >= 11 && n % 100 <= 13 ? 'th' : ({ 1: 'st', 2: 'nd', 3: 'rd' })[n % 10] || 'th'}`;
  const soyAge = n => Math.floor((n - 1) / 1e6) + 1;
  function sameTail(n) {
    const t = String(n);
    let k = 1;
    while (k < t.length && t[t.length - 1 - k] === t[t.length - 1]) k++;
    return k;
  }
  function nextGet(n, d) {
    const p = 10 ** d, rep = (p - 1) / 9, base = Math.floor(n / p) * p;
    for (const b of [base, base + p]) for (let k = 0; k < 10; k++) if (b + k * rep > n) return b + k * rep;
    return null;
  }
  function nextBigGet(n) {
    const len = String(n).length, p = 10 ** Math.max(2, len - 2);
    const round = (Math.floor(n / p) + 1) * p;
    let repdigit = null;
    for (const L of [len, len + 1]) {
      for (let d = 1; d <= 9 && repdigit == null; d++) { const c = d * (10 ** L - 1) / 9; if (c > n) repdigit = c; }
      if (repdigit != null) break;
    }
    const seq = [len, len + 1].map(L => +'123456789'.slice(0, Math.max(4, L))).find(c => c > n && c >= 1234) || Infinity;
    return Math.min(round, repdigit ?? Infinity, seq);
  }
  function getLabel(n, board) {
    const t = String(n), run = sameTail(n), bits = [];
    if (RUN_NAMES[run]) bits.push(RUN_NAMES[run]);
    else if (run > 10) bits.push(`${run} of a kind`);
    if (t.length >= 3 && run === t.length) bits.push('repdigit');
    const zeros = t.length - t.replace(/0+$/, '').length;
    if (zeros >= Math.max(2, t.length - 2)) bits.push('round');
    if (t.length >= 4 && t === '123456789'.slice(0, t.length)) bits.push('sequential');
    if (board === 'soy' && n % 1e6 === 0) bits.push(`ends the ${ordinal(n / 1e6)} Soy Age`);
    return bits.join(', ');
  }
  const getUrl = (board, got) => `/${board}/${here?.dir || 'thread'}/${got.thread}.html#${got.no}`;
  const threadOfEl = el => +(el.closest('div.thread')?.id || '').replace('thread_', '') || (el.id.startsWith('op_') ? +el.id.slice(3) : 0);
  function noteLatest(board, latest, find, full) {
    if (!latest) return;
    const all = readJSON(GETS, {}), st = all[board] || {}, now = Date.now();
    let changed = false, sound = null;
    if (latest > (st.latest || 0)) {
      if (full && st.latest && st.ts && now - st.ts < 30 * 60_000) {
        const r = (latest - st.latest) / ((now - st.ts) / 60_000);
        st.rate = st.rate ? st.rate * 0.6 + r * 0.4 : r;
      }
      const passed = [st.big, st.next].find(g => g && latest >= g);
      if (passed && st.got?.no !== passed) {
        st.got = { no: passed, thread: find(passed) || 0, ts: now, you: ownPosts(board).has(passed) };
        sound = [880, 1175, 1568];
      }
      st.latest = latest;
      if (full) st.ts = now;
      changed = true;
    }
    if (st.got && !st.got.thread && now - st.got.ts < 30 * 60_000) {
      const t = find(st.got.no);
      if (t) { st.got.thread = t; st.got.you = ownPosts(board).has(st.got.no); changed = true; }
    }
    let next, big = null;
    if (S.getMode === 'number') next = S.getTarget > st.latest ? S.getTarget : null;
    else if (S.getMode === 'kind') next = nextGet(st.latest, S.getDigits);
    else { big = nextBigGet(st.latest); next = Math.min(nextGet(st.latest, S.getDigits) ?? Infinity, big); }
    if (st.next !== next || st.big !== big) { st.next = next; st.big = big; changed = true; }
    if (big && big - st.latest <= S.getBigNear && st.bigAlertedFor !== big) {
      st.bigAlertedFor = big;
      sound ||= [523, 659, 784];
      changed = true;
    }
    if (next && next !== big && next - st.latest <= nearFor() && st.alertedFor !== next) {
      st.alertedFor = next;
      sound ||= [660, 880];
      changed = true;
    }
    if (!changed) return;
    all[board] = st;
    writeJSON(GETS, all);
    if (sound && S.getSound) tones(sound);
    if (sound?.length === 3 && sound[0] === 880) renderGet(true);
  }
  const nearFor = () => (S.getMode === 'number' ? S.getNear : Math.min(S.getNear, Math.max(1, Math.round(10 ** S.getDigits / 90))));
  function refreshGetTargets() {
    const latest = readJSON(GETS, {})[GET_BOARD]?.latest;
    if (S.getWatch && GET_BOARD && latest) noteLatest(GET_BOARD, latest, () => 0, false);
  }
  function getFromPage() {
    if (!S.getWatch || !GET_BOARD) return;
    const byId = no => {
      const el = document.getElementById(`reply_${no}`) || document.getElementById(`op_${no}`);
      return el ? threadOfEl(el) : 0;
    };
    noteLatest(GET_BOARD, maxPostNo(document), byId, false);
  }
  async function fetchBoardPosts(board) {
    const get = async url => {
      const r = await fetch(`${location.origin}/${board}/${url}`, { credentials: 'same-origin', cache: 'no-store' });
      return r.ok && new URL(r.url, location.href).origin === location.origin ? r : null;
    };
    try {
      const r = await get('0.json');
      const j = r && await r.json();
      const posts = [];
      for (const t of j?.threads || []) for (const p of t.posts || []) if (+p.no) posts.push({ no: +p.no, thread: +p.resto || +p.no });
      if (posts.length) return posts;
    } catch {  }
    try {
      const r = await get('index.html');
      if (r) {
        const doc = new DOMParser().parseFromString(await r.text(), 'text/html');
        const posts = [...doc.querySelectorAll('div.post[id^="reply_"], div.post[id^="op_"]')]
          .map(el => ({ no: +el.id.split('_')[1], thread: threadOfEl(el) })).filter(p => p.no);
        if (posts.length) return posts;
      }
    } catch {  }
    return null;
  }
  let getBusy = false, getOffUntil = 0;
  function getTick() {
    if (!S.getWatch || !GET_BOARD || getBusy || !navigator.onLine) return;
    const now = Date.now(), all = readJSON(GETS, {}), st = all[GET_BOARD] || {};
    const left = st.next && st.latest ? st.next - st.latest : Infinity;
    let every = left <= 50 ? 4000 : left <= 300 ? 10_000 : left <= 3000 ? 30_000 : 60_000;
    if (document.hidden) every *= 3;
    if (now < getOffUntil || now < (st.claim || 0) + every) return;
    st.claim = now;
    all[GET_BOARD] = st;
    writeJSON(GETS, all);
    getBusy = true;
    fetchBoardPosts(GET_BOARD).then(posts => {
      if (!posts) { getOffUntil = Date.now() + 5 * 60_000; return; }
      const max = posts.reduce((m, p) => Math.max(m, p.no), 0);
      noteLatest(GET_BOARD, max, no => posts.find(p => p.no === no)?.thread || 0, true);
    }).finally(() => { getBusy = false; renderGet(); });
  }
  function etaText(left, rate) {
    if (!rate || rate <= 0) return '';
    const m = left / rate;
    if (m < 1) return ' · under a minute';
    if (m < 60) return ` · ~${Math.round(m)}m`;
    if (m < 48 * 60) return ` · ~${Math.floor(m / 60)}h ${Math.round(m % 60)}m`;
    return ` · ~${Math.round(m / 1440)}d`;
  }
  let getBox = null, getHtml = '';
  function renderGet(flash = false) {
    if (!S.getWatch || !GET_BOARD) { getBox?.remove(); getBox = null; getHtml = ''; return; }
    if (!getBox) {
      getBox = document.createElement('div');
      getBox.id = 'sjtw-get';
      Object.assign(getBox.style, themeStyle());
      getBox.addEventListener('click', e => {
        if (!e.target.closest('.sjtw-gh')) return;
        saveUI({ ...loadUI(), getFolded: !loadUI().getFolded });
        renderGet();
      });
      getBox.addEventListener('animationend', () => getBox?.classList.remove('got'));
      document.body.append(getBox);
    }
    const st = readJSON(GETS, {})[GET_BOARD] || {}, b = escHtml(GET_BOARD);
    const left = st.next && st.latest ? st.next - st.latest : null, bigLeft = st.big && st.latest ? st.big - st.latest : null;
    getBox.classList.toggle('near', (left != null && left <= nearFor()) || (bigLeft != null && bigLeft <= S.getBigNear));
    if (flash) getBox.classList.add('got');
    const age = GET_BOARD === 'soy' && st.latest ? ` <span class="sjtw-gm">· ${ordinal(soyAge(st.latest))} Soy Age</span>` : '';
    let html;
    if (loadUI().getFolded) {
      html = `<div class="sjtw-gh" title="Click to unfold">GET /${b}/${left != null ? `: <span class="sjtw-gleft">${fmtNo(left)}</span> to ${fmtNo(st.next)}` : ''}</div>`;
    } else if (!st.latest) {
      html = `<div class="sjtw-gh" title="Click to fold">GET watcher /${b}/</div><div class="sjtw-gm">Reading the board…</div>`;
    } else {
      const got = st.got && Date.now() - st.got.ts < 24 * 3600_000 ? st.got : null;
      const line = (name, no, n, near) => `<div>${name}: <b>${fmtNo(no)}</b> <span class="sjtw-gm">${getLabel(no, GET_BOARD)}</span><br>`
        + `<span class="${n <= near ? 'sjtw-gleft' : ''}">${fmtNo(n)} to go</span><span class="sjtw-gm">${etaText(n, st.rate)}</span></div>`;
      let gotLine = '';
      if (got) {
        const who = got.you ? ' <b>(You got it!)</b>' : '';
        gotLine = got.thread
          ? `<div>Got: <a href="${escHtml(getUrl(GET_BOARD, got))}">&gt;&gt;${fmtNo(got.no)}</a> <span class="sjtw-gm">${getLabel(got.no, GET_BOARD)}</span>${who} <span class="sjtw-gm">${ago(got.ts)}</span></div>`
          : `<div>Got: ${fmtNo(got.no)} <span class="sjtw-gm">${Date.now() - got.ts < 30 * 60_000 ? 'finding the post…' : '(post not found)'}</span></div>`;
      }
      html = `<div class="sjtw-gh" title="Click to fold">GET watcher /${b}/${age}</div>`
        + `<div>Newest: <span class="sjtw-gn">No.${fmtNo(st.latest)}</span>${st.rate ? ` <span class="sjtw-gm">· ${st.rate < 10 ? st.rate.toFixed(1) : Math.round(st.rate)}/min</span>` : ''}</div>`
        + (st.next ? line(S.getMode === 'number' ? 'Watching' : 'Next', st.next, left, nearFor())
          : `<div class="sjtw-gm">${S.getMode === 'number' && S.getTarget
            ? `No.${fmtNo(S.getTarget)} has gone by. Pick another number in Options.`
            : 'Pick a number to watch in Options → Enhancer → GET watcher.'}</div>`)
        + (st.big && st.big !== st.next ? line('Big', st.big, bigLeft, S.getBigNear) : '')
        + gotLine;
    }
    if (html !== getHtml) { getBox.innerHTML = html; getHtml = html; }
  }
  const STRIP_TYPE = /^image\/(jpeg|png|webp|gif)$/;
  const bytesStr = (b, at, n) => String.fromCharCode(...b.subarray(at, at + n));
  function joinBytes(parts) {
    const out = new Uint8Array(parts.reduce((n, p) => n + p.length, 0));
    let at = 0;
    for (const p of parts) { out.set(p, at); at += p.length; }
    return out;
  }
  function exifOrientation(seg) {
    if (seg.length < 18 || bytesStr(seg, 4, 6) !== 'Exif\0\0') return 0;
    const t = 10, le = seg[t] === 0x49;
    const u16 = o => (le ? seg[o] | seg[o + 1] << 8 : seg[o] << 8 | seg[o + 1]);
    const u32 = o => (le ? seg[o] | seg[o + 1] << 8 | seg[o + 2] << 16 | seg[o + 3] << 24
      : seg[o] << 24 | seg[o + 1] << 16 | seg[o + 2] << 8 | seg[o + 3]) >>> 0;
    const ifd = t + u32(t + 4);
    if (ifd + 2 > seg.length) return 0;
    for (let k = 0, n = u16(ifd); k < n; k++) {
      const e = ifd + 2 + k * 12;
      if (e + 12 > seg.length) break;
      if (u16(e) === 0x0112) { const v = u16(e + 8); return v >= 1 && v <= 8 ? v : 0; }
    }
    return 0;
  }
  const orientationSegment = v => new Uint8Array([0xFF, 0xE1, 0, 34, 0x45, 0x78, 0x69, 0x66, 0, 0,
    0x4D, 0x4D, 0, 0x2A, 0, 0, 0, 8, 0, 1, 0x01, 0x12, 0, 3, 0, 0, 0, 1, 0, v, 0, 0, 0, 0, 0, 0]);
  function stripJpeg(b) {
    if (b[0] !== 0xFF || b[1] !== 0xD8) return null;
    const parts = [b.subarray(0, 2)];
    let i = 2, changed = false, orient = 0, ended = false;
    while (i + 1 < b.length) {
      if (b[i] !== 0xFF) return null;
      const m = b[i + 1];
      if (m === 0xFF) { i++; continue; }
      if (m === 0xD9) { parts.push(b.subarray(i, i + 2)); i += 2; ended = true; break; }
      if ((m >= 0xD0 && m <= 0xD7) || m === 0x01) { parts.push(b.subarray(i, i + 2)); i += 2; continue; }
      if (i + 4 > b.length) return null;
      const end = i + 2 + (b[i + 2] << 8 | b[i + 3]);
      if (end > b.length || end < i + 4) return null;
      if (m === 0xDA) {
        let j = end;
        while (j + 1 < b.length && !(b[j] === 0xFF && b[j + 1] !== 0 && (b[j + 1] < 0xD0 || b[j + 1] > 0xD7))) j++;
        parts.push(b.subarray(i, j));
        i = j;
        continue;
      }
      const keep = !((m >= 0xE1 && m <= 0xEF && m !== 0xEE) || m === 0xFE)
        || (m === 0xE2 && bytesStr(b, i + 4, 11) === 'ICC_PROFILE');
      if (keep) parts.push(b.subarray(i, end));
      else {
        changed = true;
        if (m === 0xE1 && !orient) orient = exifOrientation(b.subarray(i, end));
      }
      i = end;
    }
    if (!ended) return null;
    if (i < b.length) changed = true;
    if (!changed) return null;
    if (orient > 1) parts.splice(parts[1]?.[1] === 0xE0 ? 2 : 1, 0, orientationSegment(orient));
    return joinBytes(parts);
  }
  function stripPng(b) {
    if (bytesStr(b, 0, 8) !== '\x89PNG\r\n\x1a\n') return null;
    const parts = [b.subarray(0, 8)];
    let i = 8, changed = false, ended = false;
    while (i + 12 <= b.length) {
      const len = (b[i] << 24 | b[i + 1] << 16 | b[i + 2] << 8 | b[i + 3]) >>> 0, type = bytesStr(b, i + 4, 4);
      const end = i + 12 + len;
      if (end > b.length) return null;
      if (/^(tEXt|zTXt|iTXt|eXIf|tIME)$/.test(type)) changed = true; else parts.push(b.subarray(i, end));
      i = end;
      if (type === 'IEND') { ended = true; break; }
    }
    if (!ended) return null;
    if (i < b.length) changed = true;
    return changed ? joinBytes(parts) : null;
  }
  function stripWebp(b) {
    if (bytesStr(b, 0, 4) !== 'RIFF' || bytesStr(b, 8, 4) !== 'WEBP') return null;
    const parts = [];
    let i = 12, changed = false;
    while (i + 8 <= b.length) {
      const type = bytesStr(b, i, 4), size = (b[i + 4] | b[i + 5] << 8 | b[i + 6] << 16 | b[i + 7] << 24) >>> 0;
      const end = Math.min(b.length, i + 8 + size + (size & 1));
      if (i + 8 + size > b.length) return null;
      if (type === 'EXIF' || type === 'XMP ') changed = true;
      else {
        if (type === 'VP8X') b[i + 8] &= ~0x0C;
        parts.push(b.subarray(i, end));
      }
      i = end;
    }
    if (!changed) return null;
    const body = joinBytes(parts), n = body.length + 4;
    return joinBytes([new Uint8Array([0x52, 0x49, 0x46, 0x46, n & 255, n >> 8 & 255, n >> 16 & 255, n >>> 24, 0x57, 0x45, 0x42, 0x50]), body]);
  }
  function stripGif(b) {
    const sig = bytesStr(b, 0, 6);
    if (sig !== 'GIF87a' && sig !== 'GIF89a') return null;
    if (b.length < 13) return null;
    const packed = b[10];
    let i = 13;
    if (packed & 0x80) i += 3 * (1 << ((packed & 7) + 1));
    if (i > b.length) return null;
    const parts = [b.subarray(0, i)];
    const skipSub = from => {
      let j = from;
      while (j < b.length) {
        const len = b[j];
        if (len === 0) return j + 1;
        j += 1 + len;
      }
      return -1;
    };
    let changed = false, ended = false;
    while (i < b.length) {
      const sep = b[i];
      if (sep === 0x3B) { parts.push(b.subarray(i, i + 1)); i += 1; ended = true; break; }
      if (sep === 0x2C) {
        if (i + 11 > b.length) return null;
        const ip = b[i + 9];
        let j = i + 10;
        if (ip & 0x80) j += 3 * (1 << ((ip & 7) + 1));
        if (j + 1 > b.length) return null;
        const end = skipSub(j + 1);
        if (end < 0) return null;
        parts.push(b.subarray(i, end));
        i = end;
        continue;
      }
      if (sep === 0x21) {
        if (i + 3 > b.length) return null;
        const label = b[i + 1];
        const end = skipSub(i + 2);
        if (end < 0) return null;
        const drop = label === 0xFE
          || (label === 0xFF && b[i + 2] === 11 && bytesStr(b, i + 3, 11) === 'XMP DataXMP');
        if (drop) changed = true; else parts.push(b.subarray(i, end));
        i = end;
        continue;
      }
      return null;
    }
    if (!ended) return null;
    if (i < b.length) changed = true;
    return changed ? joinBytes(parts) : null;
  }
  async function stripFile(file) {
    if (!STRIP_TYPE.test(file.type)) return file;
    try {
      const b = new Uint8Array(await file.arrayBuffer());
      const out = file.type === 'image/jpeg' ? stripJpeg(b)
        : file.type === 'image/png' ? stripPng(b)
        : file.type === 'image/gif' ? stripGif(b)
        : stripWebp(b);
      return out ? new File([out], file.name, { type: file.type, lastModified: Date.now() }) : file;
    } catch (err) {
      console.warn('[enhancer] could not strip metadata from', file.name, err);
      return file;
    }
  }
  async function strippedTransfer(files) {
    const dt = new DataTransfer();
    for (const f of files) dt.items.add(await stripFile(f));
    return dt;
  }
  function setupUploadPrivacy() {
    const reissued = new WeakSet();
    const hasImages = files => [...(files || [])].some(f => STRIP_TYPE.test(f.type));
    const probe = () => { const t = new DataTransfer(); t.items.add(new File(['x'], 'x.png', { type: 'image/png' })); return t; };
    let dropOk = false, pasteOk = false;
    try { dropOk = new DragEvent('drop', { dataTransfer: probe() }).dataTransfer?.files.length === 1; } catch {  }
    try { pasteOk = new ClipboardEvent('paste', { clipboardData: probe() }).clipboardData?.files.length === 1; } catch {  }
    addEventListener('change', e => {
      const input = e.target;
      if (!S.stripMeta || reissued.has(e) || !(input instanceof HTMLInputElement) || input.type !== 'file' || !hasImages(input.files)) return;
      e.stopImmediatePropagation();
      strippedTransfer([...input.files]).then(dt => {
        input.files = dt.files;
        const ev = new Event('change', { bubbles: true });
        reissued.add(ev);
        input.dispatchEvent(ev);
      });
    }, true);
    addEventListener('drop', e => {
      if (!S.stripMeta || !dropOk || reissued.has(e) || !e.target.closest?.('form, .dropzone') || !hasImages(e.dataTransfer?.files)) return;
      e.preventDefault();
      e.stopImmediatePropagation();
      const { target, clientX, clientY } = e;
      strippedTransfer([...e.dataTransfer.files]).then(dt => {
        const ev = new DragEvent('drop', { bubbles: true, cancelable: true, clientX, clientY, dataTransfer: dt });
        reissued.add(ev);
        target.dispatchEvent(ev);
      });
    }, true);
    addEventListener('paste', e => {
      const data = e.clipboardData;
      if (!S.stripMeta || !pasteOk || reissued.has(e) || !data || data.types.includes('text/plain') || !hasImages(data.files)) return;
      e.preventDefault();
      e.stopImmediatePropagation();
      const target = e.target;
      strippedTransfer([...data.files]).then(dt => {
        const ev = new ClipboardEvent('paste', { bubbles: true, cancelable: true, clipboardData: dt });
        reissued.add(ev);
        target.dispatchEvent(ev);
      });
    }, true);
  }
  const LASTPOST = 'sjtw:lastPost';
  const FLOOD_RE = /flood|too fast|too quickly|too soon|posting too|wait \d+ ?s(ec|econds?)?\b|cooldown/i;
  let held = null, resending = false, resendRetry = false, lastSent = null;
  const postButton = (form, submitter) => (submitter?.isConnected ? submitter
    : form.querySelector('input[type="submit"], button[type="submit"]'));
  const buttonText = btn => (btn ? (btn.tagName === 'INPUT' ? btn.value : btn.textContent) : '');
  function setButtonText(btn, text) {
    if (!btn) return;
    if (btn.tagName === 'INPUT') { if (btn.value !== text) btn.value = text; } else if (btn.textContent !== text) btn.textContent = text;
  }
  function releaseHeld(send) {
    const h = held;
    if (!h) return;
    held = null;
    clearInterval(h.timer);
    setButtonText(h.btn, h.label);
    if (h.btn) h.btn.title = h.title;
    if (!send || !h.form.isConnected) return;
    resending = true;
    resendRetry = h.retry;
    try { h.form.requestSubmit(h.submitter?.isConnected ? h.submitter : undefined); } catch { h.btn?.click(); }
    resending = false;
  }
  function holdPost(form, submitter, wait, retry = false) {
    releaseHeld(false);
    const btn = postButton(form, submitter), until = Date.now() + wait;
    held = { form, submitter, btn, retry, label: buttonText(btn), title: btn?.title || '', timer: 0 };
    if (btn) btn.title = 'Click to cancel';
    const tick = () => {
      const left = Math.ceil((until - Date.now()) / 1000);
      if (left <= 0) return releaseHeld(true);
      setButtonText(btn, `Post in ${left}s`);
    };
    held.timer = setInterval(tick, 250);
    tick();
  }
  function noteSent(form, submitter, retried) {
    writeJSON(LASTPOST, Date.now());
    lastSent = { form, submitter, retried, ts: Date.now() };
  }
  function setupCooldownSend() {
    addEventListener('submit', e => {
      const form = e.target;
      if (!(form instanceof HTMLFormElement) || !form.querySelector('textarea[name="body"]')) return;
      if (resending) return noteSent(form, e.submitter, resendRetry);
      if (held) { e.preventDefault(); e.stopImmediatePropagation(); return releaseHeld(false); }
      const wait = (+readJSON(LASTPOST, 0) || 0) + S.cooldownSecs * 1000 - Date.now();
      if (S.cooldownSend && wait > 1000) {
        e.preventDefault();
        e.stopImmediatePropagation();
        return holdPost(form, e.submitter, wait);
      }
      noteSent(form, e.submitter, false);
    }, true);
    try {
      const nativeAlert = window.alert;
      window.alert = function (msg) {
        const last = lastSent;
        if (S.cooldownSend && last && !last.retried && Date.now() - last.ts < 60_000 && last.form.isConnected && FLOOD_RE.test(String(msg))) {
          last.retried = true;
          setTimeout(() => holdPost(last.form, last.submitter, S.cooldownSecs * 1000, true));
          return undefined;
        }
        return nativeAlert.apply(this, arguments);
      };
    } catch {  }
  }
  let pageSrc;
  function setSrc(el, url) {
    if (pageSrc === undefined) {
      pageSrc = null;
      try {
        const w = window.wrappedJSObject;
        if (w) {
          w.eval('window.__sjtwSrc = function (el, url) { el.src = url; };');
          pageSrc = w.__sjtwSrc || null;
        }
      } catch {  }
    }
    if (pageSrc) { try { pageSrc(el, url); return; } catch {  } }
    el.src = url;
  }
  const GAL_VIDEO = /\.(webm|mp4|m4v|mov)$/i;
  const safeDecode = s => { try { return decodeURIComponent(s); } catch { return s; } };
  function galleryItems() {
    const out = [], seen = new Set();
    document.querySelectorAll('div.post .files a[href] > img, div.post a[href*="/src/"] > img').forEach(img => {
      const a = img.parentElement, post = img.closest('div.post');
      if (seen.has(a) || !post) return;
      seen.add(a);
      const file = img.closest('.file') || post;
      let full = a.href, player = null;
      if (/player\.php$/i.test(a.pathname)) {
        player = new URLSearchParams(a.search);
        if (player.get('v')) full = new URL(player.get('v'), location.href).href;
      }
      let fullUrl;
      try { fullUrl = new URL(full, location.href); } catch { return; }
      if (fullUrl.protocol !== 'http:' && fullUrl.protocol !== 'https:') return;
      full = fullUrl.href;
      const path = fullUrl.pathname;
      const name = file.querySelector('a.filename-download-link[download]')?.getAttribute('download')
        || player?.get('t') || [...file.querySelectorAll('.fileinfo a')].map(x => x.textContent.trim()).find(t => t && !/player\.php/i.test(t))
        || safeDecode(path.split('/').pop());
      out.push({ full, thumb: img.currentSrc || img.src, post, no: +post.id.split('_')[1] || 0, name, video: GAL_VIDEO.test(path) });
    });
    return out;
  }
  let gal = null;
  let framedOnly = false;
  function openGallery() {
    if (!S.gallery || gal) return;
    const items = galleryItems();
    if (!items.length) return;
    const i = Math.max(0, items.findIndex(x => x.post.getBoundingClientRect().bottom > 0));
    const box = document.createElement('dialog');
    box.id = 'sjtw-gallery';
    box.setAttribute('aria-label', 'Image gallery');
    box.innerHTML = `<div class="sjtw-gbar"><span class="sjtw-gpos"></span><a class="sjtw-gname" target="_blank" rel="noopener"></a>
      <a class="sjtw-gpost" href="javascript:void(0)" title="Go to this post"></a><span class="sjtw-gsp"></span>
      <a class="sjtw-gdl" title="Download">&#10515;</a><a class="sjtw-gx" href="javascript:void(0)" title="Close (Esc)">&times;</a></div>
      <div class="sjtw-gstage"><a class="sjtw-gprev" href="javascript:void(0)" title="Previous (&larr;)">&lsaquo;</a>
      <div class="sjtw-gmedia"></div><div class="sjtw-gnote" hidden></div><a class="sjtw-gnext" href="javascript:void(0)" title="Next (&rarr;)">&rsaquo;</a></div>
      <div class="sjtw-gstrip"></div>`;
    const strip = box.querySelector('.sjtw-gstrip');
    items.forEach((x, k) => {
      const t = document.createElement('img');
      t.loading = 'lazy';
      setSrc(t, x.thumb);
      t.dataset.i = k;
      t.title = x.name;
      strip.append(t);
    });
    box.addEventListener('click', e => {
      const t = e.target;
      if (t.closest('.sjtw-gprev, .sjtw-gnext, .sjtw-gx, .sjtw-gpost')) e.preventDefault();
      if (t.closest('.sjtw-gx') || t === box || t.classList.contains('sjtw-gstage')) return closeGallery();
      if (t.closest('.sjtw-gprev')) return showGallery(gal.i - 1);
      if (t.closest('.sjtw-gnext')) return showGallery(gal.i + 1);
      if (t.closest('.sjtw-gpost')) return closeGallery(true);
      if (t.dataset.i) showGallery(+t.dataset.i);
    });
    box.addEventListener('wheel', e => {
      e.preventDefault();
      if (e.target.closest('.sjtw-gstrip')) strip.scrollLeft += e.deltaY || e.deltaX;
    }, { passive: false });
    box.addEventListener('cancel', e => { e.preventDefault(); closeGallery(); });
    document.documentElement.append(box);
    document.documentElement.classList.add('sjtw-galopen');
    gal = { box, items, i: -1 };
    try { box.showModal(); } catch { box.setAttribute('open', ''); }
    showGallery(i);
  }
  function showGallery(i) {
    const { box, items } = gal, n = items.length;
    i = ((i % n) + n) % n;
    if (i === gal.i) return;
    gal.i = i;
    const x = items[i], media = box.querySelector('.sjtw-gmedia');
    media.querySelector('video')?.pause();
    const note = box.querySelector('.sjtw-gnote');
    note.hidden = true;
    const failed = () => {
      if (gal?.items[gal.i] !== x) return;
      console.warn('[enhancer] gallery could not load', x.full);
      note.innerHTML = 'Couldn\'t load the full file. <a target="_blank" rel="noopener">Open it</a>';
      note.querySelector('a').href = x.full;
      note.hidden = false;
    };
    const framed = () => {
      if (gal?.items[gal.i] !== x) return;
      const f = document.createElement('iframe');
      f.className = 'sjtw-gframe';
      f.title = x.name;
      f.setAttribute('sandbox', 'allow-same-origin');
      f.addEventListener('load', () => {
        let type = '';
        try { type = f.contentDocument?.contentType || ''; } catch {  }
        if (/^(image|video|audio)\//.test(type) || gal?.items[gal.i] !== x) return;
        const t = document.createElement('img');
        setSrc(t, x.thumb);
        t.className = 'sjtw-gthumb';
        media.replaceChildren(t);
        failed();
      });
      setSrc(f, x.full);
      const parts = [f];
      if (!x.video) { const cover = document.createElement('div'); cover.className = 'sjtw-gcover'; parts.push(cover); }
      media.replaceChildren(...parts);
    };
    const refused = () => { framedOnly = true; framed(); };
    const el = document.createElement(x.video ? 'video' : 'img');
    if (x.video) {
      Object.assign(el, { controls: true, autoplay: true, loop: true, playsInline: true });
      el.addEventListener('error', refused);
      if (!framedOnly) setSrc(el, x.full);
    } else {
      el.decoding = 'async';
      setSrc(el, x.thumb);
      el.className = 'sjtw-gthumb';
      if (!framedOnly) {
        const full = new Image();
        full.onload = () => { if (gal?.items[gal.i] === x) { setSrc(el, x.full); el.classList.remove('sjtw-gthumb'); } };
        full.onerror = refused;
        setSrc(full, x.full);
      }
    }
    media.replaceChildren(el);
    if (framedOnly) framed();
    else for (const k of [i + 1, i - 1]) { const y = items[(k + n) % n]; if (!y.video) setSrc(new Image(), y.full); }
    box.querySelector('.sjtw-gpos').textContent = `${i + 1} / ${n}`;
    const name = box.querySelector('.sjtw-gname');
    name.textContent = x.name;
    name.href = x.full;
    box.querySelector('.sjtw-gpost').textContent = x.no ? `No.${x.no}` : '';
    const dl = box.querySelector('.sjtw-gdl');
    dl.href = x.full;
    dl.setAttribute('download', x.name);
    box.querySelector('.sjtw-gstrip img.on')?.classList.remove('on');
    const thumb = box.querySelector(`.sjtw-gstrip img[data-i="${i}"]`);
    if (thumb) {
      thumb.classList.add('on');
      const strip = thumb.parentElement;
      strip.scrollLeft = thumb.offsetLeft - (strip.clientWidth - thumb.offsetWidth) / 2;
    }
  }
  function closeGallery(toPost = false) {
    if (!gal) return;
    const post = gal.items[gal.i]?.post;
    gal.box.querySelector('video')?.pause();
    try { gal.box.close(); } catch {  }
    gal.box.remove();
    gal = null;
    document.documentElement.classList.remove('sjtw-galopen');
    if (toPost && post?.isConnected) {
      post.scrollIntoView({ block: 'center' });
      post.classList.remove('sjtw-flashpost');
      void post.offsetWidth;
      post.classList.add('sjtw-flashpost');
    }
  }
  document.addEventListener('keydown', e => {
    if (gal) {
      const go = { ArrowLeft: -1, ArrowRight: 1 }[e.key];
      if (go) showGallery(gal.i + go);
      else if (e.key === 'Home') showGallery(0);
      else if (e.key === 'End') showGallery(gal.items.length - 1);
      else if (e.key === 'Escape') closeGallery();
      else return;
      e.preventDefault();
      e.stopPropagation();
      return;
    }
    if (!S.gallery || !S.hotkeys || !e.altKey || e.ctrlKey || e.metaKey || e.shiftKey || e.code !== 'KeyG') return;
    if (e.target.closest?.('input, textarea, select, [contenteditable]')) return;
    e.preventDefault();
    openGallery();
  }, true);
  document.addEventListener('click', e => {
    if (!e.target.closest?.('.sjtw-gal-link')) return;
    e.preventDefault();
    openGallery();
  });
  function addGalleryLink() {
    const intro = here && document.querySelector('div.thread div.post.op .intro');
    const link = document.querySelector('.sjtw-gal-link');
    if (!S.gallery || !intro) { link?.remove(); return; }
    if (link) return;
    const a = document.createElement('a');
    a.className = 'sjtw-gal-link';
    a.href = 'javascript:void(0)';
    a.textContent = '[Gallery]';
    a.title = 'Every image in this thread, full-screen (Alt+G)';
    intro.append(' ', a);
  }
  let atBottom = false, followMax = 0, bottomFrame = 0;
  const nearBottom = () => innerHeight + scrollY >= document.documentElement.scrollHeight - 250;
  addEventListener('scroll', () => {
    if (bottomFrame) return;
    bottomFrame = requestAnimationFrame(() => { bottomFrame = 0; atBottom = nearBottom(); });
  }, { passive: true });
  function followNew() {
    if (!here) return;
    const max = maxPostNo(document);
    const grew = followMax && max > followMax;
    followMax = max;
    if (!grew || !S.followNew || !atBottom || gal || !window.getSelection()?.isCollapsed) return;
    const smooth = !matchMedia('(prefers-reduced-motion: reduce)').matches;
    window.scrollTo({ top: document.documentElement.scrollHeight, behavior: smooth ? 'smooth' : 'auto' });
  }
  const CARRY = 'sjtw:carry';
  function reloadWithIntegrity(form) {
    const val = n => form?.querySelector(`[name="${n}"]`)?.value || '';
    try {
      sessionStorage.setItem(CARRY, JSON.stringify({ path: location.pathname, body: val('body'), subject: val('subject'), email: val('email'), name: val('name') }));
      sessionStorage.setItem('sjtw:integrityOnce', '1');
    } catch {  }
    location.reload();
  }
  function restoreCarry() {
    let c = null;
    try { c = JSON.parse(sessionStorage.getItem(CARRY)); sessionStorage.removeItem(CARRY); } catch {  }
    const form = c?.path === location.pathname && document.querySelector('textarea[name="body"]')?.form;
    if (!form) return;
    for (const k of ['body', 'subject', 'email', 'name']) {
      const f = form.querySelector(`[name="${k}"]`);
      if (f && !f.value && c[k]) f.value = c[k];
    }
  }
  function renderIntegrity() {
    const st = INTEGRITY.state;
    document.querySelectorAll('textarea[name="body"]').forEach(box => {
      const btn = box.form?.querySelector('input[type="submit"], button[type="submit"]');
      let note = box.form?.querySelector('.sjtw-integ');
      if (st.mode === 'on' || !btn) { note?.remove(); return; }
      if (!note) { note = document.createElement('span'); note.className = 'sjtw-integ'; btn.after(note); }
      const [text, tip] =
        st.mode === 'blocked' ? ['integrity.js off', `Not running${INTEGRITY.hits() ? ` (${INTEGRITY.hits()} load${INTEGRITY.hits() === 1 ? '' : 's'} stopped)` : ''}. Posting needs it — use “reload with it on” for this page.`]
          : ['integrity.js on', 'Reloaded with it running so you can post here.'];
      const html = `${escHtml(text)}${st.mode === 'blocked' ? ' · <a href="javascript:void(0)">reload with it on</a>' : ''}`;
      note.classList.remove('warn');
      if (note.title !== tip) note.title = tip;
      if (note.innerHTML !== html) note.innerHTML = html;
    });
  }
  document.addEventListener('click', e => {
    const a = e.target.closest?.('.sjtw-integ a');
    if (!a) return;
    e.preventDefault();
    reloadWithIntegrity(a.closest('form'));
  });
  INTEGRITY.onChange(() => renderIntegrity());
  buildPanel();
  if (loadMeta().version !== VERSION) {
    patchMeta({ version: VERSION, blocks: 0, blockedUrl: null, backoffUntil: 0, lastErr: null, lastPoll: 0 });
  }
  setupAutoWatch();
  setupEnhancements();
  setupUploadPrivacy();
  setupCooldownSend();
  restoreCarry();
  renderIntegrity();
  addGalleryLink();
  atBottom = nearBottom();
  followNew();
  addToggles();
  coverPassword();
  addEmailTools();
  addQuoteButtons();
  addCommentTools();
  addPickers();
  markYouLinks();
  applyCatalogFilter();
  render();
  if (!setupOptionsTab()) {
    let tries = 0;
    const wait = setInterval(() => {
      if (setupOptionsTab()) return clearInterval(wait);
      if (++tries > 60) {
        clearInterval(wait);
        console.warn('[enhancer] the site\'s Options window never appeared (#options_tablist is missing)');
      }
    }, 500);
  }
  followUpdater();
  renderStatus();
  markHereSeen('load');
  getFromPage();
  renderGet();
  let themeTimer;
  const themeSoon = () => { clearTimeout(themeTimer); themeTimer = setTimeout(applyTheme, 100); };
  document.addEventListener('load', e => { if (e.target.matches?.('link[rel~="stylesheet"]')) themeSoon(); }, true);
  new MutationObserver(records => { if (!records.every(r => r.target.nodeName === 'TITLE')) themeSoon(); }).observe(document.head, {
    childList: true, subtree: true, attributes: true, attributeFilter: ['href', 'disabled'],
  });
  let moTimer;
  const OURS = '#sjtw, #sjtw-frame, #sjtw-mass, .sjtw-modal, .sjtw-toggle, .sjtw-pick, .sjtw-pick-link, .sjtw-pick-links, .sjtw-quotes, .sjtw-cq, .sjtw-fw, .sjtw-menu, .sjtw-guide, #sjtw-idmenu, .sjtw-probe, .sjtw-cbtn, #sjtw-cmenu, #sjtw-hidbar, #sjtw-get, .sjtw-integ, #sjtw-gallery, .sjtw-gal-link';
  const isOurs = n => n.nodeType === 1 && (n.matches(OURS) || n.closest(OURS));
  new MutationObserver(records => {
    if (records.every(r => isOurs(r.target) || [...r.addedNodes, ...r.removedNodes].every(isOurs))) return;
    clearTimeout(moTimer);
    moTimer = setTimeout(() => { addToggles(); coverPassword(); addEmailTools(); addQuoteButtons(); addCommentTools(); addPickers(); markYouLinks(); applyCatalogFilter(); markHereSeen(); getFromPage(); renderIntegrity(); addGalleryLink(); followNew(); watchOwnNewThread(); }, 300);
  }).observe(document.body, { childList: true, subtree: true });
  document.addEventListener('visibilitychange', () => {
    markHereSeen(true);
    if (document.hidden) return;
    const { blocks, lastErr } = loadMeta();
    if (blocks && Date.now() - (lastErr?.ts || 0) > 10_000) forcePoll();
    renderStatus();
  });
  window.addEventListener('storage', e => {
    if (e.key === KEY || e.key === null) { render(); refreshToggles(); }
    if (e.key === SETTINGS || e.key === null) {
      S = loadSettings(); applyAppearance(); render();
      optionsForm?._fill();
      addPickers(); markYouLinks(); addCommentTools(); addEmailTools(); addGalleryLink();
    }
    if (e.key === OWN || e.key === 'own_posts') { markYouLinks(); watchOwnNewThread(); }
    if (e.key === GETS || e.key === SETTINGS || e.key === null) renderGet();
    if (e.key === 'postFilter') applyCatalogFilter();
    if (e.key === UI) applyUI();
  });
  window.addEventListener('online', () => patchMeta({ lastPoll: 0 }));
  window.addEventListener('pageshow', e => {
    if (!e.persisted) return;
    S = loadSettings();
    applyAppearance();
    applyUI();
    render();
    refreshToggles();
    markHereSeen(true);
  });
  window.addEventListener('pagehide', () => {
    if (readJSON(LOCK, null)?.id === TAB_ID) localStorage.removeItem(LOCK);
  });
  setInterval(() => {
    const now = Date.now();
    const meta = loadMeta();
    followUpdater();
    const scheduled = siteUpdater()
      ? meta.lastPoll === 0 || meta.blocks > 0 || now >= (meta.lastPoll || 0) + QUIET_MAX_MS
      : S.live && now >= (meta.lastPoll || 0) + CHECK_SECS * 1000;
    const due = S.live && scheduled && now >= (meta.backoffUntil || 0);
    if (S.watcher && tryLead() && due && !polling && navigator.onLine) poll();
    getTick();
    if (!document.hidden) renderGet();
    if (!document.hidden) renderStatus();
    applyTitle(totalUnreadCache);
  }, 1000);
}
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', sjtwMain, { once: true });
else sjtwMain();
