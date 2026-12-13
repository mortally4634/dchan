// ==UserScript==
// @name         Soyjak Party Threadwatcher by Doot
// @namespace    https://soyjak.st/
// @version      2.1.8
// @description  Watch threads on soyjak.st and track unread replies in a floating panel.
// @match        https://soyjak.st/*
// @match        https://www.soyjak.st/*
// @grant        none
// @run-at       document-idle
// @noframes
// @license      GPL-3.0-or-later
// @downloadURL https://update.greasyfork.org/scripts/600983/Soyjak%20Party%20Threadwatcher%20by%20Doot.user.js
// @updateURL https://update.greasyfork.org/scripts/600983/Soyjak%20Party%20Threadwatcher%20by%20Doot.meta.js
// ==/UserScript==

/*
 * Copyright (C) 2026 Doot
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

(function () {
  'use strict';

  // The site's banner/ads are same-origin iframes; only run in the top-level page
  let framed;
  try { framed = window.top !== window.self || window.frameElement != null; } catch { framed = true; }
  if (framed) return;
  // Bail if another copy of this script already ran on the page
  if (window.__sjtwLoaded || document.getElementById('sjtw')) return;
  window.__sjtwLoaded = true;
  const VERSION = typeof GM_info !== 'undefined' ? GM_info.script.version : '?';

  // ---------- config ----------
  const KEY = 'sjtw:threads';       // watched threads
  const LOCK = 'sjtw:pollLock';     // which tab is currently polling
  const META = 'sjtw:meta';         // shared poll timing (last poll, backoff, progress)
  const UI = 'sjtw:ui';             // panel UI state (collapsed, position)
  const SETTINGS = 'sjtw:settings'; // user settings
  const PENDING = 'sjtw:pending';   // pending auto-watch flags across redirects
  const LOCK_TTL = 5000;            // leader heartbeats every second; stale after this
  const SETTINGS_REV = 4;           // bump to migrate stored settings
  const LOAD_MS = 20_000;           // time allowed for one thread page to load
  const BLOCK_MS = 30_000;          // pause after a failed load, doubles each time
  const BLOCK_MAX_MS = 5 * 60_000;
  const CHECK_SECS = 5;             // countdown between rounds
  const QUIET_MAX_MS = 60_000;      // slowest check rate for a thread with no new posts
  const TAB_ID = Math.random().toString(36).slice(2);

  const DEFAULTS = {
    live: true,            // the Auto box: check every CHECK_SECS
    sort: 'added',         // unread | activity | added | board
    width: 265,            // max panel width (px); the panel shrinks to fit its contents
    fontSize: 12,          // panel font size (px)
    titleBadge: true,      // prefix the tab title with the new-reply count
    notify: false,         // desktop notifications on new replies
    sound: true,           // beep on new replies
    autoRemove404: true,   // drop threads as soon as they 404
    autoWatchReply: false, // auto-watch threads you reply to
    autoWatchCreate: true, // auto-watch threads you create
  };

  // ---------- storage ----------
  const readJSON = (k, fallback) => { try { return JSON.parse(localStorage.getItem(k)) ?? fallback; } catch { return fallback; } };
  const writeJSON = (k, v) => localStorage.setItem(k, JSON.stringify(v));

  const load = () => readJSON(KEY, {});
  const save = t => writeJSON(KEY, t);
  // Re-read before every write so we never clobber changes made by another tab.
  function update(fn) { const t = load(); fn(t); save(t); render(); }

  const loadUI = () => readJSON(UI, {});
  const saveUI = u => writeJSON(UI, u);
  const loadMeta = () => readJSON(META, {});
  const patchMeta = p => writeJSON(META, { ...loadMeta(), ...p });

  const loadSettings = () => {
    const stored = readJSON(SETTINGS, {});
    // Pre-live versions defaulted to 30s checks; move those users onto live updates
    delete stored.interval; // replaced by the live on/off setting in rev 3
    return { ...DEFAULTS, ...stored, rev: SETTINGS_REV };
  };
  let S = loadSettings();
  const saveSettings = s => { S = { ...DEFAULTS, ...s, rev: SETTINGS_REV }; writeJSON(SETTINGS, S); };

  // ---------- page detection ----------
  // vichan thread URLs: /board/thread/123.html (also /res/, and +50/-50 variants)
  const THREAD_RE = /^\/([^/]+)\/(res|thread)\/(\d+)(?:[+-]\w+)?\.html/;
  const here = (() => {
    const m = location.pathname.match(THREAD_RE);
    return m ? { board: m[1], dir: m[2], no: +m[3] } : null;
  })();
  const keyOf = (board, no) => `${board}/${no}`;
  const hereKey = here ? keyOf(here.board, here.no) : null;

  function resolveJsonUrl(w) {
    const raw = (w && w.jsonUrl) ||
      (w && w.url ? w.url.replace(/\.html(?=$|[?#])/, '.json') : '') ||
      (w && w.board && w.no ? `/${w.board}/thread/${w.no}.json` : '');
    if (!raw) return null;
    try {
      return new URL(raw, location.origin).href;
    } catch {
      return null;
    }
  }

  function maxPostNo(root) {
    let max = 0;
    root.querySelectorAll('div.post[id^="reply_"], div.post[id^="op_"]').forEach(p => {
      const n = +p.id.split('_')[1];
      if (n > max) max = n;
    });
    return max;
  }

  // Extract thread info from an OP element (works on index and thread pages)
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

  // ---------- watch toggles on OPs and catalog cards ----------
  function makeToggle(info) {
    const a = document.createElement('a');
    a.className = 'sjtw-toggle';
    a.href = 'javascript:void(0)';
    a.dataset.key = keyOf(info.board, info.no);
    a.addEventListener('click', e => {
      e.preventDefault();
      e.stopPropagation(); // catalog cards can have their own click handlers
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

  // Catalog cards have no post markup: find each thumbnail link that points at a thread
  const IS_CATALOG = /catalog/i.test(location.pathname);
  const BOARD_LABEL_RE = /^\/[^/\s]+\/$/; // the "/soy/" label on a card
  function addCatalogToggles() {
    if (!IS_CATALOG) return;
    document.querySelectorAll('a[href]').forEach(thumb => {
      if (!thumb.querySelector('img')) return;
      const m = new URL(thumb.href, location.origin).pathname.match(THREAD_RE);
      if (!m) return;
      const card = thumb.closest('.mix, .thread, .catalog-thread, li') || thumb.parentElement;
      if (card.querySelector('.sjtw-toggle')) return;
      const [, board, dir, no] = m;

      // Subject: an explicit .subject, else the card's teaser text minus the "R: / I:" counts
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

      // Put it on the "/soy/" line if the card has one, else after the "R: x / I: y" counts
      const label = [...card.querySelectorAll('a, span, div, p')]
        .find(n => n !== thumb && !n.contains(thumb) && BOARD_LABEL_RE.test(n.textContent.trim()));
      const spot = label || card.querySelector('.replies strong, strong');
      if (spot) spot.after(' ', toggle); else card.append(toggle);
    });
  }

  function refreshToggles() {
    const t = load();
    document.querySelectorAll('.sjtw-toggle').forEach(a => {
      const label = t[a.dataset.key] ? '[Unwatch]' : '[Watch]';
      if (a.textContent !== label) a.textContent = label;
    });
  }

  function watchThread(info, minSeenNo = null) {
    const k = keyOf(info.board, info.no);
    if (load()[k]) return;
    update(t => {
      if (t[k]) return;
      let max = info.thread ? maxPostNo(info.thread) : null;
      if (minSeenNo != null) max = Math.max(max || 0, minSeenNo);
      t[k] = {
        board: info.board, no: info.no, url: info.url, jsonUrl: info.jsonUrl,
        subject: info.subject, seenNo: max, lastNo: max, unread: 0,
        replies: info.thread ? info.thread.querySelectorAll('div.post.reply').length : 0,
        dead: false, added: Date.now(), checked: 0, lastTime: 0,
      };
      patchMeta({ lastPoll: 0 }); // check the new thread on the next tick
    });
    refreshToggles();
  }

  function toggleWatch(info) {
    const k = keyOf(info.board, info.no);
    if (load()[k]) {
      update(t => { delete t[k]; });
      refreshToggles();
    } else {
      watchThread(info);
    }
  }

  // ---------- auto-watch on post / thread creation ----------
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

  function setupAutoWatch() {
    // 1. Check if we just landed on a thread after submitting a post/thread form
    const pending = readJSON(PENDING, null);
    if (pending && Date.now() - pending.ts < 60_000) {
      if (here && pending.board === here.board) {
        if (pending.type === 'create' && S.autoWatchCreate) {
          localStorage.removeItem(PENDING);
          watchCurrentThread();
        } else if (pending.type === 'reply' && pending.no === here.no && S.autoWatchReply) {
          localStorage.removeItem(PENDING);
          watchCurrentThread();
        }
      }
    } else if (pending) {
      localStorage.removeItem(PENDING);
    }

    // 2. Listen for vichan's custom AJAX post event (fired when quick-reply or inline post succeeds)
    document.addEventListener('ajax_after_post', e => {
      const postNo = +e?.detail?.id || null;
      if (here && S.autoWatchReply) {
        watchCurrentThread(postNo);
      } else if (!here && S.autoWatchCreate) {
        // Fallback if a thread is created via AJAX without immediate navigation
        const board = location.pathname.split('/')[1];
        if (board) writeJSON(PENDING, { type: 'create', board, ts: Date.now() });
      }
    });

    // 3. Intercept standard HTML form submissions (post.php)
    document.addEventListener('submit', e => {
      const form = e.target;
      if (!(form instanceof HTMLFormElement)) return;
      const action = form.getAttribute('action') || '';
      if (!/post\.php/i.test(action) && !form.querySelector('textarea[name="body"]')) return;

      const threadInput = form.querySelector('input[name="thread"]');
      const boardInput = form.querySelector('input[name="board"]');
      const board = boardInput?.value || here?.board || location.pathname.split('/')[1];
      if (!board) return;

      if (threadInput && threadInput.value) {
        // Replying to an existing thread
        if (!S.autoWatchReply) return;
        const no = +threadInput.value;
        if (here && here.board === board && here.no === no) {
          // Record pending in case the form does a full page reload, and also watch immediately
          writeJSON(PENDING, { type: 'reply', board, no, ts: Date.now() });
          watchCurrentThread();
        } else {
          writeJSON(PENDING, { type: 'reply', board, no, ts: Date.now() });
        }
      } else {
        // Creating a new thread
        if (!S.autoWatchCreate) return;
        writeJSON(PENDING, { type: 'create', board, ts: Date.now() });
      }
    }, true);
  }

  // ---------- mark current thread as read ----------
  function markHereSeen() {
    if (!here || document.hidden) return;
    const w = load()[hereKey];
    if (!w) return;
    const max = maxPostNo(document);
    // Only clear the badge once the page has actually loaded the newest known post
    const caughtUp = max >= (w.lastNo || 0);
    if (max <= w.seenNo && !(caughtUp && w.unread)) return;
    update(t => {
      const cur = t[hereKey];
      if (!cur) return;
      cur.seenNo = Math.max(cur.seenNo, max);
      cur.lastNo = Math.max(cur.lastNo || 0, max);
      if (caughtUp) cur.unread = 0;
      cur.replies = document.querySelectorAll('div.post.reply').length;
    });
  }

  // ---------- alerts ----------
  let audioCtx;
  function beep() {
    try {
      audioCtx ||= new AudioContext();
      audioCtx.resume();
      const o = audioCtx.createOscillator(), g = audioCtx.createGain(), now = audioCtx.currentTime;
      o.frequency.value = 880;
      g.gain.setValueAtTime(0.08, now);
      g.gain.exponentialRampToValueAtTime(0.0001, now + 0.25);
      o.connect(g).connect(audioCtx.destination);
      o.start(now);
      o.stop(now + 0.25);
    } catch { /* autoplay blocked or no audio */ }
  }

  function notifyNew(w, n) {
    if (!S.notify || !('Notification' in window) || Notification.permission !== 'granted') return;
    const note = new Notification(`/${w.board}/ ${w.no} — ${n} new repl${n === 1 ? 'y' : 'ies'}`, {
      body: w.subject || '', tag: keyOf(w.board, w.no), icon: '/favicon.ico',
    });
    note.onclick = () => { window.focus(); location.href = `${w.url}#${w.seenNo}`; note.close(); };
  }

  // ---------- polling (single leader tab, shared schedule) ----------
  function tryLead() {
    const lock = readJSON(LOCK, null);
    const now = Date.now();
    const stale = !lock || now - lock.ts > LOCK_TTL;
    // A visible tab takes over from a hidden leader, since browsers throttle timers in background tabs
    const steal = lock?.hidden && !document.hidden;
    if (stale || steal || lock.id === TAB_ID) {
      writeJSON(LOCK, { id: TAB_ID, ts: now, hidden: document.hidden });
      return true;
    }
    return false;
  }
  const isLeader = () => readJSON(LOCK, null)?.id === TAB_ID;

  const sleep = ms => new Promise(r => setTimeout(r, ms));
  let polling = false;

  // Rolling average of request round-trip time, shared with every tab for the live indicator
  function recordOk(ms) {
    const prev = loadMeta().latency;
    patchMeta({ latency: Math.round(prev ? prev * 0.7 + ms * 0.3 : ms), lastOk: Date.now(), lastErr: null, blocks: 0, blockedUrl: null });
    renderStatus();
  }
  const recordErr = msg => { patchMeta({ lastErr: { msg, ts: Date.now() } }); renderStatus(); };

  // Threads are opened as ordinary pages in one hidden frame, so they use the
  // same cookies and bot check clearance as your own browsing
  let frame;
  // Scripts and rendering stay off to save CPU. They are only switched on when a
  // page comes back without a thread, so that a bot check can run.
  function loadPage(url, scripts = false) {
    if (!frame?.isConnected) {
      frame = document.createElement('iframe');
      frame.id = 'sjtw-frame';
      document.body.append(frame);
    }
    if (scripts) frame.removeAttribute('sandbox');
    else frame.setAttribute('sandbox', 'allow-same-origin');
    frame.style.cssText = scripts
      ? 'position:fixed;left:-9999px;width:800px;height:600px;border:0'
      : 'display:none';
    const path = new URL(url).pathname;
    return new Promise((resolve, reject) => {
      const started = Date.now();
      const finish = (fn, value) => {
        clearInterval(timer);
        frame.src = 'about:blank'; // stop loading images and ads
        fn(value);
      };
      const timer = setInterval(() => {
        let doc = null;
        try { doc = frame.contentDocument; } catch { /* not readable yet */ }
        if (doc && doc.location?.pathname === path) {
          if (/^404\b/.test(doc.title)) return finish(resolve, null);
          // the footer comes after the last post, so the thread is complete
          if (doc.querySelector('div.post.op') && (doc.querySelector('footer') || doc.readyState === 'complete')) {
            return finish(resolve, parseThread(doc));
          }
          if (!scripts && doc.readyState === 'complete') { clearInterval(timer); return resolve(loadPage(url, true)); }
        }
        if (Date.now() - started > LOAD_MS) {
          const why = doc ? `thread page did not load (${doc.title || 'no title'})` : 'thread page cannot be framed';
          finish(reject, Object.assign(new Error(why), { blocked: url }));
        }
      }, 200);
      frame.src = url;
    });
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
      subject: el === op
        ? (el.querySelector('.subject')?.textContent || el.querySelector('.body')?.textContent || '')
          .replace(/\s+/g, ' ').trim().slice(0, 80)
        : '',
    }));
  }

  async function checkThread(k, w) {
    const targetUrl = resolveJsonUrl(w)?.replace(/\.json(?=$|[?#])/, '.html');
    if (!targetUrl) throw new Error(`${w?.url || k} is not a valid URL`);

    const t0 = performance.now();
    const posts = await loadPage(targetUrl);
    recordOk(performance.now() - t0);
    if (!posts) { // 404
      update(t => {
        if (!t[k]) return;
        if (S.autoRemove404) delete t[k];
        else { t[k].dead = true; t[k].checked = Date.now(); }
      });
      if (S.autoRemove404) refreshToggles();
      return 0;
    }
    const last = posts[posts.length - 1];
    const replies = Math.max(0, posts.length - 1);

    // Skip the write (and the re-render in every tab) when nothing changed
    const known = load()[k];
    if (!known || (known.lastNo === last?.no && known.replies === replies && known.subject)) return 0;

    let gained = 0, snapshot;
    update(t => {
      const cur = t[k];
      if (!cur) return;
      // Watched from the catalog: everything posted so far counts as already seen
      if (cur.seenNo == null) cur.seenNo = last?.no ?? cur.no;
      const unread = posts.filter(p => p.no > cur.seenNo).length;
      gained = Math.max(0, unread - (cur.unread || 0));
      cur.unread = unread;
      cur.replies = replies;
      cur.checked = Date.now();
      if (last) { cur.lastNo = last.no; cur.lastTime = (last.time || 0) * 1000; }
      if (!cur.subject && posts[0]) {
        cur.subject = posts[0].subject;
      }
      snapshot = { ...cur };
    });
    // Don't alert about the thread you're looking at right now
    if (gained && !(k === hereKey && !document.hidden)) notifyNew(snapshot, gained);
    return gained;
  }

  const quiet = new Map(); // key -> { at: next check, wait: current delay }

  async function poll() {
    if (polling) return;
    polling = true;
    patchMeta({ lastPoll: Date.now() }); // claim this cycle so other tabs don't duplicate it
    let anyNew = false;
    try {
      const entries = Object.entries(load()).filter(([, w]) => !w.dead);
      for (const [k, w] of entries) {
        if (!isLeader()) break; // a visible tab took over mid-round
        // The open, visible thread is tracked live by the page itself
        if (k === hereKey && !document.hidden) continue;
        const q = quiet.get(k);
        if (q && Date.now() < q.at - 1000) continue;
        try {
          if (await checkThread(k, w)) anyNew = true;
          const cur = load()[k];
          const same = cur && cur.lastNo === w.lastNo && cur.replies === w.replies;
          const wait = same ? Math.min(QUIET_MAX_MS, (q?.wait || CHECK_SECS * 1000) * 2) : CHECK_SECS * 1000;
          quiet.set(k, { at: Date.now() + wait, wait });
        } catch (e) {
          if (e.blocked) {
            console.warn('[thread watcher]', k, e.message);
            handleBlock(e.blocked, e.message);
            break;
          }
          recordErr(navigator.onLine ? (e.message || 'request failed') : 'offline');
          console.warn('[thread watcher] check failed', k, e);
        }
      }
    } finally {
      polling = false;
    }
    if (anyNew && S.sound) beep();
  }

  function forcePoll() {
    quiet.clear();
    patchMeta({ lastPoll: 0, backoffUntil: 0 });
    if (tryLead()) poll();
  }

  // ---------- panel ----------
  // Styled after 4chan's native Thread Watcher: a theme-colored box with a bold centered
  // "Thread Watcher" header and plain "× /board/ - Subject (n)" rows
  const css = `
    #sjtw { position: fixed; right: 12px; top: 12px;
      /* Under vichan's Options/alert overlays (9900) so their backdrop dims it like the page */
      z-index: 100; min-width: 160px;
      padding: 0 3px 5px; border: 1px solid; box-sizing: border-box; }
    #sjtw.dragging { opacity: .85; }
    #sjtw .sjtw-head { display: flex; align-items: center; gap: 3px; padding: 2px 0 3px; font-weight: bold;
      cursor: move; user-select: none; touch-action: none; white-space: nowrap; }
    #sjtw .sjtw-title { flex: 1; text-align: center; overflow: hidden; text-overflow: ellipsis; }
    #sjtw .sjtw-btn { cursor: pointer; opacity: .65; font-weight: normal; padding: 0 1px; }
    #sjtw .sjtw-btn:hover { opacity: 1; }
    #sjtw .sjtw-notice { display: block; text-align: center; font-weight: bold; }
    #sjtw .sjtw-notice[hidden] { display: none; }
    #sjtw.collapsed .sjtw-list { display: none; }
    #sjtw .sjtw-foot { display: none; }
    #sjtw .sjtw-gear { visibility: hidden; }
    #sjtw .sjtw-head:hover .sjtw-gear { visibility: visible; }
    #sjtw .sjtw-reload { display: flex; }
    #sjtw.collapsed { padding-bottom: 0; }
    #sjtw .sjtw-list { list-style: none; margin: 0; padding: 0; max-height: 50vh; overflow-y: auto; }
    #sjtw .sjtw-list li { display: flex; gap: 4px; align-items: baseline; white-space: nowrap; }
    #sjtw .sjtw-list li.flash { animation: sjtw-flash 2.5s ease-out; }
    @keyframes sjtw-flash { from { background: rgba(255,190,0,.55); } to { background: transparent; } }
    #sjtw .sjtw-x { cursor: pointer; }
    #sjtw .sjtw-link { flex: 0 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; text-decoration: none; }
    #sjtw li.unread .sjtw-link { font-weight: bold; }
    #sjtw li.dead .sjtw-link { text-decoration: line-through; }
    #sjtw .sjtw-empty { opacity: .7; text-align: center; font-style: italic; }

    .sjtw-modal { position: fixed; inset: 0; z-index: 10000; background: rgba(0,0,0,.4);
      display: flex; align-items: center; justify-content: center; padding: 16px; }
    .sjtw-dialog { width: 360px; max-width: 100%; max-height: 90vh; overflow-y: auto; padding: 8px 12px;
      border: 1px solid; box-sizing: border-box; }
    .sjtw-dialog h3 { margin: 0 0 8px; text-align: center; font-size: 1.1em; }
    .sjtw-dialog fieldset { border: 1px solid; border-color: inherit; margin: 0 0 8px; padding: 4px 8px; }
    .sjtw-dialog legend { font-weight: bold; padding: 0 4px; }
    .sjtw-dialog label { display: flex; align-items: center; gap: 6px; margin: 3px 0; }
    .sjtw-dialog label.num { justify-content: space-between; }
    .sjtw-dialog input[type=number] { width: 70px; }
    .sjtw-dialog .sjtw-tools { display: flex; flex-wrap: wrap; gap: 6px; }
    .sjtw-dialog .sjtw-actions { display: flex; gap: 6px; margin-top: 4px; }
    .sjtw-dialog .sjtw-actions .spacer { flex: 1; }
    .sjtw-dialog button { cursor: pointer; }
    .sjtw-dialog .sjtw-credits { margin-top: 8px; padding-top: 6px; border-top: 1px solid; border-color: inherit;
      font-size: .9em; opacity: .8; overflow-wrap: anywhere; }
    .sjtw-dialog .sjtw-hint { font-size: .9em; opacity: .7; margin: -2px 0 4px 22px; }
  `;

  // Borrow colors from a reply post so the panel matches the active board theme,
  // the same way 4chan gives its watcher the "reply" class
  function themeColors() {
    const solid = c => c && c !== 'transparent' && !/^rgba\(.*,\s*0\)$/.test(c);
    let el = document.querySelector('div.post.reply'), probe = null;
    if (!el) {
      probe = el = document.createElement('div');
      el.className = 'post reply';
      el.style.cssText = 'position:absolute;left:-9999px;top:0;visibility:hidden';
      document.body.append(el);
    }
    const cs = getComputedStyle(el), body = getComputedStyle(document.body);
    const bg = [cs.backgroundColor, body.backgroundColor].find(solid) || '#d6daf0';
    const border = [cs.borderRightColor, cs.borderBottomColor].find(c => solid(c) && c !== cs.color) || '#b7c5d9';
    const color = cs.color || body.color;
    probe?.remove();
    return { bg, border, color };
  }

  let panel, theme;
  function buildPanel() {
    const style = document.createElement('style');
    style.textContent = css;
    document.head.append(style);

    theme = themeColors();
    panel = document.createElement('div');
    panel.id = 'sjtw';
    Object.assign(panel.style, { background: theme.bg, borderColor: theme.border, color: theme.color });
    panel.innerHTML = `
      <div class="sjtw-head">
        <span class="sjtw-btn sjtw-gear" title="Settings">⚙</span>
        <span class="sjtw-title" title="Soyjak Party Threadwatcher by Doot v${VERSION}"></span>
        <span class="sjtw-btn sjtw-reload" title="Refresh"><svg viewBox="0 0 16 16" width="1.15em" height="1.15em">
          <rect width="16" height="16" rx="3" fill="currentColor" opacity=".75"/>
          <path d="M11.5 8a3.5 3.5 0 1 1-1.2-2.64" fill="none" stroke="#fff" stroke-width="1.8"/>
          <path d="M12.6 3v4.4H8.2z" fill="#fff"/></svg></span>
      </div>
      <a class="sjtw-notice" target="_blank" rel="noopener" hidden>Load failed: click to open thread</a>
      <ul class="sjtw-list"></ul>
      <div class="sjtw-foot">[<a href="javascript:void(0)" class="sjtw-refresh">Update</a>]
        (<label><input type="checkbox" class="sjtw-auto"> Auto</label>) <span class="sjtw-timer"></span></div>`;
    document.body.append(panel);
    applyAppearance();

    const ui = loadUI();
    if (ui.collapsed) panel.classList.add('collapsed');
    if (ui.pos) placePanel(ui.pos.left, ui.pos.top); else defaultPosition();

    // Drag by the header; a press that barely moves counts as a click (collapse toggle)
    const head = panel.querySelector('.sjtw-head');
    head.addEventListener('pointerdown', e => {
      if (e.button !== 0 || e.target.closest('.sjtw-btn')) return;
      const r = panel.getBoundingClientRect();
      const dx = e.clientX - r.left, dy = e.clientY - r.top;
      const sx = e.clientX, sy = e.clientY;
      let moved = false;
      head.setPointerCapture(e.pointerId);

      const onMove = ev => {
        if (!moved && Math.hypot(ev.clientX - sx, ev.clientY - sy) < 4) return;
        moved = true;
        panel.classList.add('dragging');
        placePanel(ev.clientX - dx, ev.clientY - dy);
      };
      const onUp = () => {
        head.removeEventListener('pointermove', onMove);
        head.removeEventListener('pointerup', onUp);
        head.removeEventListener('pointercancel', onUp);
        panel.classList.remove('dragging');
        if (moved) {
          const p = panel.getBoundingClientRect();
          saveUI({ ...loadUI(), pos: { left: p.left, top: p.top } });
        } else {
          toggleCollapsed();
        }
      };
      head.addEventListener('pointermove', onMove);
      head.addEventListener('pointerup', onUp);
      head.addEventListener('pointercancel', onUp);
    });
    window.addEventListener('resize', clampPanel);
    panel.querySelectorAll('.sjtw-refresh, .sjtw-reload').forEach(b => b.addEventListener('click', () => {
      siteUpdater()?.link.click();
      forcePoll();
    }));
    panel.querySelector('.sjtw-auto').addEventListener('change', e => {
      const site = siteUpdater();
      if (!site) saveSettings({ ...S, live: e.target.checked });
      else if (site.auto.checked !== e.target.checked) site.auto.click();
      renderStatus();
    });
    panel.querySelector('.sjtw-gear').addEventListener('click', openSettings);
  }

  function toggleCollapsed() {
    panel.classList.toggle('collapsed');
    saveUI({ ...loadUI(), collapsed: panel.classList.contains('collapsed') });
    clampPanel();
  }

  function applyAppearance() {
    panel.style.maxWidth = `min(${S.width}px, calc(100vw - 24px))`;
    panel.style.fontSize = `${S.fontSize}px`;
    clampPanel();
  }

  // Switch from right/bottom anchoring to explicit left/top, kept inside the viewport
  function placePanel(left, top) {
    const w = panel.offsetWidth, h = panel.offsetHeight;
    left = Math.min(Math.max(0, left), Math.max(0, window.innerWidth - w));
    top = Math.min(Math.max(0, top), Math.max(0, window.innerHeight - h));
    Object.assign(panel.style, { left: `${left}px`, top: `${top}px`, right: 'auto', bottom: 'auto' });
  }

  function clampPanel() {
    if (!panel || panel.style.left === '') return; // still using default corner position
    placePanel(parseFloat(panel.style.left), parseFloat(panel.style.top));
  }

  // Default spot: top-right corner, tucked just under the board list bar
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
    saveUI({ ...loadUI(), pos: null });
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

  let lastUnread = null; // unread counts at the previous render, for the flash effect
  let activeCount = 0, totalUnreadCache = 0; // kept by render() for the 1s heartbeat
  function render() {
    if (!panel) return;
    const t = load();
    const list = Object.entries(t).sort(SORTERS[S.sort] || SORTERS.unread);
    const totalUnread = list.reduce((s, [, w]) => s + (w.dead ? 0 : w.unread), 0);
    activeCount = list.filter(([, w]) => !w.dead).length;
    totalUnreadCache = totalUnread;

    panel.querySelector('.sjtw-title').textContent = 'Thread Watcher';

    const body = panel.querySelector('.sjtw-list');
    const scroll = body.scrollTop;
    body.textContent = '';
    if (!list.length) {
      const d = document.createElement('li');
      d.className = 'sjtw-empty';
      d.textContent = 'Click [Watch] on a thread to add it.';
      body.append(d);
    }
    const nextUnread = {};
    for (const [k, w] of list) {
      nextUnread[k] = w.unread;
      const row = document.createElement('li');
      row.className = (w.unread && !w.dead ? ' unread' : '') + (w.dead ? ' dead' : '');
      if (lastUnread && w.unread > (lastUnread[k] ?? 0)) row.classList.add('flash');

      const link = document.createElement('a');
      link.className = 'sjtw-link';
      link.href = w.url + (w.unread && !w.dead ? `#${w.seenNo}` : '');
      link.textContent = `${w.unread && !w.dead ? `(${w.unread}) ` : ''}/${w.board}/ - ${w.subject || `No.${w.no}`}`;
      link.title = `${w.replies} replies` +
        (w.lastTime ? ` · last post ${ago(w.lastTime)}` : '') +
        (w.checked ? ` · checked ${new Date(w.checked).toLocaleTimeString()}` : '');

      const x = document.createElement('span');
      x.className = 'sjtw-x';
      x.textContent = '×';
      x.title = 'Unwatch';
      x.addEventListener('click', () => { update(t2 => delete t2[k]); refreshToggles(); });

      row.append(x, link);
      body.append(row);
    }
    body.scrollTop = scroll;
    lastUnread = nextUnread;
    applyTitle(totalUnread);
    clampPanel(); // the panel shrinks to fit, so its size can change with the list
  }

  // The site's own "[Update] (Auto) 5" controls, only present on thread pages.
  // A deleted thread disables them, so we fall back to our own countdown.
  function siteUpdater() {
    const secs = document.getElementById('update_secs');
    const auto = document.getElementById('auto_update_status');
    const link = document.getElementById('update_thread');
    return secs && auto && link && auto.checked && !auto.disabled ? { secs, auto, link } : null;
  }

  // Check watched threads at the same moment the site updates this one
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
      if (!fired || !S.live || (loadMeta().backoffUntil || 0) > Date.now()) return;
      // the tab you are looking at takes over, so its counter drives the checks
      if (!document.hidden) writeJSON(LOCK, { id: TAB_ID, ts: Date.now(), hidden: false });
      if (tryLead() && navigator.onLine) poll();
    }).observe(site.secs, { childList: true, characterData: true, subtree: true });
    site.auto.addEventListener('change', renderStatus);
  }

  // The "[Update] (Auto) 5" line, refreshed every second
  function renderStatus() {
    const meta = loadMeta();
    const now = Date.now();
    const wait = ms => Math.max(0, Math.ceil((ms - now) / 1000));
    const site = siteUpdater();
    let text = '';
    if (!navigator.onLine) text = 'offline';
    else if (meta.backoffUntil > now) text = `retry ${wait(meta.backoffUntil)}`;
    else if (site) text = site.secs.textContent;
    else if (S.live && activeCount) text = String(wait((meta.lastPoll || 0) + CHECK_SECS * 1000));
    const el = panel.querySelector('.sjtw-timer');
    el.textContent = text;
    el.title = meta.lastErr ? `v${VERSION} ${meta.lastErr.msg}` : `v${VERSION}`;
    panel.querySelector('.sjtw-auto').checked = site ? site.auto.checked : S.live;
    // The silent check failed, so it probably needs a click
    const notice = panel.querySelector('.sjtw-notice');
    notice.hidden = !(meta.blocks && meta.blockedUrl);
    if (!notice.hidden) notice.href = meta.blockedUrl;
  }

  // Tab title badge, e.g. "★3 /soy/ - Soyjaks"
  const BADGE_RE = /^★\d+ /;
  function applyTitle(total) {
    if (total === undefined) total = Object.values(load()).reduce((s, w) => s + (w.dead ? 0 : w.unread), 0);
    const base = document.title.replace(BADGE_RE, '');
    const want = S.titleBadge && total ? `★${total} ${base}` : base;
    if (document.title !== want) document.title = want;
  }

  // ---------- settings dialog ----------
  function openSettings() {
    if (document.querySelector('.sjtw-modal')) return;
    const modal = document.createElement('div');
    modal.className = 'sjtw-modal';
    modal.innerHTML = `
      <form class="sjtw-dialog">
        <h3>Soyjak Party Threadwatcher settings <small style="opacity:.6;font-weight:normal">v${VERSION}</small></h3>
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
          <div class="sjtw-tools"><button type="button" data-act="resetpos">Reset position</button></div>
        </fieldset>
        <fieldset><legend>Watch list</legend>
          <div class="sjtw-tools">
            <button type="button" data-act="export">Export</button>
            <button type="button" data-act="import">Import</button>
            <button type="button" data-act="prune">Remove 404'd threads</button>
            <button type="button" data-act="clearall">Unwatch all</button>
          </div>
        </fieldset>
        <div class="sjtw-actions">
          <button type="button" data-act="defaults">Defaults</button>
          <span class="spacer"></span>
          <button type="button" data-act="cancel">Cancel</button>
          <button type="submit">Save</button>
        </div>
        <div class="sjtw-credits">
          original thread where i announced this and gf link:
          <a href="https://archived.st/soy/thread/18530312.html" target="_blank" rel="noopener noreferrer">https://archived.st/soy/thread/18530312.html</a>
          ::
          <a href="https://greasyfork.org/en/scripts/600983-soyjak-st-thread-watcher" target="_blank" rel="noopener noreferrer">https://greasyfork.org/en/scripts/600983-soyjak-st-thread-watcher</a>
        </div>
      </form>`;
    const form = modal.querySelector('form');
    Object.assign(form.style, { background: theme.bg, borderColor: theme.border, color: theme.color });

    const fill = s => {
      for (const [k, v] of Object.entries(s)) {
        const input = form.elements[k];
        if (!input) continue;
        if (input.type === 'checkbox') input.checked = !!v; else input.value = v;
      }
    };
    fill(S);

    const close = () => { modal.remove(); document.removeEventListener('keydown', onKey); };
    const onKey = e => { if (e.key === 'Escape') close(); };
    document.addEventListener('keydown', onKey);
    modal.addEventListener('pointerdown', e => { if (e.target === modal) close(); });

    form.addEventListener('click', async e => {
      const act = e.target.closest('button[data-act]')?.dataset.act;
      if (act === 'cancel') close();
      else if (act === 'defaults') fill(DEFAULTS);
      else if (act === 'resetpos') resetPosition();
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
            for (const [k, w] of Object.entries(incoming)) {
              if (!w || !w.board || !w.no || !w.jsonUrl || t[k]) continue;
              t[k] = w; n++;
            }
          });
          refreshToggles();
          alert(`Imported ${n} thread${n === 1 ? '' : 's'}.`);
        } catch { alert("That doesn't look like an exported watch list."); }
      } else if (act === 'clearall') {
        if (confirm('Stop watching every thread?')) { save({}); render(); refreshToggles(); }
      }
    });

    form.addEventListener('submit', async e => {
      e.preventDefault();
      const f = form.elements;
      const num = (name, min, max) => Math.min(max, Math.max(min, Math.round(+f[name].value) || DEFAULTS[name]));
      const next = {
        live: f.live.checked,
        width: num('width', 200, 700),
        fontSize: num('fontSize', 9, 20),
        sort: f.sort.value,
        titleBadge: f.titleBadge.checked,
        notify: f.notify.checked,
        sound: f.sound.checked,
        autoRemove404: f.autoRemove404.checked,
        autoWatchReply: f.autoWatchReply.checked,
        autoWatchCreate: f.autoWatchCreate.checked,
      };
      // Ask for notification permission while we still have the click's user gesture
      if (next.notify && 'Notification' in window && Notification.permission !== 'granted') {
        const perm = await Notification.requestPermission();
        if (perm !== 'granted') {
          next.notify = false;
          alert('Notifications are blocked for soyjak.st in your browser settings.');
        }
      }
      if (next.sound && !S.sound) beep(); // preview + unlocks audio
      saveSettings(next);
      applyAppearance();
      render();
      close();
    });

    document.body.append(modal);
    form.elements.live.focus();
  }

  // ---------- init ----------
  buildPanel();
  if (loadMeta().version !== VERSION) {
    patchMeta({ version: VERSION, blocks: 0, blockedUrl: null, backoffUntil: 0, lastErr: null, lastPoll: 0 });
  }
  setupAutoWatch();
  addToggles();
  render();
  followUpdater();
  renderStatus();
  markHereSeen();

  // New posts (vichan auto-update, infinite index loading) → add toggles + mark seen
  let moTimer;
  const OURS = '#sjtw, #sjtw-frame, .sjtw-modal, .sjtw-toggle';
  const isOurs = n => n.nodeType === 1 && (n.matches(OURS) || n.closest(OURS));
  new MutationObserver(records => {
    // Panel redraws and toggle label changes don't need a page rescan
    if (records.every(r => isOurs(r.target) || [...r.addedNodes, ...r.removedNodes].every(isOurs))) return;
    clearTimeout(moTimer);
    moTimer = setTimeout(() => { addToggles(); markHereSeen(); }, 300);
  }).observe(document.body, { childList: true, subtree: true });

  document.addEventListener('visibilitychange', () => {
    markHereSeen();
    if (document.hidden) return;
    if (loadMeta().blocks) forcePoll(); // you may have just passed the check in another tab
    renderStatus();
  });

  // Sync across tabs
  window.addEventListener('storage', e => {
    if (e.key === KEY) { render(); refreshToggles(); }
    if (e.key === SETTINGS) { S = loadSettings(); applyAppearance(); render(); }
  });

  // Release the poll lock when this tab closes so another tab takes over quickly
  window.addEventListener('pagehide', () => {
    if (readJSON(LOCK, null)?.id === TAB_ID) localStorage.removeItem(LOCK);
  });

  // One heartbeat drives everything: leader election, scheduling, the live status line and title
  setInterval(() => {
    const now = Date.now();
    const meta = loadMeta();
    followUpdater();
    // With a site counter, only new watches and retries are scheduled here
    const scheduled = siteUpdater()
      ? meta.lastPoll === 0 || meta.blocks > 0
      : S.live && now >= (meta.lastPoll || 0) + CHECK_SECS * 1000;
    const due = S.live && scheduled && now >= (meta.backoffUntil || 0);
    if (tryLead() && due && !polling && navigator.onLine) poll();
    if (!document.hidden) renderStatus(); // nobody can see the dot in a background tab
    applyTitle(totalUnreadCache); // re-apply in case the site's own title updater overwrote it
  }, 1000);
})();
