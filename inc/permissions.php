<?php
/*
 *  What each staff role may do, as changed by the Admin on ?/roles. Only differences from the
 *  config files are stored, so a default that changes later still reaches the site.
 */
defined('TINYBOARD') or exit;

// Never on ?/roles: whoever has one of these can take over the site or wipe it.
const IMGBOARD_ADMIN_ONLY_PERMISSIONS = [
	'edit_config' => 'Advanced configuration (every option)',
	'themes'      => 'Themes',
	'rawhtml'     => 'Raw HTML in posts and pages',
	'schizo'      => 'Schizo (site reset)',
];

// Every permission on ?/roles: name => [section, label, help, risky]. A site adds its own with
// $config['mod']['more_permissions'] in inc/instance-config.php.
function imgboard_permission_list(): array {
	global $config;
	return [
		'delete'            => ['Posts', 'Delete posts', ''],
		'deletefile'        => ['Posts', 'Delete files', 'The post stays.'],
		'spoilerimage'      => ['Posts', 'Put files behind a spoiler', ''],
		'editpost'          => ['Posts', 'Edit posts', ''],
		'move'              => ['Posts', 'Move threads and replies to another board', ''],
		'deletebyip'        => ['Posts', 'Delete everything one address posted on a board', ''],
		'deletebyip_global' => ['Posts', 'Delete everything one address posted on all boards', ''],
		'view_deleted'      => ['Posts', 'See deleted posts', 'Text only.'],
		'recent'            => ['Posts', 'See the recent posts page', ''],
		'search'            => ['Posts', 'Search', 'Posts need the next permission too. Notes, bans and the log follow their own.'],
		'search_posts'      => ['Posts', 'Search posts', ''],
		'view_filename'     => ['Posts', 'See original file names while they are stripped', ''],
		'steg'              => ['Posts', 'Look for hidden data in images', ''],

		'sticky'            => ['Threads', 'Sticky threads', ''],
		'lock'              => ['Threads', 'Lock threads', ''],
		'postinlocked'      => ['Threads', 'Post in locked threads', ''],
		'bumplock'          => ['Threads', 'Stop a thread from being bumped', ''],
		'view_bumplock'     => ['Threads', 'See which threads cannot be bumped', ''],
		'cycle'             => ['Threads', 'Cycle threads', 'Old replies are deleted as new ones come in.'],
		'loop'              => ['Threads', 'Loop threads', 'They are never deleted for being old.'],

		'ban'               => ['Bans', 'Ban, and edit bans', ''],
		'bandelete'         => ['Bans', 'Ban and delete in one click', 'Also needs the permission to ban and the one to delete.'],
		'ban_special'       => ['Bans', 'Special bans', 'Screamer and Blacklist bans, the public ban message and the fingerprint download.'],
		'unban'             => ['Bans', 'Remove bans', ''],
		'view_banlist'      => ['Bans', 'See the ban list', 'Addresses are masked for roles that may not see them.'],
		'view_ban'          => ['Bans', 'See the bans on an address', 'On the page of that address.'],
		'view_banstaff'     => ['Bans', 'See who made a ban', ''],
		'view_ban_appeals'  => ['Bans', 'See ban appeals', ''],
		'ban_appeals'       => ['Bans', 'Accept and deny ban appeals', ''],

		'reports'             => ['Queues', 'See the report queue', ''],
		'report_dismiss'      => ['Queues', 'Dismiss a report', ''],
		'report_dismiss_post' => ['Queues', 'Dismiss all reports on a post', ''],
		'report_dismiss_ip'   => ['Queues', 'Dismiss all reports from one address', ''],
		'approve_files'       => ['Queues', 'Approve and reject files', ''],
		'approve_links'       => ['Queues', 'Approve and reject links', ''],
		'reject_ban'          => ['Queues', 'Reject and block', 'The file or link of a rejected post can then never be posted again. Only in queues they may use.'],
		'ppa_approve'         => ['Queues', 'Approve and reject held posts', ''],
		'ppa_toggle'          => ['Queues', 'Choose which boards hold posts for approval', ''],
		'vote_delete'         => ['Queues', 'Propose deleting a post', 'For roles that may not delete themselves.'],
		'vote_ban'            => ['Queues', 'Propose a ban', 'For roles that may not ban themselves.'],
		'approve_mod_requests' => ['Queues', 'Decide on those proposals', ''],

		'show_ip'      => ['Visitors', 'See real IP addresses', 'Many pages about visitors need this one.', true],
		'fp_ip_token'  => ['Visitors', 'See a cloaked address next to posts', 'For roles that may not see the real one.'],
		'fp_hashed'    => ['Visitors', 'See fingerprints and their pages', 'Cloaked, unless the role may see real ones.'],
		'fp_raw'       => ['Visitors', 'See real fingerprints, cookies and device ids', 'Private data of visitors.', true],
		'fp_staff'     => ['Visitors', 'See which staff accounts used a device', ''],
		'fp_trust'     => ['Visitors', 'Change the trust score of a device', ''],
		'fp_data'      => ['Visitors', 'Open and export the data of all visitors', 'The User fingerprint data page.', true],
		'view_notes'   => ['Visitors', 'Read notes about visitors', ''],
		'create_notes' => ['Visitors', 'Write notes about visitors', ''],
		'remove_notes' => ['Visitors', 'Delete notes about visitors', ''],
		'modlog_ip'    => ['Visitors', 'See what staff did about an address', 'On the page of that address.'],

		'capcode_box'          => ['Posting as staff', 'Post with a capcode', 'Mediator and Janitor have no capcode of their own, so they can only use custom ones open to them.'],
		'tripcode_box'         => ['Posting as staff', 'Use tripcodes on every board', ''],
		'bypass_field_disable' => ['Posting as staff', 'Use fields a board has turned off', 'Such as the name on an anonymous board.'],
		'bypass_filters'       => ['Posting as staff', 'Skip the spam filters and waiting times', ''],
		'postunoriginal'       => ['Posting as staff', 'Repeat text on boards that only allow original posts', ''],
		'post_darknet_links'   => ['Posting as staff', 'Post links to darknets while they are refused', ''],
		'bypass_poll_choice_limit' => ['Posting as staff', 'Make polls with any number of choices', ''],
		'poll_snooping'        => ['Posting as staff', 'See poll results that are hidden', ''],

		'suggest_blocklists' => ['Blocks and protection', 'Suggest words and links to block', ''],
		'edit_blocklists'    => ['Blocks and protection', 'Block words, links and files', 'And decide on suggestions.'],
		'edit_ipblock'       => ['Blocks and protection', 'Block addresses and devices from the whole site', ''],
		'edit_vpn_block'     => ['Blocks and protection', 'Block VPNs and proxies', ''],
		'edit_protection'    => ['Blocks and protection', 'Darknet block and raid alert', ''],
		'pow_check'          => ['Blocks and protection', 'Turn the proof-of-work check on and off', ''],
		'attack_mode'        => ['Blocks and protection', 'Attack mode', ''],
		'killswitch_temp'    => ['Blocks and protection', 'Maintenance', 'Closes the site for visitors.'],
		'edit_apis'          => ['Blocks and protection', 'APIs & integrations', 'Captcha, StopForumSpam and other services, with their keys.', true],

		'manageboards'       => ['Boards and content', 'Edit boards', 'Title and subtitle.'],
		'edit_board_names'   => ['Boards and content', 'Board options and the nameroll', ''],
		'newboard'           => ['Boards and content', 'Create boards', ''],
		'deleteboard'        => ['Boards and content', 'Delete boards', 'Also needs the permission to edit boards.', true],
		'cattywipe'          => ['Boards and content', 'Wipe a board', 'Deletes everything but the sticky threads.', true],
		'edit_pages_content' => ['Boards and content', 'Edit the rules, homepage text and ban reasons', ''],
		'edit_pages'         => ['Boards and content', 'Edit static pages', ''],
		'edit_topbar'        => ['Boards and content', 'Edit the top bar', ''],
		'edit_capcodes'      => ['Boards and content', 'Capcode styles and custom capcodes', ''],
		'news'               => ['Boards and content', 'Post news', ''],
		'news_delete'        => ['Boards and content', 'Delete news', ''],
		'manage_surveys'     => ['Boards and content', 'Make surveys and read the answers', ''],
		'manage_passes'      => ['Boards and content', 'Approve and revoke passes', ''],
		'admin_passes'       => ['Boards and content', 'Rename the pass and make boards pass-only', ''],

		'change_password'    => ['Staff', 'Change their own password', ''],
		'manageusers'        => ['Staff', 'See the list of staff', ''],
		'createusers'        => ['Staff', 'Create accounts', 'Only for roles below their own.', true],
		'editusers'          => ['Staff', 'Change passwords and boards of accounts', 'Only of roles below their own, and only boards they work on themselves.', true],
		'promoteusers'       => ['Staff', 'Promote and demote', 'Only up to the role below their own.', true],
		'deleteusers'        => ['Staff', 'Delete accounts', 'Also needs the permission to change accounts.', true],
		'create_pm'          => ['Staff', 'Send private messages', ''],
		'view_all_pms'       => ['Staff', 'Open the page with everyone\'s private messages', 'Private data of staff.', true],
		'master_pm'          => ['Staff', 'Open a private message sent to someone else', 'Private data of staff.', true],
		'noticeboard'        => ['Staff', 'Read the noticeboard', ''],
		'noticeboard_post'   => ['Staff', 'Post on the noticeboard', ''],
		'noticeboard_delete' => ['Staff', 'Delete from the noticeboard', ''],

		'site_settings'  => ['Site and logs', 'Site settings', 'Also logs out staff of the same role or lower.', true],
		'rebuild'        => ['Site and logs', 'Rebuild the site', ''],
		'upgrade_db'     => ['Site and logs', 'Update the database after an upgrade', ''],
		'modlog'         => ['Site and logs', 'See the moderation log', ''],
		'mod_board_log'  => ['Site and logs', 'See the moderation log of one board', ''],
		'show_ip_modlog' => ['Site and logs', 'See addresses of staff in the log', ''],
		'edit_modlog'    => ['Site and logs', 'Edit and delete log entries', 'These changes are not logged.', true],
		'server_logs'    => ['Site and logs', 'See the server logs', 'With real addresses.', true],
	] + (array)($config['mod']['more_permissions'] ?? []);
}

