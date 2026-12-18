// ==UserScript==
// @name         Soyjak Party Threadwatcher by Doot
// @namespace    https://soyjak.st/
// @version      2.2.0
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
  const QUIET = 'sjtw:quiet';       // per-thread check schedule, shared so page loads don't reset it
  const OWN = 'sjtw:own';           // your post numbers, used alongside the site's own list
  const LOCK_TTL = 5000;            // leader heartbeats every second; stale after this
  const SETTINGS_REV = 4;           // bump to migrate stored settings
  const LOAD_MS = 20_000;           // time allowed for one thread page to load
  const GAP_MS = 400;               // pause between two thread loads in the same round
  const BLOCK_MS = 30_000;          // pause after a failed load, doubles each time
  const BLOCK_MAX_MS = 5 * 60_000;
  const CHECK_SECS = 5;             // countdown between rounds
  const QUIET_MAX_MS = 60_000;      // slowest check rate for a thread with no new posts
  const MISS_MS = 20_000;           // wait before looking again at a thread that returned 404
  const PENDING_MS = 5 * 60_000;    // how long a sent post may take to land, uploads can be slow
  const UNDO_MS = 8000;             // how long the undo line stays up
  const TAB_ID = Math.random().toString(36).slice(2);

  const DEFAULTS = {
    live: true,            // the Auto box: check every CHECK_SECS
    sort: 'added',         // unread | activity | added | board
    width: 265,            // max panel width (px); the panel shrinks to fit its contents
    fontSize: 12,          // panel font size (px)
    titleBadge: true,      // prefix the tab title with the new-reply count
    notify: false,         // desktop notifications on new replies
    sound: true,           // beep on new replies
    alertYouOnly: false,   // only notify and beep when someone quotes one of your posts
    unreadLine: true,      // mark the first unread post on the thread page
    hotkeys: true,         // Alt+W and Alt+N
    showStatus: false,     // the "[Update] (Auto) 5" line at the bottom of the panel
    autoRemove404: true,   // drop threads as soon as they 404
    autoWatchReply: false, // auto-watch threads you reply to
    autoWatchCreate: true, // auto-watch threads you create
  };

  // ---------- storage ----------
  const readJSON = (k, fallback) => { try { return JSON.parse(localStorage.getItem(k)) ?? fallback; } catch { return fallback; } };
  const writeJSON = (k, v) => {
    try { localStorage.setItem(k, JSON.stringify(v)); }
    catch (e) { console.warn('[thread watcher] could not save', k, e); } // storage full or blocked
  };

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

  // Only ever returns a page on this site, whatever the stored entry says
  function pageUrl(w) {
    try {
      const u = new URL(w.url || `/${w.board}/thread/${w.no}.html`, location.origin);
      return u.origin === location.origin ? u.href : null;
    } catch {
      return null;
    }
  }
  // Link to a watched thread, jumping to the last post you read when there are new ones
  const threadLink = w => (pageUrl(w) || '#') + (w.unread && !w.dead && w.seenNo ? `#${w.seenNo}` : '');

  // Rebuild an imported entry from its parts so nothing unexpected gets stored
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

  // ---------- your own posts ----------
  // vichan keeps these in localStorage.own_posts as { board: [ids] }
  function ownPosts(board) {
    const lists = [readJSON('own_posts', {})[board], readJSON(OWN, {})[board]];
    return new Set(lists.filter(Array.isArray).flat().map(Number));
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
      const m = thumb.origin === location.origin && thumb.pathname.match(THREAD_RE);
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
        subject: info.subject, seenNo: max, lastNo: max, unread: 0, you: 0,
        replies: info.thread ? info.thread.querySelectorAll('div.post.reply').length : 0,
        dead: false, added: Date.now(), checked: 0, lastTime: 0,
      };
      patchMeta({ lastPoll: 0 }); // check the new thread on the next tick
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

  // A failed submit leaves its flag behind, so check that the post was made after it was sent
  function madeSince(pending, post) {
    const made = Date.parse(post?.querySelector('.intro time')?.getAttribute('datetime'));
    return !made || made > pending.ts - 60_000; // a minute of leeway for clocks that disagree
  }

  // Landing on a thread after sending a post: remember the post as yours and auto-watch
  function landPending() {
    const pending = readJSON(PENDING, null);
    if (!pending) return;
    if (!(Date.now() - pending.ts < PENDING_MS)) return localStorage.removeItem(PENDING);
    // No opening post means a bot check or error page came up first
    if (!document.querySelector('div.post.op') || pending.board !== here?.board) return;
    if (pending.type === 'create') {
      const mine = pending.no ? pending.no === here.no : madeSince(pending, document.querySelector('div.post.op'));
      if (!mine) return;
      localStorage.removeItem(PENDING);
      recordOwn(here.board, here.no);
      if (S.autoWatchCreate) watchCurrentThread();
    } else if (pending.no === here.no) {
      localStorage.removeItem(PENDING);
      // The site sends you to your new post, e.g. /soy/thread/1.html#5
      const post = document.getElementById(`reply_${location.hash.slice(1)}`);
      if (post && madeSince(pending, post)) recordOwn(here.board, +location.hash.slice(1));
      if (S.autoWatchReply) watchCurrentThread();
    }
  }

  function setupAutoWatch() {
    // 1. Check if we just landed on a thread after submitting a post/thread form
    landPending();

    // 2. vichan's AJAX post event. The site fires it through jQuery, which plain
    // addEventListener never hears, so listen both ways.
    let submitted = null; // board and thread of the last form sent from this page
    const onPosted = res => {
      const postNo = +res?.id || null;
      const board = submitted?.board || here?.board || location.pathname.split('/')[1];
      const thread = submitted ? submitted.no : here?.no;
      if (!board) return;
      if (postNo) recordOwn(board, postNo);
      if (!thread) {
        writeJSON(PENDING, { type: 'create', board, no: postNo, ts: Date.now() });
      } else if (S.autoWatchReply && hereKey === keyOf(board, thread)) {
        watchCurrentThread(postNo);
      }
    };
    document.addEventListener('ajax_after_post', e => { if (e.detail) onPosted(e.detail); });
    window.jQuery?.(document).on('ajax_after_post', (e, res) => { if (res) onPosted(res); });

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
      submitted = { board, no: +threadInput?.value || null };

      const { no } = submitted;
      // Picked up by landPending() if the site reloads or moves to the new thread
      writeJSON(PENDING, { type: no ? 'reply' : 'create', board, no, ts: Date.now() });
      if (no && S.autoWatchReply && hereKey === keyOf(board, no)) watchCurrentThread();
    }, true);
  }

  // ---------- mark current thread as read ----------
  // Finds the first unread post and marks it, so you can see where you left off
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

  // The link points at the last post you read. If that one was deleted the browser
  // stays at the top, so go to the first new post instead.
  function followHash(firstNew) {
    const no = location.hash.slice(1);
    if (!firstNew || !/^\d+$/.test(no)) return;
    if (![no, `reply_${no}`, `op_${no}`].some(id => document.getElementById(id))) firstNew.scrollIntoView({ block: 'center' });
  }

  // `arrived` is 'load' when the page just opened and true when you come back to its tab
  function markHereSeen(arrived = false) {
    if (!here || document.hidden) return;
    const w = load()[hereKey];
    if (!w) return;
    const firstNew = arrived ? drawUnreadLine(w) : null;
    if (arrived === 'load') followHash(firstNew);
    const max = maxPostNo(document);
    // Only clear the badge once the page has actually loaded the newest known post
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

  // ---------- alerts ----------
  let audioCtx;
  // One beep for new replies, two rising ones when someone replied to you
  function beep(toYou = false) {
    // Before the first click a beep would be held back and play at a random later moment
    if (navigator.userActivation && !navigator.userActivation.hasBeenActive) return;
    try {
      audioCtx ||= new AudioContext();
      audioCtx.resume();
      (toYou ? [880, 1175] : [880]).forEach((freq, i) => {
        const o = audioCtx.createOscillator(), g = audioCtx.createGain(), at = audioCtx.currentTime + i * 0.16;
        o.frequency.value = freq;
        g.gain.setValueAtTime(0.08, at);
        g.gain.exponentialRampToValueAtTime(0.0001, at + 0.25);
        o.connect(g).connect(audioCtx.destination);
        o.start(at);
        o.stop(at + 0.25);
      });
    } catch { /* autoplay blocked or no audio */ }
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
        // Open a new tab so a half-written post in this one is not lost
        if (k !== hereKey && !window.open(threadLink(w), '_blank')) location.href = threadLink(w);
      };
    } catch { /* mobile browsers only allow notifications from service workers */ }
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

  const recordOk = () => patchMeta({ lastOk: Date.now(), lastErr: null, blocks: 0, blockedUrl: null });
  const recordErr = msg => { patchMeta({ lastErr: { msg, ts: Date.now() } }); renderStatus(); };

  // Threads are opened as ordinary pages in one hidden frame, so they use the
  // same cookies and bot check clearance as your own browsing
  let frame;
  // Scripts and rendering stay off to save CPU. They are only switched on when a
  // page comes back without a thread, so that a bot check can run.
  function loadPage(url, scripts = false) {
    // A new frame each time: pointing an existing one at another page adds an
    // entry to the tab's history, which breaks the Back button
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
        f.remove(); // also stops loading images and ads
        fn(value);
      };
      const tick = () => {
        if (done) return;
        // Waking from sleep shows up as one huge gap, which isn't the page being slow
        waited += Math.min(5000, Date.now() - lastTick);
        lastTick = Date.now();
        let doc = null;
        try { doc = f.contentDocument; } catch { /* not readable yet */ }
        if (doc && doc.location?.pathname === path) {
          if (/^404\b/.test(doc.title)) return finish(resolve, null);
          // the footer comes after the last post, so the thread is complete
          if (doc.querySelector('div.post.op') && (doc.querySelector('footer') || doc.readyState === 'complete')) {
            return finish(resolve, parseThread(doc));
          }
          if (!scripts && doc.readyState === 'complete') return finish(resolve, loadPage(url, true));
        }
        if (waited > LOAD_MS) {
          const why = doc ? `thread page did not load (${doc.title || 'no title'})` : 'thread page cannot be framed';
          finish(reject, Object.assign(new Error(why), { blocked: url }));
        }
      };
      const timer = setInterval(tick, 200);
      // Browsers slow timers in background tabs to one a minute, but not this event
      f.addEventListener('load', tick);
      f.src = url;
      document.body.append(f);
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
      quotes: [...el.querySelectorAll('.body a')].map(a => +a.textContent.match(/^>>(\d+)/)?.[1]).filter(Boolean),
      subject: el === op
        ? (el.querySelector('.subject')?.textContent || el.querySelector('.body')?.textContent || '')
          .replace(/\s+/g, ' ').trim().slice(0, 80)
        : '',
    }));
  }

  // Resolves to the number of new replies, and how many of those quote you
  async function checkThread(k, w) {
    const none = { gained: 0, you: 0 };
    const targetUrl = pageUrl(w);
    if (!targetUrl) throw new Error(`${w?.url || k} is not a valid URL`);

    const posts = await loadPage(targetUrl);
    recordOk();
    if (!posts) { // 404
      update(t => {
        if (!t[k]) return;
        t[k].misses = (t[k].misses || 0) + 1;
        if (t[k].misses < 2) return; // could be a hiccup, so look once more before believing it
        if (S.autoRemove404) delete t[k];
        else { t[k].dead = true; t[k].checked = Date.now(); }
      });
      refreshToggles();
      return none;
    }
    const last = posts[posts.length - 1];
    const replies = posts.length - 1;

    // Skip the write (and the re-render in every tab) when nothing changed
    const known = load()[k];
    if (!known || (known.lastNo === last.no && known.replies === replies && !known.misses &&
      (known.subject || !posts[0].subject))) return none;

    const own = ownPosts(w.board);
    let gained = 0, you = 0, snapshot;
    update(t => {
      const cur = t[k];
      if (!cur) return;
      // Watched from the catalog: everything posted so far counts as already seen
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
    // Don't alert about muted threads or the one you're looking at right now
    if (!snapshot || snapshot.mute || (k === hereKey && !document.hidden)) return none;
    if (S.alertYouOnly ? you : gained) notifyNew(k, snapshot, gained, you);
    return { gained, you };
  }

  // key -> { at: next check, wait: current delay, ts: last check }
  const loadQuiet = () => readJSON(QUIET, {});
  function setQuiet(k, wait) {
    const watched = load();
    const q = Object.fromEntries(Object.entries(loadQuiet()).filter(([key]) => watched[key]));
    if (watched[k]) q[k] = { at: Date.now() + wait, wait, ts: Date.now() };
    writeJSON(QUIET, q);
  }

  async function poll() {
    if (polling) return;
    polling = true;
    patchMeta({ lastPoll: Date.now() }); // claim this cycle so other tabs don't duplicate it
    let gained = 0, you = 0, opened = 0;
    try {
      // Longest waiting first, so one broken thread can't keep the rest from being checked
      const schedule = loadQuiet();
      const keys = Object.keys(load()).sort((a, b) => (schedule[a]?.at || 0) - (schedule[b]?.at || 0));
      for (const k of keys) {
        const q = loadQuiet()[k];
        if (q && Date.now() < q.at - 1000) continue;
        if (opened) await sleep(GAP_MS);
        if (!isLeader()) break; // a visible tab took over mid-round
        const w = load()[k];
        if (!w || w.dead) continue; // unwatched since the round began
        // The open, visible thread is tracked live by the page itself, unless the page
        // lacks posts we know of: those were deleted, or it is an old copy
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

  // ---------- panel ----------
  // Styled after 4chan's native Thread Watcher: a theme-colored box with a bold centered
  // "Thread Watcher" header and plain "× /board/ - Subject (n)" rows
  const css = `
    #sjtw { position: fixed; right: 12px; top: 12px;
      /* Under vichan's Options/alert overlays (9900) so their backdrop dims it like the page */
      z-index: 100; min-width: 160px;
      padding: 0 3px 5px; border: 1px solid; box-sizing: border-box; }
    #sjtw.dragging { opacity: .85; }
    #sjtw .sjtw-head { position: relative; display: flex; align-items: center; gap: 3px; padding: 2px 0 3px; font-weight: bold;
      cursor: move; user-select: none; touch-action: none; white-space: nowrap; }
    #sjtw .sjtw-title { flex: 1; text-align: center; overflow: hidden; text-overflow: ellipsis; }
    #sjtw .sjtw-btn { cursor: pointer; opacity: .65; font-weight: normal; padding: 0 1px; }
    #sjtw .sjtw-btn:hover { opacity: 1; }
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
    return { bg, border, color };
  }

  let panel, theme;
  function applyTheme() {
    theme = themeColors();
    Object.assign(panel.style, { background: theme.bg, borderColor: theme.border, color: theme.color });
    panel.style.setProperty('--sjtw-bg', theme.bg);
    const dialog = document.querySelector('.sjtw-dialog');
    if (dialog) Object.assign(dialog.style, { background: theme.bg, borderColor: theme.border, color: theme.color });
  }

  // Make a plain element work as a button for mouse, touch and keyboard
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

    panel = document.createElement('div');
    panel.id = 'sjtw';
    applyTheme();
    panel.innerHTML = `
      <div class="sjtw-head">
        <span class="sjtw-btn sjtw-gear" title="Settings">⚙</span>
        <span class="sjtw-title" title="Soyjak Party Threadwatcher by Doot v${VERSION}"></span>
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
        } else {
          toggleCollapsed();
        }
      };
      head.addEventListener('pointermove', onMove);
      head.addEventListener('pointerup', onUp);
      head.addEventListener('pointercancel', onUp);
    });
    // Clicks are handled by the drag code above, so this only adds the keyboard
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
      if (!polling) panel.classList.remove('busy'); // another tab is doing the checking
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
          // lastNo goes back too, so the next check counts anything posted since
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

  // Apply the stored collapsed state and position, which another tab may have changed
  function applyUI() {
    const ui = loadUI();
    panel.classList.toggle('collapsed', !!ui.collapsed);
    panel.querySelector('.sjtw-title').setAttribute('aria-expanded', String(!ui.collapsed));
    renderHead();
    // Positions saved by 2.0 only have left and top
    pos = ui.pos && 'left' in ui.pos ? anchor(ui.pos.left, ui.pos.top) : ui.pos || null;
    if (pos) placePanel(); else defaultPosition();
  }

  function applyAppearance() {
    panel.style.maxWidth = `min(${S.width}px, calc(100vw - 24px))`;
    panel.style.fontSize = `${S.fontSize}px`;
    panel.classList.toggle('status', S.showStatus);
    placePanel();
  }

  // Where you dropped the panel: x from the nearer side edge, y from the top. It is only
  // clamped on screen, never overwritten, so it returns after the window or list shrinks.
  let pos = null; // { x, y, right } or null for the default corner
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

  // The collapsed panel still shows how many replies are waiting
  function renderHead() {
    const count = panel.classList.contains('collapsed') && totalUnreadCache;
    panel.querySelector('.sjtw-title').textContent = `Thread Watcher${count ? ` (${count})` : ''}`;
  }

  // Rows are kept between renders, so an update can't swallow a click or lose focus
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

  let lastUnread = null; // unread counts at the previous render, for the flash effect
  let activeCount = 0, totalUnreadCache = 0; // kept by render() for the 1s heartbeat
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
    placePanel(); // the panel shrinks to fit, so its size can change with the list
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

  // Countdown for the status line, or a full phrase for the refresh button's tooltip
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

  // The "[Update] (Auto) 5" line, refreshed every second
  function renderStatus() {
    const meta = loadMeta();
    const site = siteUpdater();
    const el = panel.querySelector('.sjtw-timer');
    el.textContent = statusText();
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
      const next = { width: num('width', 200, 700), fontSize: num('fontSize', 9, 20), sort: f.sort.value };
      for (const [k, v] of Object.entries(DEFAULTS)) if (typeof v === 'boolean') next[k] = f[k].checked;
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

  // ---------- keyboard shortcuts ----------
  function openNextUnread() {
    const list = sorted(load());
    const at = list.findIndex(([k]) => k === hereKey);
    const next = [...list.slice(at + 1), ...list.slice(0, at + 1)].find(([k, w]) => k !== hereKey && w.unread && !w.dead);
    if (next) location.href = threadLink(next[1]);
  }

  document.addEventListener('keydown', e => {
    if (!S.hotkeys || !e.altKey || e.ctrlKey || e.metaKey || e.shiftKey || e.repeat) return;
    if (e.target.closest?.('input, textarea, select, [contenteditable]')) return;
    if (e.code === 'KeyW' && here) {
      if (load()[hereKey]) unwatch(hereKey); else watchCurrentThread();
    } else if (e.code === 'KeyN') openNextUnread();
    else return;
    e.preventDefault();
  });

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
  markHereSeen('load');

  // Follow the board's style switcher
  let themeTimer;
  const themeSoon = () => { clearTimeout(themeTimer); themeTimer = setTimeout(applyTheme, 100); };
  document.addEventListener('load', e => { if (e.target.matches?.('link[rel~="stylesheet"]')) themeSoon(); }, true);
  new MutationObserver(themeSoon).observe(document.head, {
    childList: true, subtree: true, attributes: true, attributeFilter: ['href', 'disabled'],
  });

  // New posts (vichan auto-update, infinite index loading) → add toggles + mark seen
  let moTimer;
  const OURS = '#sjtw, #sjtw-frame, .sjtw-modal, .sjtw-toggle, .sjtw-probe';
  const isOurs = n => n.nodeType === 1 && (n.matches(OURS) || n.closest(OURS));
  new MutationObserver(records => {
    // Panel redraws and toggle label changes don't need a page rescan
    if (records.every(r => isOurs(r.target) || [...r.addedNodes, ...r.removedNodes].every(isOurs))) return;
    clearTimeout(moTimer);
    moTimer = setTimeout(() => { addToggles(); markHereSeen(); }, 300);
  }).observe(document.body, { childList: true, subtree: true });

  document.addEventListener('visibilitychange', () => {
    markHereSeen(true);
    if (document.hidden) return;
    // you may have just passed the check in another tab
    const { blocks, lastErr } = loadMeta();
    if (blocks && Date.now() - (lastErr?.ts || 0) > 10_000) forcePoll();
    renderStatus();
  });

  // Sync across tabs
  window.addEventListener('storage', e => {
    if (e.key === KEY || e.key === null) { render(); refreshToggles(); }
    if (e.key === SETTINGS || e.key === null) { S = loadSettings(); applyAppearance(); render(); }
    if (e.key === UI) applyUI();
  });

  window.addEventListener('online', () => patchMeta({ lastPoll: 0 }));

  // Coming back with the Back button restores an old copy of the page, so catch up
  window.addEventListener('pageshow', e => {
    if (!e.persisted) return;
    S = loadSettings();
    applyAppearance();
    applyUI();
    render();
    refreshToggles();
    markHereSeen(true);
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
    // With a site counter, only new watches, retries and overdue rounds are scheduled here.
    // The site slows its counter down on quiet threads, and that shouldn't delay the others.
    const scheduled = siteUpdater()
      ? meta.lastPoll === 0 || meta.blocks > 0 || now >= (meta.lastPoll || 0) + QUIET_MAX_MS
      : S.live && now >= (meta.lastPoll || 0) + CHECK_SECS * 1000;
    const due = S.live && scheduled && now >= (meta.backoffUntil || 0);
    if (tryLead() && due && !polling && navigator.onLine) poll();
    if (!document.hidden) renderStatus(); // nobody can see the dot in a background tab
    applyTitle(totalUnreadCache); // re-apply in case the site's own title updater overwrote it
  }, 1000);
})();
