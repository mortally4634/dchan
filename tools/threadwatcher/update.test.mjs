import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { apply, bumpVersion, compareVersions, parseHeader } from './update.mjs';

const SCRIPT = 'js/threadwatcher/threadwatcher.user.js';
const CONFIG = 'inc/instance-config.php';
const README = 'README.md';

const release = (version, { name = 'Soyjak Party Threadwatcher by Doot', body = '(() => {})();' } = {}) =>
  `// ==UserScript==\n// @name         ${name}\n// @version      ${version}\n// ==/UserScript==\n${body}\n`;

const CONFIG_TEXT = "<?php\r\n\t$config['imgboard_dchan_version']     = '1.2.7';\r\n";
const README_TEXT = '- **dchan** 1.2.7 — this fork.\r\n';

function repo({ readme = README_TEXT } = {}) {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'tw-'));
  const files = { [SCRIPT]: release('1.9.9'), [CONFIG]: CONFIG_TEXT, [README]: readme };
  for (const [name, text] of Object.entries(files)) {
    fs.mkdirSync(path.dirname(path.join(root, name)), { recursive: true });
    fs.writeFileSync(path.join(root, name), text);
  }
  const read = () => Object.fromEntries(Object.keys(files).map((f) => [f, fs.readFileSync(path.join(root, f), 'utf8')]));
  return { root, read, before: read() };
}

test('a newer release replaces the file byte for byte and bumps both version lines', () => {
  const r = repo();
  const download = release('1.10.0', { body: '(() => { "é★"; })();' });
  const result = apply({ root: r.root, download });
  assert.deepEqual(result, { status: 'updated', oldVersion: '1.9.9', newVersion: '1.10.0', dchanVersion: '1.2.8' });
  const after = r.read();
  assert.equal(after[SCRIPT], download);
  assert.equal(after[CONFIG], CONFIG_TEXT.replace('1.2.7', '1.2.8'));
  assert.equal(after[README], README_TEXT.replace('1.2.7', '1.2.8'));
});

test('a downloaded byte buffer is written unchanged, byte order mark included', () => {
  const r = repo();
  const download = Buffer.from('﻿' + release('2.0.0'), 'utf8');
  assert.equal(apply({ root: r.root, download }).status, 'updated');
  assert.deepEqual(fs.readFileSync(path.join(r.root, SCRIPT)), download);
});

for (const [version, status] of [['1.9.9', 'current'], ['1.9.8', 'older']]) {
  test(`release ${version} against 1.9.9 is ${status} and changes nothing`, () => {
    const r = repo();
    assert.equal(apply({ root: r.root, download: release(version) }).status, status);
    assert.deepEqual(r.read(), r.before);
  });
}

for (const [label, download] of [
  ['an HTML challenge page', '<!doctype html><title>Just a moment...</title>'],
  ['a different script', release('2.0.0', { name: 'Something Else' })],
  ['a missing version', release('2.0.0').replace(/^\/\/ @version.*\n/m, '')],
  ['a non-numeric version', release('2.0.0"; rm -rf')],
  ['a syntax error', release('2.0.0', { body: '(() => {' })],
]) {
  test(`rejects ${label} and changes nothing`, () => {
    const r = repo();
    const result = apply({ root: r.root, download });
    assert.equal(result.status, 'rejected');
    assert.ok(result.reason);
    assert.deepEqual(r.read(), r.before);
  });
}

test('a missing version line throws before anything is written', () => {
  const r = repo({ readme: 'no version here\n' });
  assert.throws(() => apply({ root: r.root, download: release('2.0.0') }), /README\.md/);
  assert.deepEqual(r.read(), r.before);
});

test('checking a release never executes it', () => {
  const r = repo();
  const marker = path.join(r.root, 'ran');
  apply({ root: r.root, download: release('2.0.0', { body: `require('fs').writeFileSync(${JSON.stringify(marker)}, '');` }) });
  assert.equal(fs.existsSync(marker), false);
});

test('versions compare numerically, segment by segment', () => {
  assert.equal(compareVersions('1.10.0', '1.9.9'), 1);
  assert.equal(compareVersions('1.7', '1.7.0'), 0);
  assert.equal(compareVersions('1.7.4', '1.8'), -1);
});

test('dchan patch rolls to the next minor instead of reaching 10', () => {
  assert.equal(bumpVersion('1.2.7'), '1.2.8');
  assert.equal(bumpVersion('1.0.9'), '1.1.0');
});

test('reads name and version from the metadata block', () => {
  assert.deepEqual(parseHeader(release('1.7.4')), { name: 'Soyjak Party Threadwatcher by Doot', version: '1.7.4' });
  assert.equal(parseHeader('alert(1)'), null);
});
