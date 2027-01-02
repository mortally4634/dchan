<?php

/*
 *  Staff role capcodes and role guides.
 */

defined('TINYBOARD') or exit;

const IMGBOARD_ROLE_RANKS = [
	'Mediator' => 5, 'Janitor' => 10, 'Mod' => 20, 'Manager' => 30, 'Admin' => 40,
];

const IMGBOARD_ROLE_CAPCODES = [20 => 'Mod', 30 => 'Manager', 40 => 'Admin'];

// Bump to the current unix epoch whenever a moderation feature changes what a role
// guide should say. Delivery re-sends every staff member their guide when it changes,
// and the guide heading shows this as "(role) Role Guide, Updated (epoch)".
const IMGBOARD_ROLE_GUIDE_VERSION = 1798887585;

// The capcode a role posts with (via "## Role" in the name field), or null if it gets none.
function imgboard_role_capcode(int $type): ?string {
	global $config;
	return isset($config['mod']['capcode'][$type]) ? (IMGBOARD_ROLE_CAPCODES[$type] ?? null) : null;
}

// What the Admin changed for this role on ?/roles: [gained, lost].
function imgboard_role_guide_changes(int $type): array {
	return function_exists('imgboard_permission_changes') ? imgboard_permission_changes($type) : [[], []];
}