// The roles a permission can start at, lowest first, and DISABLED (99) for nobody.
function imgboard_permission_levels(): array {
	global $config;
	$levels = array_map('intval', array_keys($config['mod']['groups']));
	sort($levels);
	return $levels;
}

// A posted or stored level, or null when it is not a role.
function imgboard_permission_clean($level): ?int {
	if (!is_scalar($level) || !preg_match('/\A\d{1,2}\z/', (string)$level)) return null;
	return in_array((int)$level, imgboard_permission_levels(), true) ? (int)$level : null;
}

// What the config files say, before the Admin's changes.
function &imgboard_permission_defaults(): array {
	static $defaults = [];
	return $defaults;
}

// Runs on every loadConfig(), which starts again from the config files.
function imgboard_apply_permissions(): void {
	global $config;
	$stored = json_decode(imgboard_setting_get('role_permissions'), true);
	$defaults = &imgboard_permission_defaults();
	$defaults = [];
	foreach (imgboard_permission_list() as $name => $def) {
		if (isset($config['mod'][$name])) $defaults[$name] = (int)$config['mod'][$name];
	}
	foreach (is_array($stored) ? $stored : [] as $name => $level) {
		$level = imgboard_permission_clean($level);
		// Plain assignment on purpose: edit_ban and flood are references and follow along.
		if ($level !== null && isset($defaults[$name])) $config['mod'][$name] = $level;
	}
}

// What the Admin gave to and took from a role: [labels gained, labels lost].
function imgboard_permission_changes(int $type): array {
	global $config;
	$gained = $lost = [];
	foreach (array_intersect_key(imgboard_permission_list(), imgboard_permission_defaults()) as $name => $def) {
		$was = $type >= imgboard_permission_defaults()[$name];
		$is = $type >= (int)$config['mod'][$name];
		if ($is && !$was) $gained[] = $def[1];
		if ($was && !$is) $lost[] = $def[1];
	}
	return [$gained, $lost];
}
