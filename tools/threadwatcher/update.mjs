// Pull a newer release of the thread watcher userscript into the repo and bump the dchan
// version. Run from the repo root: node tools/threadwatcher/update.mjs [--file <download>]
// The release is only syntax-checked here, never executed.
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const URL_RELEASE = 'https://update.greasyfork.org/scripts/600983/Soyjak%20Party%20Threadwatcher%20by%20Doot.user.js';
const NAME = 'Soyjak Party Threadwatcher by Doot';
const SCRIPT = 'js/threadwatcher/threadwatcher.user.js';
const VERSION_LINES = {
  'inc/instance-config.php': /(\$config\['imgboard_dchan_version'\]\s*=\s*')(\d+\.\d+\.\d+)/,
  'README.md': /(\*\*dchan\*\* )(\d+\.\d+\.\d+)/,
};

export function parseHeader(source) {
  const block = source.match(/\/\/ ==UserScript==([\s\S]*?)\/\/ ==\/UserScript==/)?.[1];
  const field = (key) => block?.match(new RegExp(`^//[ \\t]*@${key}[ \\t]+(.*?)[ \\t\\r]*$`, 'm'))?.[1];
  const name = field('name');
  const version = field('version');
  return name && version ? { name, version } : null;
}

export function compareVersions(a, b) {
  const x = a.split('.').map(Number);
  const y = b.split('.').map(Number);
  for (let i = 0; i < Math.max(x.length, y.length); i++) {
    const difference = (x[i] || 0) - (y[i] || 0);
    if (difference) return Math.sign(difference);
  }
  return 0;
}

// dchan's rule: the patch number stops at 9, then the next minor starts.
export function bumpVersion(version) {
  let [major, minor, patch] = version.split('.').map(Number);
  if (++patch >= 10) {
    minor++;
    patch = 0;
  }
  return `${major}.${minor}.${patch}`;
}

function syntaxError(download) {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'threadwatcher-'));
  const file = path.join(directory, 'release.cjs');
  try {
    fs.writeFileSync(file, download);
    execFileSync(process.execPath, ['--check', file], { stdio: 'pipe' });
    return null;
  } catch (error) {
    return String(error.stderr || error.message).trim();
  } finally {
    fs.rmSync(directory, { recursive: true, force: true });
  }
}

export function apply({ root, download }) {
  const header = parseHeader(download.toString('utf8'));
  const reject = (reason) => ({ status: 'rejected', reason });
  if (!header) return reject('no userscript header with a name and version');
  if (header.name !== NAME) return reject(`unexpected script name "${header.name}"`);
  if (!/^\d+(\.\d+)*$/.test(header.version)) return reject('version is not a dotted number');

  const target = path.join(root, SCRIPT);
  const oldVersion = parseHeader(fs.readFileSync(target, 'utf8'))?.version;
  if (!oldVersion) throw new Error(`${SCRIPT} has no version header`);
  const newVersion = header.version;
  const order = compareVersions(newVersion, oldVersion);
  if (order <= 0) return { status: order ? 'older' : 'current', oldVersion, newVersion };

  const error = syntaxError(download);
  if (error) return reject(`syntax check failed: ${error}`);

  // Work out every new file before writing any of them.
  let dchanVersion;
  const writes = Object.entries(VERSION_LINES).map(([name, pattern]) => {
    const file = path.join(root, name);
    const text = fs.readFileSync(file, 'utf8');
    const match = text.match(pattern);
    if (!match) throw new Error(`no dchan version line in ${name}`);
    dchanVersion ??= bumpVersion(match[2]);
    return [file, text.replace(pattern, `$1${dchanVersion}`)];
  });
  for (const [file, text] of [[target, download], ...writes]) fs.writeFileSync(file, text);

  return { status: 'updated', oldVersion, newVersion, dchanVersion };
}

async function main(args) {
  let download;
  if (args[0] === '--file') {
    download = fs.readFileSync(args[1]);
  } else {
    const response = await fetch(URL_RELEASE, {
      headers: { 'user-agent': 'threadwatcher-update' },
      signal: AbortSignal.timeout(60_000),
    });
    if (!response.ok) throw new Error(`download failed: HTTP ${response.status}`);
    download = Buffer.from(await response.arrayBuffer());
  }

  const result = apply({ root: process.cwd(), download });
  console.log(result);
  if (result.status === 'rejected') process.exitCode = 1;
  if (process.env.GITHUB_OUTPUT) {
    const changed = result.status === 'updated';
    const outputs = { changed, old: result.oldVersion, new: result.newVersion, dchan: result.dchanVersion };
    fs.appendFileSync(process.env.GITHUB_OUTPUT,
      Object.entries(outputs).map(([key, value]) => `${key}=${value ?? ''}\n`).join(''));
  }
}

if (import.meta.url === pathToFileURL(process.argv[1] ?? '').href) await main(process.argv.slice(2));