// The role guide PM (HTML) for a staff rank, or null. $rules is imgboard_rules_list().
function imgboard_role_guide(int $type, array $rules): ?string {
	$role = array_search($type, IMGBOARD_ROLE_RANKS, true);
	if ($role === false) return null;

	$list = fn(array $items) => '<ul><li>' . implode('</li><li>', $items) . '</li></ul>';
	$section = fn(string $title, string $body) => "<p><strong>$title</strong></p>$body";
	$mediator = $type < 10;
	$ban = $mediator ? 'propose a ban' : 'ban';

	list($gained, $lost) = imgboard_role_guide_changes($type);
	$updated = IMGBOARD_ROLE_GUIDE_VERSION;
	if ($gained || $lost) $updated = max($updated, (int)imgboard_setting_get('role_permissions_time', '0'));
	$out = "<p><strong>$role Role Guide, Updated $updated</strong></p>";

	if ($type < 40) {
		$anon = $type < 20
			? [ 'Your role has no capcode. Never say or hint on public boards that you are staff unless a Manager or the Admin tells you to.' ]
			: [ 'Post as an ordinary user: leave your capcode off unless ' . ($type < 30 ? 'a Manager or ' : '') . 'the Admin tells you to.',
				"When told to, put \"## $role\" at the end of the Name field (\"## $role\" on its own, or \"name ## $role\"). It posts ## $role." ];
		$title = 'Stay anonymous';
	} else {
		$anon = [ "Put \"## $role\" at the end of the Name field (\"## $role\" on its own, or \"name ## $role\") to post ## $role.",
			'Keep it for official statements and post without it otherwise.' ];
		$title = 'Your capcode';
	}
	$anon[] = 'On /j/ the #number after your name is your account number in Manage users.';
	$anon[] = 'Anything you see in the mod panel stays among staff.';
	$out .= $section($title, $list($anon));

	$out .= $section('Private messages', $list([
		'Staff PMs and these role guides are internal. Never screenshot, forward, quote or paste them anywhere off the site.',
		'Open your inbox at <b>Inbox</b> in the mod panel. Tick the boxes beside messages to <b>mark selected read</b> or <b>delete selected</b>; you stay on the inbox after either.',
		'Delete a PM once you have acted on it, so its contents cannot be leaked from your account later. Deleting is permanent and cannot be undone.',
		'You normally get this guide by PM automatically whenever it is updated. From <b>Role guide</b> in the mod panel (Messages) you can re-send it to yourself any time, or turn that automatic delivery off - requesting it there still works after you do.',
	]));

	$out .= $section('Your account', $list([
		'<b>New: two-step login.</b> Open <b>Two-step login</b> in the mod panel (Users &amp; staff) and add the key it shows to an authenticator app on your phone. After that you need your password and a code from the app to log in, so a stolen password alone is useless.',
		'Save the backup codes it gives you. If you lose your phone, type one in the "Login code" box instead.',
		'If the log shows <b>Right password but wrong login code</b> for your account and it was not you, someone knows your password: change it.',
	]));

	$duties = [
		5 => [ 'Work the pending queues: media (MPA), links (LPA) and held posts.',
			'<b>Changed: your queues follow your boards.</b> If your account is for certain boards only, you see and decide only what waits there, and the numbers on the dashboard count only that. When two people open the same held post, the first decision counts and the other person is told.',
			'<b>New: held by the word filter.</b> A post with words that often, but not always, go with child abuse material now waits in the queue of held posts with that note, on every board. Before, its writer was banned at once, also for harmless sentences. Clear wording still bans by itself. Read the whole post, and reject it when in doubt.',
			'Outside the pending queues you cannot delete or ban directly: use the propose delete and propose ban controls on the post, and say which rule it breaks.',
			'Next to a post you only see the address and the FP hash, each as far as your role allows. Everything else is on the IP and device pages.',
			'<b>Changed: Mediators see cloaked fingerprints too</b>, next to posts and in the queue of held posts. A tiny <b>cloak</b> in front of an address or fingerprint means it is a hash that stands for the real value. The same visitor always gets the same cloak, so you can compare posts and open the page of a fingerprint to see what else it posted. Mediators and Janitors see cloaked addresses and fingerprints, Mods see real addresses and cloaked fingerprints, and Managers and up see everything.',
			'Keep notes on posters, run the file steganography check and read the noticeboard.' ],
		10 => [ 'Delete posts and files, spoiler images, and ban &mdash; up to <b>Ban &amp; Delete all posts by this IP on the board</b> (B&amp;D++). The cross-board version stays with Mods and up.',
			'<b>New: tick several posts</b> in a thread or on a board page and a bar appears. It deletes them, deletes or spoilers their files, bans everyone who made them, or deletes every reply those people made in the thread.',
			'<b>New: Ban reporter</b> in the report queue, for people who send false reports. It also removes everything else they reported.',
			'Your ban form is the short one: IP/subnet, reason, length, boards, <b>Also block</b> and <b>Show this post in the ban list</b>. The Screamer / Blacklist ban types, the public attached message and the fingerprint .txt are Mod-and-up options.',
			'The ban list is cloaked for you too: masked IPs, staff shown as "?", and no fingerprint or ban-type badges.',
			'Banning one IPv6 address covers the whole /64 network it belongs to, because one home connection owns all of it and can change address at will.',
			'Work the report queue, and approve or deny Mediator proposals.',
			'On a fingerprint page (?/fp) you can add a <b>trust contribution</b>: a signed adjustment with a reason, summed into the trust score shown there and on the IP page &mdash; dock a device you know is a spammer the signals missed, or vouch for a false positive. It never rewrites the client-reported trust, and any adjustment can be removed.',
			'<b>Changed: banning a common device.</b> Identical phones and privacy browsers share one fingerprint. A ban on such a visitor now follows their address and cookie only, so other people with the same phone are left alone. The fingerprint of many people cannot be banned from its own page any more.',
			'Suggest word and link blocklist entries (on the Blocks page), and send private messages.' ],
		20 => [ 'Manage the Blocks page &mdash; word, link and file-hash blockers and the IP &amp; fingerprint ban registry, all in one place &mdash; plus the ban list, unbans and ban appeals.',
			'Sticky, lock, cycle, loop and bumplock threads; see IP addresses and recent posts.',
			'<b>New: [Loop]</b> on a thread. A looped thread is never deleted for being old and people can keep replying to it. It is not the same as <b>[Cycle]</b>, which deletes the oldest replies when a thread is full.',
			'<b>New icons</b> next to a thread\'s number, also in the catalog: sticky, locked, looped, cyclical, restricted, images only and desktop only. Bumplocked threads still show an icon to staff only.',
			'<b>New: words in the email field.</b> Besides <b>sage</b>, visitors can type <b>supersage</b> to push a thread from page 1 to page 2, and <b>anonymous</b> to hide their name and poster ID. You still see their address and fingerprint.',
			'<b>New: options for whoever starts a thread</b>, on boards where a Manager allows them. <b>Restricted</b>: banned and new visitors cannot read the thread. <b>Images only</b>: every reply needs an image. <b>Desktop only</b>: phones and tablets cannot read it. You can always read every thread, so keep an eye on restricted ones: visitors who cannot open them cannot report them.',
			'A post caught by the word or link blocklist is now quietly refused: the poster only sees the ordinary "Flood detected" message, is never banned and is never told a filter fired. A copy is kept in the deleted-posts archive (?/deleted) so you can see what was posted, with a moderation-log entry linking to it &mdash; a blocked link is stripped from that copy first (it may point at illegal content), while blocked words are kept as written. Repeats of the same blocked post are deduped so they cannot flood the archive.',
			'<b>Move</b> a thread to another board (the [Move] control on the post): it leaves a locked "Moved to &gt;&gt;&gt;/board/id" shadow in the original, capcoded as your role. A single reply can be moved into another thread as well. Files and links still waiting for approval keep waiting after a move.',
			'<b>Changed: moving</b> needs the permission on both boards: you can only move to a board that your account is for.',
			'<b>Editing a ban</b> now changes only what you fill in. Leave the reason or length empty to keep it as it is, and write <b>permanent</b> for a ban without an end. Before, an empty length made the ban permanent.',
			'Every ban can carry a <b>staff note</b>, which the banned person and the public never see. When someone keeps changing address, edit the ban and choose <b>Covers</b> to widen it to the network around the address. That also bans everyone else in that network, so give it an end date.',
			'The word blocklist now also catches accents, fancy letters and look-alike Cyrillic or Greek letters, so one plain entry is enough.',
			'<b>Device alerts</b> (?/fp-alerts): staff are warned when a poster closely matches a banned device, even after a change of address or cookies, and when many new visitors arrive at once. The post goes up as normal. Open the device page, compare the evidence, then decide.',
			'A device page starts with a <b>verdict</b> in plain words, followed by a timeline of when each detail first turned up. A privacy browser (Tor Browser, LibreWolf, Brave) is only labelled and is never a reason to act. Trust drops only when a browser contradicts itself or sends faked data.',
			'The device page now <b>names the exact browser</b>, for example <i>LibreWolf 162 on Linux</i>, with how sure it is and the reasons under <b>How we know</b>. It goes by what the browser can do, not by the name it gives, so a browser that pretends to be another one is marked <b>not true</b>. The browser alone is no reason to act: many people use the same one.',
			'<b>New on device pages:</b> the verdict points out a clock that does not fit the country the visitor connects from (usually a VPN, or someone travelling), two different languages, typing with a machine\'s rhythm, and more than four networks in a day. These are hints and cost no trust. Two new spoof tells do cost trust: a report that is <b>an exact copy</b> of another visitor\'s, and a script that <b>only claims to be a browser</b>.',
			'An alert of the type <b>Flood</b> means the site noticed far more requests than usual and is checking new visitors by itself. Search is closed until it is over. You do not have to do anything.',
			'An alert can also say that a poster looks like <b>the same computer as a banned device</b> with another browser. That is a hint, not proof: two people in one home can look the same. Nobody is blocked because of it, so compare the posts before you act.',
			'<b>New on device pages: Same browser.</b> Firefox changes its fingerprint every time it starts, and a browser update can change it too. Other fingerprints with the same cookie are now listed on that line. They are one visitor, not alts.',
			'<b>Better at recognising Firefox.</b> A banned visitor who deletes their cookies or updates their browser now usually raises a near match alert; before, Firefox users slipped through. Expect more alerts, and compare the posts before you act: two people can have the same kind of computer.',
			'What happens to a near match is set on the <b>Blocks</b> page: <b>Warn</b> (the default) or <b>Enforce</b>, which also bans the match. Devices that many people share are never matched this way.',
			'An IP page lists every fingerprint seen there again, including visitors known only by a cookie. A browser that staff have used is marked (staff).',
			'Post on the noticeboard.' ],
		30 => [ '<b>Changed: your role is called Manager.</b> It joins what used to be Admin and Manager, so there can be more than one of you. You now also change <b>Site settings</b>. Private messages between other staff, the service keys, the bulk export of visitor data and the Schizo reset are for the Admin only.',
			'Create and manage accounts ranked below you (only the Admin appoints Managers), and create and manage boards. Creating, changing or deleting an account asks for your own password. If someone loses their phone and their backup codes, tick <b>Turn off</b> beside Two-step login on their account page, once you are sure it is really them.',
			'<b>New on the Boards page:</b> choose per board which options people may turn on when they start a thread: Poster IDs, Country flags, Restricted, Images only and Desktop only. All are off until you tick them.',
			'Edit posts (including the name field), the rules, news and site pages; turn post holding on or off per board.',
			'Edit the predefined <b>ban reasons</b> and the visitor-facing <b>messages</b> from <b>Ban reasons &amp; messages</b> (in Content, beside Edit rules): preset reasons fill the ban form, and the refusal messages a visitor sees are editable without a code change. The blocked word / link refusal stays on the generic "Flood detected" message on purpose &mdash; keep it generic.',
			'<b>Changed: site pages.</b> A page cannot take the name of something the site already has, such as <i>index</i>, and deleting a page now also takes it off the site. Pages written before this update may show a visitor your "unread PM" line: open each one and save it once more.',
			'<b>Changed: accounts.</b> You can only give or take away boards that you look after yourself, and every change of boards is in the moderation log.',
			'Set staff capcode colours (Capcode styles), and block IPs, fingerprints, words, links and file hashes from the one <b>Blocks</b> page on the dashboard.',
			'When a Mod or Janitor reads you a cloak, open <b>?/fp/</b> followed by it: you land on the real fingerprint. Every fingerprint page shows its cloak too.',
			'Turn the Proof-of-work check and the darknet block on or off from the dashboard. Each has its own settings page.',
			'<b>Changed: Darknet block</b> (it was called Tor / I2P block). It now also refuses visitors from the Nym mixnet and keeps a full list of Tor exits, updated every night. GNUnet, Lokinet, Hyphanet and ZeroNet visitors cannot be recognised, but links to those networks are refused in posts when <b>Refuse links to darknets</b> is on in Site settings.',
			'<b>Automatic flood protection</b> is new: when far too many requests arrive, the site checks every new visitor with the proof-of-work check, closes search and puts everything back when it is over. It is on by default; the switch is on the Proof-of-work page.',
			'If that is not enough during a flood, turn on <b>Attack mode</b> from the dashboard. Cloudflare then checks every visitor first. Turn it off when the flood is over, or let the timer do it. The Admin has to add the Cloudflare keys once.',
			'<b>Changed: Server red logs</b> (dashboard, Security &amp; blocks) lists requests that look like an attack, with the address, fingerprints and what they tried. Tick lines and press <b>Banish</b>: the address and the fingerprints seen there are blocked from every page (403). That is not a ban, so the ban list stays clean. Tick <b>Also place a ban</b> only if you want one in the ban list, for example for the Screamer. Read the request first: a trick link can send an innocent visitor there.',
			'<b>New: Blocked fingerprints</b> on the <b>Blocks</b> page. A fingerprint or cookie on that list gets a 403 on every page, from any address. You can add one there or from its fingerprint page, and unblock it again. Identical phones share a fingerprint, so look at who has it before you block it.',
			'<b>Changed: Surveys &amp; polls</b> (dashboard, Content). Make a survey with up to 15 questions (pick one, pick several, or a written answer), or a poll with one, and choose whether <b>every question must be answered</b>. Each one has its own link: press <b>Copy link</b> and share it. Nothing on the site lists them, so only people with the link can answer, once each. Press <b>Answers</b> to read them one person at a time, with their address and fingerprint; the totals are below. The number on the dashboard is how many answers you have not read yet. Only Managers and up can see them. Questions cannot be changed once somebody has answered.',
			'<b>New: Server yellow logs</b> (dashboard, Logs &amp; data) lists errors and refused requests. Look here when someone says a page is broken.',
			'Turn <b>VPN / proxy blocking</b> on or off from the <b>Blocks</b> page (its own "panic mode" section, off by default): two switches &mdash; block VPN/proxy users from posting, refuse them the whole site, or both. The blocklist now covers commercial VPNs plus datacenter / hosting ranges (where most open proxies live), so it is a blunt instrument &mdash; enabling it can also catch cloud/CDN traffic. A nightly cron keeps the list current via <code>tools/update-vpn-lists.php</code>.',
			'Read the moderation log, rebuild the site, wipe a board (CattyWipe) and close the site temporarily (Maintenance).',
			'Change how the site works from <b>Site settings</b>: its name, announcement, posting rules, file limits and flood limits. Every change asks for your password and is written to the log, and each setting can be put back to its default.',
			'<b>New in Site settings:</b> popular threads on the homepage, an age after which threads are no longer bumped, protection of busy or old threads from deletion by their poster, and <b>Staff must use two-step login</b>.',
			'<b>Also in Site settings:</b> how many new threads a board may get in an hour, when a busy board starts holding posts for approval, and whether posts say that staff edited them. All off by default.',
			'<b>New slider in Site settings:</b> <b>Proof-of-work difficulty</b>, from 1 to 6. If new visitors wait too long at the check, move it down one step; if scrapers get through, move it up. Everyone has to pass the check once more after a change.',
			'<b>New in Site settings:</b> how long a new visitor has to wait before they can read a restricted thread. The default is 24 hours.',
			'If a staff login may have been stolen, use <b>Log out all other staff</b> on the Manage users page.' ],
		40 => [ 'You own the site. <b>Changed:</b> your role was called Root. These are yours alone: JSID, the config editor, themes, raw HTML, the keys on <b>APIs &amp; integrations</b>, everyone\'s private messages, the full visitor fingerprint data and the Schizo reset.',
			'<b>New: Roles &amp; permissions</b> (Users &amp; staff on the dashboard). Choose the lowest role that may do each thing. Only you can open the page. Whoever gains or loses something gets a new role guide that says so.',
			'Only you can appoint Managers. There is one Admin: if you promote a Manager, they become the Admin and you become a Manager, so the site asks first.',
			'Read every private message, to or from anyone, on the <b>All private messages</b> page (?/pms). PM bodies are encrypted at rest; this page decrypts them for you. Everyone else only ever sees their own inbox.',
			'Open and export visitor fingerprint data.',
			'Configure every external service from one page &mdash; <b>APIs &amp; integrations</b> on the dashboard: captcha (the built-in no-JS dchan captcha, in Puzzle or Classic-text style, plus Cloudflare Turnstile for new threads, or Google reCAPTCHA / hCaptcha for every post), StopForumSpam (flag known-spammer IPs, dock their trust, optionally auto-reject) proxycheck.io (flag VPN / proxy IPs, with an optional key), AbuseIPDB (how often an address was reported), Cloudflare attack mode and a check for leaked staff passwords. Saving asks for your password and takes effect at once.',
			'<b>New on APIs &amp; integrations:</b> visitors whose address is on StopForumSpam or AbuseIPDB can be blocked from every page (403) or get the Screamer. Both are off until you choose. Pick a high score for the Screamer, because these lists also catch innocent people who share an address. Someone caught by mistake goes on the <b>Never block</b> list there.',
			'The Schizo reset wipes the site and cannot be undone.',
			'Curate the moderation log inline on the <b>?/log</b> page: edit, add or delete any entry, or wipe the whole log. Curating the log is not itself logged.',
			'You report illegal content to the authorities.' ],
	];
	$mine = [];
	foreach ($duties as $rank => $items) {
		if ($rank === 5 && !$mediator) {
			$items[1] = 'Mediators can only propose deletions and bans: check each proposal against the rules.';
		}
		if ($rank <= $type) $mine = array_merge($mine, $items);
	}
	$out .= $section('What you do', $list($mine));

	if ($gained || $lost) {
		$labels = fn(array $names) => '<ul><li>' . implode('</li><li>', array_map('htmlspecialchars', $names)) . '</li></ul>';
		$out .= $section('Changed on this site', '<p>The Admin changed what your role may do. Where this differs from the rest of the guide, this counts.</p>'
			. ($gained ? '<p>You may now also:</p>' . $labels($gained) : '') . ($lost ? '<p>You may no longer:</p>' . $labels($lost) : ''));
	}

	$out .= $section('Pass holders in the queues', $list([
		"Pass holders' media and links now go through the same MPA and LPA queues as everyone else. Their items are floated to the top of the queue and marked <b>PASS &middot; priority</b> &mdash; review those first.",
	]));

	$out .= $section('MPA: pending files', $list([
		'<b>Approve</b> a file that breaks no rule and fits the board.',
		'<b>Reject + hashban</b>: pornography, gore or guro, zoophilia or entomophilia, animal crush, malware and repeat spam.',
		'<b>Reject</b>: off-topic files, one-off advertising and other rule breaks.',
		'Loli, shota or cub content that is sexual or suggestive is never allowed: Reject + hashban and ' . $ban . '. If it shows a real child, follow the illegal material steps below instead. '
			. 'Non-suggestive content is a staff judgement call; if you are unsure, leave it pending for a higher rank.',
	]));

	$out .= $section('LPA: pending links', $list([
		'Judge a link by its address. Never open a suspicious one.',
		'<b>Approve</b> a link whose destination is clear, relevant and breaks no rule.',
		'<b>Reject + ban link</b> (blocks every link in that post): illegal content or directions to it (including .onion addresses), IP grabbers, malware, phishing, porn or gore sites, spam and referral links.',
		'<b>Reject</b>: off-topic links, external file or image hosts with no logical reason, and links whose destination you cannot tell.',
	]));

	$out .= $section('Held posts', $list([
		'<b>Approve</b> a post that breaks no rule. <b>Reject</b> deletes the post and its files.',
	]));

	$out .= $section($mediator ? 'When to propose a ban' : 'When to ban', $list([
		'Ban evasion, bots and posting scripts, advertising or spam, IP grabbers and malware, anything illegal, users who say they are under 18, and repeated or deliberate rule breaking.',
		'Give the rule number as the reason. A single off-topic or careless post usually only needs removing.',
		'Reject removes the post, so ' . $ban . ' first, with the control on the post shown in the queue.',
	]));

	if ($type >= 20) {
		$out .= $section('Ban types &amp; reach', $list([
			'On the ban form &mdash; whether you ban from a post, a typed-in IP, or a fingerprint directly on its <b>?/fp</b> page &mdash; pick a <b>type</b>: <b>Normal</b> (the standard ban page), <b>Screamer</b> (a strobing clip with sound plays for the banned user on every request), or <b>Blacklist</b> (a bare 403 everywhere but the ban notice).',
			"Every ban also covers the offender's device fingerprint, not just their IP, so it follows them across address changes. The ban list marks a ban that carries fingerprints with an <b>FP&times;N</b> badge.",
			'The ban form has a <b>Download .txt</b> link for the device fingerprint it covers (the same plain-text report as the ?/fp page) &mdash; handy for keeping a record of who you banned.',
			'When banning from a post you can also tick <b>Show this post in the ban list</b> (with or without a copy of its file) &mdash; this is separate from the public "(USER WAS BANNED FOR THIS POST)" message &mdash; and <b>Hash-ban</b> / <b>Link-ban</b> the file(s) or link(s) in the post, which adds them straight to the Blocks page.',
			'Deleted and banned-from posts by an IP or device now appear on its <b>?/IP</b> and <b>?/fp</b> records (if you may view deleted posts), so a poster\'s full history is visible from either page. Each page now also cross-links the other: the ?/IP page lists the fingerprints seen at that address, and the ?/fp page lists the bans on its addresses.',
		]));
	} elseif (!$mediator) {
		// Janitor: the limited ban form, no special ban types / fingerprint tooling.
		$out .= $section('Your ban form', $list([
			'The form is the short one: <b>IP/subnet</b>, <b>reason</b>, <b>length</b> and <b>boards</b>.',
			'You can still tick <b>Show this post in the ban list</b> (with or without a copy of its file) and <b>Also block</b> &mdash; <b>Hash-ban</b> / <b>Link-ban</b> the file(s) or link(s) in the post, which adds them straight to the Blocks page.',
			'The Screamer / Blacklist ban types, the public attached message and the fingerprint <b>Download .txt</b> are not on your form &mdash; those are Mod-and-up. A ban you place still covers the offender\'s device fingerprint automatically.',
			'On the ban list your view is cloaked: masked IPs, staff shown as "?", and no fingerprint or ban-type badges.',
		]));
	}

	if ($type === 40) {
		$pending = 'Leave it pending (it is hidden from the public) and ban the poster without deleting. Report it (NCMEC CyberTipline), then Reject + hashban.';
		$public = 'If it is already public, take it down at once with ban and delete, note the board, post number and time, and report it.';
	} elseif ($mediator) {
		$pending = 'Do not Reject it: that deletes the evidence, and a pending file is hidden from the public. Propose a ban and tell a Manager or the Admin at once, on /j/ (text only) or directly.';
		$public = 'If it is already public, propose deletion and a ban and alert any Janitor or higher immediately.';
	} else {
		$pending = 'Do not Reject it: that deletes the evidence, and a pending file is hidden from the public. Ban the poster without deleting and tell ' . ($type < 30 ? 'a Manager or ' : '') . 'the Admin at once.';
		$public = 'If it is already public, take it down at once with ban and delete, note the board, post number and time, and tell the Admin.';
	}
	$out .= $section('Child abuse or other illegal material', $list([
		'This covers child abuse material and other illegal media of real people or animals. Do not open, download or share it.',
		$pending,
		$public,
		'A link to it: ' . $ban . ' first, then Reject + ban link, and report the board and post number up the same way.',
	]));

	$items = '';
	foreach ($rules as $rule) {
		$items .= '<li>' . htmlspecialchars((string)$rule['text'], ENT_QUOTES, 'UTF-8') . '</li>';
	}
	// pms.message holds 64 KB.
	$body = ($items === '' || strlen($items) > 40000) ? '<p>Read them on the rules page.</p>' : "<ol>$items</ol>";
	return $out . $section('Current rules (<a href="/rules.php">rules page</a>)', $body);
}

