# Optional thread watcher, kept current from Greasy Fork

## Intent

Visitors can switch on the owner's own userscript ("Soyjak Party Threadwatcher by Doot",
Greasy Fork 600983, 1.7.4 at time of writing) as a built-in dchan feature. New releases
published on Greasy Fork should reach the repo without hand-porting.

## Goals

- A "Thread watcher" checkbox in Options > General, off by default, per browser.
- The served userscript is byte-identical to the Greasy Fork release.
- A daily check opens a pull request when a newer version is published. A person merges it.

## Non-goals and anti-goals

- No edits to the userscript inside dchan. Its "Soyjak Party" / "soyjak.st" wording and its
  `ajax_after_post` listener (which jQuery's event does not reach) are changed upstream if wanted.
- No server or visitor browser ever fetches code from Greasy Fork.
- No automatic merge or deploy.
- The old `js/thread-watcher.js` and `js/watch.js` stay as they are, disabled.
- Updating doctos.party from dchan is a separate piece of work.

## Constraints

- The script runs in every visitor's browser who enables it, including staff, so every new
  version is reviewed before merge.
- Every change to dchan bumps the version in `inc/instance-config.php` and `README.md`
  (a patch bump that would reach 10 rolls to the next minor: 1.0.9 becomes 1.1.0).
- dchan is a template: copies of it must not start running the update job on their own.

## Approaches

| | How | Trade-off |
|---|---|---|
| A. Update command | Owner runs a script, reviews, commits | Simplest, but must be remembered |
| **B. Automatic pull request (chosen)** | Daily GitHub Action opens a PR | Hands-off detection with review; a workflow to maintain |
| C. Server self-update | Server pulls and serves new versions | No review: a bad or hijacked upload runs on the site |

The owner chose B. Loading directly from Greasy Fork in the browser was ruled out because it
exposes visitor IPs to a third party.

## Parts

1. `js/threadwatcher/threadwatcher.user.js`: the release file, header and GPL notice intact.
   Marked `eol=lf` in `.gitattributes` so it stays identical.
2. `js/threadwatcher/loader.js`, added to `additional_javascript`: registers the checkbox and,
   when enabled, injects the userscript after the page has loaded. Ticking it starts the watcher
   at once; unticking takes effect on reload. The script URL must change when the version does,
   so browsers do not keep an old copy.
3. `.github/workflows/update-threadwatcher.yml`: runs daily and on demand, only when the
   repository is `mortally4634/dchan`. It downloads the release, and rejects it unless the
   script name matches, the version is higher and `node --check` passes. It then replaces the
   file, bumps the dchan version, and opens or updates a single pull request showing the old and
   new versions. It never merges.
4. `README.md`: short note on the feature, its source and its GPL-3.0-or-later license.

## One-time setup by the owner

In GitHub: Settings > Actions > General, allow GitHub Actions to create pull requests.
GitHub pauses scheduled workflows in a public repository after 60 days without activity.

## Left to the builder

Storage key and checkbox wording, how the loader versions the script URL, the pull request
text, and how the version comparison and bump are implemented.

## Verification

The watcher works in a browser against a dchan-shaped board, index and catalog page; nothing
loads when the box is unticked; the workflow's check and bump logic is tested locally with an
older, equal, newer and malformed download.
