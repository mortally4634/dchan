#!/usr/bin/env bash
# Offer the files changed by update.mjs as one pull request. Run from a checkout of main by
# .github/workflows/update-threadwatcher.yml with OLD, NEW and DCHAN set. Never merges.
set -euo pipefail

branch=threadwatcher-update
script=js/threadwatcher/threadwatcher.user.js
title="Update thread watcher to $NEW (dchan $DCHAN)"
body="Thread watcher $OLD to $NEW from [Greasy Fork](https://greasyfork.org/en/scripts/600983-soyjak-party-threadwatcher-by-doot); dchan $DCHAN.

Review the change to \`$script\` before merging: it runs in the browser of every visitor who enables the watcher, staff included."

prs=$(gh pr list --head "$branch" --state all --limit 100 --json state,title --jq '.[] | .state + "\t" + .title')

# Closing a pull request unmerged declines that version.
if grep -qF "$(printf 'CLOSED\tUpdate thread watcher to %s (' "$NEW")" <<<"$prs"; then
	echo "Version $NEW was closed without merging; leaving it."
	exit 0
fi

# Leave the branch alone if it already holds this release on top of the current main.
pushed=
if ! { git ls-remote --exit-code --heads origin "$branch" >/dev/null &&
	git fetch --quiet origin "$branch" &&
	git merge-base --is-ancestor HEAD FETCH_HEAD &&
	git diff --quiet FETCH_HEAD -- "$script"; }; then
	git switch --quiet -C "$branch"
	git add -- "$script" inc/instance-config.php README.md
	git -c user.name='github-actions[bot]' \
		-c user.email='41898282+github-actions[bot]@users.noreply.github.com' \
		commit --quiet -m "$title"
	git push --quiet --force origin "$branch"
	pushed=1
fi

if ! grep -q "^OPEN" <<<"$prs"; then
	gh pr create --base main --head "$branch" --title "$title" --body "$body"
elif [ -n "$pushed" ]; then
	gh pr edit "$branch" --title "$title" --body "$body"
else
	echo "The pull request is already up to date."
fi
