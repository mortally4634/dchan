<?php

/*
 *  Staff role capcodes and role guides.
 */

defined('TINYBOARD') or exit;

const IMGBOARD_ROLE_RANKS = [
	'Mediator' => 5, 'Janitor' => 10, 'Mod' => 20, 'Admin' => 30, 'Manager' => 35, 'Root' => 40,
];

const IMGBOARD_ROLE_CAPCODES = [20 => 'Mod', 30 => 'Admin', 35 => 'Manager', 40 => 'Root'];

// The capcode a role posts with from the Capcode box, or null if it gets no box.
function imgboard_role_capcode(int $type): ?string {
	global $config;
	return isset($config['mod']['capcode'][$type]) ? (IMGBOARD_ROLE_CAPCODES[$type] ?? null) : null;
}

// The role guide PM (HTML) for a staff rank, or null. $rules is imgboard_rules_list().
function imgboard_role_guide(int $type, array $rules): ?string {
	$role = array_search($type, IMGBOARD_ROLE_RANKS, true);
	if ($role === false) return null;

	$list = fn(array $items) => '<ul><li>' . implode('</li><li>', $items) . '</li></ul>';
	$section = fn(string $title, string $body) => "<p><strong>$title</strong></p>$body";
	$mediator = $type < 10;
	$ban = $mediator ? 'propose a ban' : 'ban';

	$out = "<p><strong>Role guide: $role</strong></p>";

	if ($type <= 30) {
		$anon = $type < 20
			? [ 'Your role has no capcode. Never say or hint on public boards that you are staff unless a Manager or Root tells you to.' ]
			: [ 'Post as an ordinary user: leave the Capcode box unticked and type no capcode unless a Manager or Root tells you to.',
				"When told to, tick Capcode under Flags in the post form (in the mod panel). It posts ## $role." ];
		$title = 'Stay anonymous';
	} else {
		$anon = [ "Tick Capcode under Flags in the post form (in the mod panel) to post ## $role.",
			'Keep it for official statements and post without it otherwise.' ];
		$title = 'Your capcode';
	}
	$anon[] = 'On /j/ the #number after your name is your account number in Manage users.';
	$anon[] = 'Anything you see in the mod panel stays among staff.';
	$out .= $section($title, $list($anon));

	$duties = [
		5 => [ 'Work the pending queues: media (MPA), links (LPA) and held posts.',
			'Outside the pending queues you cannot delete or ban directly: use the propose delete and propose ban controls on the post, and say which rule it breaks.',
			'Keep notes on posters, run the file steganography check and read the noticeboard.' ],
		10 => [ 'Delete posts and files, delete by IP, spoiler images and ban.',
			'Work the report queue, and approve or deny Mediator proposals.',
			'Suggest word and link blocklist entries, and send private messages.' ],
		20 => [ 'Manage the word and link blocklists, the ban list, unbans and ban appeals.',
			'Sticky, lock, cycle and bumplock threads; see IP addresses and recent posts.',
			'Post on the noticeboard.' ],
		30 => [ 'Create and manage accounts ranked below you, and create and manage boards.',
			'Edit posts, the rules, news and site pages; turn post holding on or off per board.',
			'Read the moderation log, rebuild the site, wipe a board (CattyWipe) and close the site temporarily (Temp-JSID).' ],
		35 => [ 'Open and export visitor fingerprint data.',
			'Schizo reset wipes the site and cannot be undone: only on the instruction of Root.' ],
		40 => [ 'You own the site: JSID, the config editor, themes and raw HTML are yours alone.',
			'Only you assign the Manager and Root roles.',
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

	if ($type === 40) {
		$pending = 'Leave it pending (it is hidden from the public) and ban the poster without deleting. Report it (NCMEC CyberTipline), then Reject + hashban.';
		$public = 'If it is already public, take it down at once with ban and delete, note the board, post number and time, and report it.';
	} elseif ($mediator) {
		$pending = 'Do not Reject it: that deletes the evidence, and a pending file is hidden from the public. Propose a ban and tell a Manager or Root at once, on /j/ (text only) or directly.';
		$public = 'If it is already public, propose deletion and a ban and alert any Janitor or higher immediately.';
	} else {
		$pending = 'Do not Reject it: that deletes the evidence, and a pending file is hidden from the public. Ban the poster without deleting and tell a Manager or Root at once.';
		$public = 'If it is already public, take it down at once with ban and delete, note the board, post number and time, and tell Root.';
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

// Sends a staff account the guide for its real rank, once each time the rank changes.
function imgboard_deliver_role_guide(array $mod): bool {
	$id = (int)$mod['id'];
	$type = (int)($mod['real_type'] ?? $mod['type']);
	if (!in_array($type, IMGBOARD_ROLE_RANKS, true)) return false;
	$key = 'role_guide_' . $id;
	if (imgboard_setting_get($key) === (string)$type) return false;
	$guide = imgboard_role_guide($type, imgboard_rules_list(2000));

	// Claim before sending: of simultaneous page loads, only the one that changes the row sends.
	$q = prepare("INSERT IGNORE INTO ``imgboard_settings`` (`name`, `value`) VALUES (:n, '')");
	$q->bindValue(':n', $key);
	$q->execute() or error(db_error($q));
	$q = prepare("UPDATE ``imgboard_settings`` SET `value` = :v WHERE `name` = :n AND (`value` IS NULL OR `value` <> :old)");
	$q->bindValue(':n', $key);
	$q->bindValue(':v', (string)$type);
	$q->bindValue(':old', (string)$type);
	$q->execute() or error(db_error($q));
	if ($q->rowCount() !== 1) return false;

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

// True if a typed capcode names a role ranked above $type.
function imgboard_capcode_outranks(string $cap, int $type): bool {
	// Full-width letters, invisible characters and blank fillers must not hide a role name.
	$plain = (string)preg_replace('/[\p{C}\p{Z}\p{M}\s\x{115F}\x{1160}\x{2800}\x{3164}\x{FFA0}]+/u', '',
		mb_convert_kana($cap, 'a', 'UTF-8'));
	foreach (IMGBOARD_ROLE_RANKS as $name => $rank) {
		if (strcasecmp($plain, $name) === 0) return $rank > $type;
	}
	return false;
}