// Has this staff account turned off automatic role-guide delivery? (set at ?/role-guide)
function imgboard_roleguide_optout(int $id): bool {
	return imgboard_setting_get('roleguide_optout_' . $id) === '1';
}

// Build and PM the guide for $type to staff account $id, unconditionally - no marker,
// no opt-out check. Used by the on-command "send it to me now" action; the automatic
// path (imgboard_deliver_role_guide) layers the marker + opt-out on top of this.
function imgboard_send_role_guide_pm(int $id, int $type): bool {
	if (!in_array($type, IMGBOARD_ROLE_RANKS, true)) return false;
	$guide = imgboard_role_guide($type, imgboard_rules_list(2000));
	if ($guide === null || $guide === '') return false;
	// Sender 0 is the site itself.
	$q = prepare("INSERT INTO ``pms`` VALUES (NULL, 0, :to, :message, :time, 1)");
	$q->bindValue(':to', $id, PDO::PARAM_INT);
	$q->bindValue(':message', $guide);
	$q->bindValue(':time', time(), PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	cache::delete('pm_unread_' . $id);
	cache::delete('pm_unreadcount_' . $id);
	return true;
}

// Sends a staff account the guide for its real rank, once each time the rank changes
// or the guide is updated (IMGBOARD_ROLE_GUIDE_VERSION bumps). A staffer can opt out of
// this automatic delivery at ?/role-guide (they can still request it there on demand).
function imgboard_deliver_role_guide(array $mod): bool {
	$id = (int)$mod['id'];
	$type = (int)($mod['real_type'] ?? $mod['type']);
	if (!in_array($type, IMGBOARD_ROLE_RANKS, true)) return false;
	// Opt-out is checked before the marker is claimed, so the marker stays stale while
	// opted out: re-opting-in (or a rank/version change meanwhile) still delivers the
	// current guide.
	if (imgboard_roleguide_optout($id)) return false;
	$key = 'role_guide_' . $id;
	// The stored marker is "<rank>:<guide version>", plus a hash of what the Admin changed for the
	// role. A change in any of them re-delivers.
	$want = $type . ':' . IMGBOARD_ROLE_GUIDE_VERSION;
	$changes = imgboard_role_guide_changes($type);
	if ($changes !== [[], []]) $want .= ':' . substr(hash('sha256', json_encode($changes)), 0, 12);
	if (imgboard_setting_get($key) === $want) return false;

	// Claim before sending: of simultaneous page loads, only the one that changes the row sends.
	$q = prepare("INSERT IGNORE INTO ``imgboard_settings`` (`name`, `value`) VALUES (:n, '')");
	$q->bindValue(':n', $key);
	$q->execute() or error(db_error($q));
	$q = prepare("UPDATE ``imgboard_settings`` SET `value` = :v WHERE `name` = :n AND (`value` IS NULL OR `value` <> :old)");
	$q->bindValue(':n', $key);
	$q->bindValue(':v', $want);
	$q->bindValue(':old', $want);
	$q->execute() or error(db_error($q));
	if ($q->rowCount() !== 1) return false;

	return imgboard_send_role_guide_pm($id, $type);
}

// The account name for a new staff member: the role plus the next number for it.
// $last is the highest number ever issued, so a deleted account's name is not reused.
function imgboard_next_staff_name(string $role, array $names, int $last): array {
	$prefix = strtolower($role);
	foreach ($names as $name) {
		if (preg_match('/^' . preg_quote($prefix, '/') . '(\d+)$/i', $name, $m)) $last = max($last, (int)$m[1]);
	}
	return [ $prefix . ($last + 1), $last + 1 ];
}

// Once, on the first rebuild after 2027-01-01: Root became Admin, and the old Admin (30) and Manager
// (35) became one role, Manager. Carries over what is stored under the old names.
function imgboard_migrate_roles(): bool {
	if (imgboard_setting_get('roles_version') === '2') return false;

	$tables = ['deleted_posts'];
	foreach (listBoards() as $b) $tables[] = 'posts_' . $b['uri'];
	foreach ($tables as $table) {
		// One statement, so that a post is never changed twice.
		query("UPDATE ``$table`` SET `capcode` = IF(`capcode` = 'Root', 'Admin', 'Manager') WHERE `capcode` IN ('Root', 'Admin')") or error(db_error());
	}

	$get = fn(string $name) => (string)imgboard_setting_get($name, '');
	// Lists of who may use a capcode. An empty list means everyone with the role.
	$both = [$get('capcode_members_Admin'), $get('capcode_members_Manager')];
	imgboard_setting_set('capcode_members_Manager', in_array('', $both, true) ? '' : implode(', ', $both));
	imgboard_setting_set('capcode_members_Admin', $get('capcode_members_Root'));
	$lines = [];
	foreach (imgboard_capcode_custom_list() as $cc) {
		$role = ['Root' => 'Admin', 'Admin' => 'Manager'][$cc['minrole']] ?? $cc['minrole'];
		$lines[] = implode(' | ', [$cc['name'], $cc['style'], $role, $cc['members']]);
	}
	if ($lines) imgboard_setting_set('capcode_custom', implode("\n", $lines));

	// Kept so that it can be undone: these accounts were the old, higher Manager.
	$old = query('SELECT `id` FROM ``mods`` WHERE `type` = 35') or error(db_error());
	imgboard_setting_set('roles_old_managers', implode(',', $old->fetchAll(PDO::FETCH_COLUMN)));
	query('UPDATE ``mods`` SET `type` = 30 WHERE `type` = 35') or error(db_error());
	imgboard_setting_set('roles_version', '2');
	return true;
}

// The name an account had before imgboard_rename_account(). A browser that logged in under it
// still counts as known, so strangers guessing at the new name cannot lock its owner out.
function imgboard_former_name(string $username): string {
	return (string)imgboard_setting_get('former_name_' . strtolower($username), '');
}

// Give an account another name, once. The password and two-step login stay; its sessions end.
// Returns what happened, or null when there is nothing to do.
function imgboard_rename_account(string $old, string $new): ?string {
	if (imgboard_former_name($new) !== '') return null;
	$find = function (string $name) {
		$q = prepare('SELECT `id` FROM ``mods`` WHERE `username` = :name');
		$q->bindValue(':name', $name);
		$q->execute() or error(db_error($q));
		return $q->fetchColumn();
	};
	if (!$id = $find($old)) return null;
	if ($find($new)) return "account $old not renamed: there already is an account called $new";

	$run = function (string $sql, array $values) {
		$q = prepare($sql);
		foreach ($values as $name => $value) $q->bindValue($name, $value);
		$q->execute() or error(db_error($q));
	};
	// Lists of who may use a capcode.
	$swap = fn(string $list) => implode(', ', array_map(fn($m) => strcasecmp($m, $old) === 0 ? $new : $m, array_filter(array_map('trim', explode(',', $list)), 'strlen')));
	foreach (IMGBOARD_STYLEABLE_CAPCODES as $cap) {
		$list = (string)imgboard_setting_get('capcode_members_' . $cap, '');
		if ($list !== '') imgboard_setting_set('capcode_members_' . $cap, $swap($list));
	}
	$lines = array_map(fn($cc) => implode(' | ', [$cc['name'], $cc['style'], $cc['minrole'], $swap($cc['members'])]), imgboard_capcode_custom_list());
	if ($lines) imgboard_setting_set('capcode_custom', implode("\n", $lines));

	$run('UPDATE ``news`` SET `name` = :new WHERE `name` = :old', [':new' => $new, ':old' => $old]);
	imgboard_login_clear(imgboard_login_user_key($new));
	// Last, so that an interrupted run starts again.
	$run('UPDATE ``mods`` SET `username` = :new WHERE `id` = :id', [':new' => $new, ':id' => $id]);
	imgboard_setting_set('former_name_' . strtolower($new), $old);
	return "account $old is now called $new";
}

// Once: ## Admin is vichan's red, whatever colour was saved for it or for Root before. It can still
// be changed on ?/capcode-styles.
function imgboard_admin_capcode_red(): bool {
	if (imgboard_setting_get('admin_capcode_red') === '1') return false;
	imgboard_setting_set('capcode_style_Admin', 'color:red');
	imgboard_setting_set('admin_capcode_red', '1');
	imgboard_apply_capcode_styles();
	return true;
}
