# Optional Thread Watcher Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ship the owner's thread watcher userscript as an opt-in dchan feature that stays current through reviewed pull requests.

**Architecture:** The release file is vendored unmodified and injected by a small loader when the visitor ticks a box. A Node script downloads and validates new releases and bumps the version; a daily GitHub Action runs it and a shell script publishes one pull request.

**Tech Stack:** Browser JavaScript with jQuery (existing), Node's built-in test runner, Bash, GitHub Actions.

**Spec:** `docs/superpowers/specs/2026-11-29-threadwatcher-design.md`

## Global Constraints

- No commits or pushes by the agent (owner's standing rule). No commit steps in this plan.
- Served userscript is byte-identical to `https://update.greasyfork.org/scripts/600983/Soyjak%20Party%20Threadwatcher%20by%20Doot.user.js`.
- Required script name: `Soyjak Party Threadwatcher by Doot`.
- Off by default; storage `localStorage.threadwatcher === 'true'`; checkbox label `Thread watcher`.
- Version bump: patch + 1; a patch that would reach 10 becomes next minor, patch 0 (1.0.9 -> 1.1.0). This change: 1.2.6 -> 1.2.7.
- Workflow runs only when `github.repository == 'mortally4634/dchan'`; it never merges.
- No browser or dchan server fetches from Greasy Fork.

## Review Focus

- Staff mod view (`mod.php?/...`): the script builds wrong thread URLs there, so the watcher must not load.
- Greasy Fork answers with an HTML error or challenge page: rejected, nothing written.
- A daily run while a pull request is already open: no new commit or force-push.
- A pull request the owner closed unmerged: the same version is not proposed again.
- Box ticked, unticked and ticked again on one page: the script is injected once.

---

### Task 1: Vendored script and loader

**Files:**
- Create: `js/threadwatcher/threadwatcher.user.js` (the downloaded 1.7.4 release, copied byte for byte)
- Create: `js/threadwatcher/loader.js`
- Create: `tools/threadwatcher/loader.test.mjs`
- Modify: `inc/config.php` (after the `js/image-hover.js` line), `.gitattributes`, `README.md`, `inc/instance-config.php`

**Interfaces:**
- Produces: `js/threadwatcher/threadwatcher.user.js`, the path Task 2 overwrites.

- [ ] **Step 1:** Write `loader.test.mjs`. Run `loader.js` in `node:vm` with stubbed `$`, `Options`, `localStorage`, `document`, `configRoot = '/'`, `inMod`, and `document.currentScript.src = 'https://x.test/js/threadwatcher/loader.js?v=42'`. Assert:
  - unset storage: checkbox added to `general`, unchecked, no script injected
  - stored `'true'`: one script with `src === '/js/threadwatcher/threadwatcher.user.js?v=42'`
  - tick, untick, tick: stored value follows; exactly one script injected
  - `inMod === true` with stored `'true'`: no checkbox, no script
  - `Options` undefined with stored `'true'`: script injected, no error
- [ ] **Step 2:** `node --test tools/threadwatcher/` fails (loader missing).
- [ ] **Step 3:** Write `loader.js`. Read the `?v=` query from `document.currentScript.src` at top level; act inside `$(function(){...})`.
- [ ] **Step 4:** Tests pass. Copy the release file; `cmp` against the download reports nothing.
- [ ] **Step 5:** Add `$config['additional_javascript'][] = 'js/threadwatcher/loader.js';`, add `js/threadwatcher/threadwatcher.user.js -text` to `.gitattributes`, add a README note (what it is, Greasy Fork source, GPL-3.0-or-later, not in mod view), bump to 1.2.7.

### Task 2: Update job

**Files:**
- Create: `tools/threadwatcher/update.mjs`, `tools/threadwatcher/update.test.mjs`
- Create: `tools/threadwatcher/publish.sh`, `tools/threadwatcher/publish.test.mjs`
- Create: `.github/workflows/update-threadwatcher.yml`
- Modify: `.gitattributes` (`*.sh` is already LF)

**Interfaces:**
- Produces: `parseHeader(source: string): {name, version} | null`; `compareVersions(a, b): -1|0|1` (numeric per dot segment); `bumpVersion(v: string): string`; `apply({root, download}): {status: 'updated'|'current'|'older'|'rejected', reason?, oldVersion?, newVersion?, dchanVersion?}`.
- CLI: `node tools/threadwatcher/update.mjs [--file <path>]` downloads (or reads `--file`), calls `apply` on the working directory, appends `changed`, `old`, `new`, `dchan` to `$GITHUB_OUTPUT`; exits 1 on `rejected` or a failed download.
- `publish.sh` reads `OLD`, `NEW`, `DCHAN` from the environment; branch `threadwatcher-update`; title `Update thread watcher to $NEW (dchan $DCHAN)`.

- [ ] **Step 1:** Write `update.test.mjs` against a temporary root holding the three target files. Assert:
  - newer: `updated`, file equals download exactly, both version lines read 1.2.8 from 1.2.7
  - equal: `current`; lower: `older`; `1.10.0` is newer than `1.9.9`
  - HTML page, wrong `@name`, missing `@version`, syntax error: `rejected`, all files unchanged
  - README without a version line: throws, all files unchanged
  - `bumpVersion`: `1.2.7 -> 1.2.8`, `1.0.9 -> 1.1.0`
- [ ] **Step 2:** Tests fail (module missing).
- [ ] **Step 3:** Write `update.mjs`. Syntax check with `node --check` on a temporary copy; compute every new file content before writing any.
- [ ] **Step 4:** Tests pass.
- [ ] **Step 5:** Write `publish.test.mjs`: a temporary bare repo as `origin` and a fake `gh` on `PATH` that records calls. Assert:
  - first run pushes the branch and calls `pr create` once
  - identical second run with the PR open: branch commit unchanged, no `pr create`
  - main advanced: branch refreshed, `pr edit`, no second `pr create`
  - closed unmerged PR for the same version: no push, no `pr create`
- [ ] **Step 6:** Tests fail, write `publish.sh`, tests pass.
- [ ] **Step 7:** Write the workflow: `schedule` (daily) and `workflow_dispatch`; the repository condition; `permissions: contents: write, pull-requests: write`; checkout `main` with full history, run the tests, run `update.mjs`, run `publish.sh` when `changed == 'true'` with `GH_TOKEN`. Lint with actionlint.

### Task 3: End-to-end check

- [ ] **Step 1:** If no `vichan_*` containers exist, bring up a throwaway stack from a copy of the working tree in the scratchpad, create a board, and post threads and replies.
- [ ] **Step 2:** In a headless browser, verify on index, thread and catalog pages: nothing loads when unticked; ticking shows the panel; Watch adds a row with a correct `/board/res/N.html` link; a new reply raises the unread count; replying and creating a thread auto-watch per the script's settings; no console errors from the watcher.
- [ ] **Step 3:** Run all tests and `php -l` (in Docker) on changed PHP files. Remove the throwaway stack. Review `git diff`.
