// publish.sh against a local bare "origin" and a stand-in for the GitHub CLI.
import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const publish = fileURLToPath(new URL('./publish.sh', import.meta.url)).replaceAll('\\', '/');
const SCRIPT = 'js/threadwatcher/threadwatcher.user.js';
const BRANCH = 'threadwatcher-update';
const TITLE = 'Update thread watcher to 1.7.5 (dchan 1.2.8)';

function world() {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'twp-'));
  const origin = path.join(dir, 'origin.git');
  const work = path.join(dir, 'work');
  const bin = path.join(dir, 'bin');
  const log = path.join(dir, 'gh.log');
  const prs = path.join(dir, 'prs.txt');
  fs.mkdirSync(bin);
  fs.writeFileSync(path.join(bin, 'gh'),
    '#!/usr/bin/env bash\nprintf \'%s %s\\n\' "$1" "$2" >> "$GH_LOG"\nif [ "$2" = list ]; then cat "$GH_PRS"; fi\n', { mode: 0o755 });
  fs.writeFileSync(prs, '');

  const git = (cwd, ...args) => execFileSync('git', args, { cwd, encoding: 'utf8', stdio: 'pipe' }).trim();
  git(dir, 'init', '--bare', '-b', 'main', origin);
  git(dir, 'clone', origin, work);
  for (const [key, value] of [['user.name', 't'], ['user.email', 't@example.com'], ['core.autocrlf', 'false']]) {
    git(work, 'config', key, value);
  }
  const write = (name, text) => {
    fs.mkdirSync(path.dirname(path.join(work, name)), { recursive: true });
    fs.writeFileSync(path.join(work, name), text);
  };
  const commit = (message) => { git(work, 'add', '-A'); git(work, 'commit', '-m', message); git(work, 'push', 'origin', 'HEAD:main'); };
  git(work, 'switch', '-c', 'main');
  for (const name of [SCRIPT, 'inc/instance-config.php', 'README.md']) write(name, 'old\n');
  commit('base');

  // One scheduled run: a fresh checkout of main with the updated files in the working tree.
  const run = () => {
    git(work, 'switch', '-f', 'main');
    for (const name of [SCRIPT, 'inc/instance-config.php', 'README.md']) write(name, 'new\n');
    fs.writeFileSync(log, '');
    const env = { ...process.env, OLD: '1.7.4', NEW: '1.7.5', DCHAN: '1.2.8', GH_LOG: log, GH_PRS: prs };
    const key = Object.keys(env).find((k) => k.toUpperCase() === 'PATH');
    env[key] = bin + path.delimiter + env[key];
    execFileSync('bash', [publish], { cwd: work, env, stdio: 'pipe' });
    git(work, 'switch', '-f', 'main');
    return fs.readFileSync(log, 'utf8').trim().split('\n').filter((l) => l && l !== 'pr list');
  };
  const tip = () => git(origin, 'for-each-ref', '--format=%(objectname)', `refs/heads/${BRANCH}`);
  return { git, origin, work, write, commit, run, tip, setPrs: (text) => fs.writeFileSync(prs, text) };
}

test('first run pushes the update branch and opens one pull request', () => {
  const w = world();
  assert.deepEqual(w.run(), ['pr create']);
  assert.ok(w.tip());
  assert.equal(w.git(w.origin, 'show', `${BRANCH}:${SCRIPT}`), 'new');
  assert.equal(w.git(w.origin, 'log', '-1', '--format=%s', BRANCH), TITLE);
  assert.equal(w.git(w.origin, 'show', `main:${SCRIPT}`), 'old');
});

test('an identical run with the pull request open changes nothing', () => {
  const w = world();
  w.run();
  const before = w.tip();
  w.setPrs(`OPEN\t${TITLE}\n`);
  assert.deepEqual(w.run(), []);
  assert.equal(w.tip(), before);
});

test('a pushed branch with no pull request gets one without a new push', () => {
  const w = world();
  w.run();
  const before = w.tip();
  assert.deepEqual(w.run(), ['pr create']);
  assert.equal(w.tip(), before);
});

test('when main moves on, the branch and pull request are refreshed', () => {
  const w = world();
  w.run();
  const before = w.tip();
  w.setPrs(`OPEN\t${TITLE}\n`);
  w.write('other.txt', 'x\n');
  w.commit('main advanced');
  assert.deepEqual(w.run(), ['pr edit']);
  assert.notEqual(w.tip(), before);
  assert.equal(w.git(w.origin, 'show', `${BRANCH}:other.txt`), 'x');
});

test('a version closed without merging is not proposed again', () => {
  const w = world();
  w.setPrs(`CLOSED\t${TITLE}\n`);
  assert.deepEqual(w.run(), []);
  assert.equal(w.tip(), '');
});

test('closing an older version does not block a newer one', () => {
  const w = world();
  w.setPrs('CLOSED\tUpdate thread watcher to 1.7 (dchan 1.2.7)\nMERGED\tUpdate thread watcher to 1.7.4 (dchan 1.2.7)\n');
  assert.deepEqual(w.run(), ['pr create']);
});
