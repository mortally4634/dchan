// node --test tools/threadwatcher/
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const loader = new URL('../../js/threadwatcher/loader.js', import.meta.url);

// Run loader.js against just enough of the page: storage, script injection and the Options panel.
function run({ stored, inMod = false, options = true, general = true } = {}) {
  const storage = stored === undefined ? {} : { threadwatcher: stored };
  const injected = [];
  const tabs = [];
  const box = { checked: false, handler: null };
  const checkbox = {
    prop(name, value) { if (value === undefined) return box[name]; box[name] = value; return checkbox; },
    on(event, handler) { assert.equal(event, 'change'); box.handler = handler; return checkbox; },
  };
  const $ = (arg) => {
    if (typeof arg === 'function') return arg();
    return { find: (selector) => { assert.equal(selector, 'input'); return checkbox; } };
  };
  const context = {
    $, inMod, configRoot: '/', localStorage: storage, URL, _: (s) => s,
    document: {
      currentScript: { src: 'https://x.test/js/threadwatcher/loader.js?v=42' },
      createElement: (tag) => ({ tag }),
      head: { appendChild: (el) => injected.push(el) },
    },
  };
  if (options) {
    context.Options = {
      get_tab: (id) => (general && id === 'general' ? {} : undefined),
      // Like options.js: extending a tab that was never added throws.
      extend_tab: (id) => { if (!general) throw new TypeError(`no tab ${id}`); tabs.push(id); },
    };
  }
  context.window = context;
  vm.runInNewContext(fs.readFileSync(loader, 'utf8'), context);
  const toggle = (checked) => { box.checked = checked; box.handler.call({ checked }); };
  return { storage, injected, tabs, box, toggle };
}

test('off by default: offers an unchecked box and loads nothing', () => {
  const page = run();
  assert.deepEqual(page.tabs, ['general']);
  assert.equal(page.box.checked, false);
  assert.equal(page.injected.length, 0);
});

test('enabled: loads the userscript with the page script version', () => {
  const page = run({ stored: 'true' });
  assert.equal(page.box.checked, true);
  assert.equal(page.injected.length, 1);
  assert.equal(page.injected[0].tag, 'script');
  assert.equal(page.injected[0].src, '/js/threadwatcher/threadwatcher.user.js?v=42');
});

test('ticking, unticking and ticking again stores the choice and loads once', () => {
  const page = run();
  page.toggle(true);
  assert.equal(page.storage.threadwatcher, 'true');
  assert.equal(page.injected.length, 1);
  page.toggle(false);
  assert.equal(page.storage.threadwatcher, 'false');
  page.toggle(true);
  assert.equal(page.storage.threadwatcher, 'true');
  assert.equal(page.injected.length, 1);
});

test('staff mod view gets neither the box nor the watcher', () => {
  const page = run({ stored: 'true', inMod: true });
  assert.deepEqual(page.tabs, []);
  assert.equal(page.injected.length, 0);
});

test('without the Options panel an enabled watcher still loads', () => {
  const page = run({ stored: 'true', options: false });
  assert.equal(page.injected.length, 1);
});

test('an Options panel without a General tab still loads an enabled watcher', () => {
  const page = run({ stored: 'true', general: false });
  assert.deepEqual(page.tabs, []);
  assert.equal(page.injected.length, 1);
});
