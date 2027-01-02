<?php

/*
 *  example.com custom moderation handlers
 *  ---------------------------------------
 *  Routed from inc/instance-config.php via $config['mod']['custom_pages']:
 *    /pending                      -> pending_all      (Files + links queue)
 *    /(\%b)/approvefile/(\d+)      -> approve_file     (CSRF-secured)
 *    /pending-links                -> redirect to /pending (legacy path)
 *    /(\%b)/approvelink/(\d+)      -> approve_link     (CSRF-secured)
 *    /blocked-(words|links)        -> blocklist        (view + add/suggest)
 *    /blocked-(words|links)/approve/(\d+) -> blocklist_approve (CSRF-secured)
 *    /blocked-(words|links)/delete/(\d+)  -> blocklist_delete  (CSRF-secured)
 *
 *  Permissions (set in inc/config.php):
 *    approve_files / approve_links : Mediator and up (5)
 *    edit_blocklists               : Mods + Managers (MOD, 20) - add/approve/delete
 *    suggest_blocklists            : Janitors (JANITOR, 10) - suggest only
 */

use Vichan\Context;

defined('TINYBOARD') or exit;
require_once __DIR__ . '/dteg-browser.php';
require_once __DIR__ . '/dteg-insight.php';
require_once __DIR__ . '/site-settings.php';
require_once __DIR__ . '/roles.php';
require_once __DIR__ . '/two-step.php';
require_once dirname(__DIR__) . '/sanitize.php';

/* ----------------------------------------------------------------------- *
 *  Config registration
 *
 *  Registered here (not only in instance-config.php) because vichan copies
 *  instance-config.php into the instance once and never updates it, while
 *  this file is symlinked and always current. instance-config.php require()s
 *  this file during config load, so these take effect on every instance.
 * ----------------------------------------------------------------------- */
global $config;

// Pin Yotsuba B as the default stylesheet for boards and the mod panel.
// (It is vichan's default already; pinning keeps it explicit and drift-proof.)
$config['default_stylesheet'] = [ 'Yotsuba B', '' ];

// Top bar "future boards": planned board URIs shown (unlinked) next to the
// current boards. Add URIs here as you announce upcoming boards, e.g. ['soy','g'].
if (!isset($config['future_boards'])) {
	$config['future_boards'] = [];
}

// Keep IPs un-hashed (no ipcrypt cloaking) so mods see the real address.
$config['ipcrypt_key'] = '';

// Always recompile Twig templates when their source changes. Without this,
// php-fpm can keep serving a stale compiled template after a template edit
// (the compiled cache is loaded without a freshness check). The per-render
// stat() cost is negligible for this instance.
$config['twig_auto_reload'] = true;

// The file-pending placeholder + thumb size live in inc/instance-config.php:
// pending.php is require_once'd and does NOT re-run on the per-board loadConfig,
// so values set here wouldn't reach a board's own render of a pending file.

// MPA (Media Pending Approval) + LPA (Link Pending Approval): the two halves of
// the /pending queue. Open to Mediator (5) and up so that role can work the
// queues. NOTE: because hasPermission is a linear threshold, lowering these to 5
// also grants them to Janitors (10) - an unavoidable consequence of the model.
// Mediators may read the noticeboard (posting stays Mod+, deleting Manager+).

$config['mod']['custom_pages']['/pending']                             = 'pending_all';
$config['mod']['custom_pages']['/(\%b)/approvefile/(\d+)']             = 'secure approve_file';
$config['mod']['custom_pages']['/(\%b)/rejectfile/(\d+)']              = 'secure reject_file';
$config['mod']['custom_pages']['/(\%b)/rejectfilehb/(\d+)']            = 'secure reject_file_hashban';
$config['mod']['custom_pages']['/pending-links']                       = 'pending_links_redirect';
$config['mod']['custom_pages']['/(\%b)/approvelink/(\d+)']             = 'secure approve_link';
$config['mod']['custom_pages']['/(\%b)/rejectlink/(\d+)']              = 'secure reject_link';
$config['mod']['custom_pages']['/(\%b)/rejectlinkban/(\d+)']           = 'secure reject_link_ban';
$config['mod']['custom_pages']['/blocked-(words|links)']               = 'secure_POST blocklist';
$config['mod']['custom_pages']['/blocked-(words|links)/approve/(\d+)'] = 'secure blocklist_approve';
$config['mod']['custom_pages']['/blocked-(words|links)/delete/(\d+)']  = 'secure blocklist_delete';
$config['mod']['custom_pages']['/blocked-hashes']                      = 'secure_POST blocklist_hashes';
$config['mod']['custom_pages']['/Blocks']                              = 'secure_POST blocks';
$config['mod']['custom_pages']['/vpn-block']                           = 'secure_POST vpn_block';
$config['mod']['custom_pages']['/fp-bans']                             = 'fp_bans';
$config['mod']['custom_pages']['/fp-bans/delete/(\d+)']                = 'secure fp_ban_delete';
$config['mod']['custom_pages']['/fp-precise']                          = 'secure_POST fp_precise';
$config['mod']['custom_pages']['/upgrade-db']                         = 'upgrade_db';

// Imgboard: Mediator moderation-by-proposal.
//   Mediators PROPOSE a post deletion / ban (GET = form, POST = file request);
//   Janitors+ review the queue and approve/deny. Perms (vote_delete / vote_ban /
//   approve_mod_requests) are defined in inc/config.php so they reach per-board
//   configs (this file is require_once'd only on the first, global config load).
$config['mod']['custom_pages']['/(\%b)/votedelete/(\d+)']   = 'secure_POST votedelete';
$config['mod']['custom_pages']['/(\%b)/voteban/(\d+)']      = 'secure_POST voteban';
$config['mod']['custom_pages']['/(\%b)/noteip/(\d+)']       = 'secure_POST noteip';
$config['mod']['custom_pages']['/mod-requests']             = 'modreq_queue';
$config['mod']['custom_pages']['/mod-requests/approve/(\d+)'] = 'secure modreq_approve';
$config['mod']['custom_pages']['/mod-requests/deny/(\d+)']    = 'secure modreq_deny';

// (Thread URLs /board/thread/… and the live auto-update JS are set in
//  inc/config.php, which re-runs on every loadConfig - see the note there.)

// Manager-editable site pages (rules / news), edited from the homepage/pages.
// Steganography check: read-only, Mediator and up (inc/mod/steg.php).
$config['mod']['custom_pages']['/steg/(\%b)/([0-9A-Za-z][0-9A-Za-z._-]*)'] = 'steg';
require_once __DIR__ . '/steg.php';
require_once __DIR__ . '/staff-roles.php';
// Pass system (poster accounts, pass-only posting): ?/passes, /pass.php.
require_once __DIR__ . '/pass.php';
// Surveys and community polls: ?/surveys, /survey.php.
require_once __DIR__ . '/surveys.php';
$config['mod']['custom_pages']['/edit-rules'] = 'secure_POST edit_rules';
$config['mod']['custom_pages']['/edit-news']  = 'secure_POST edit_news';
$config['mod']['custom_pages']['/edit-tos']     = 'secure_POST edit_tos';
$config['mod']['custom_pages']['/edit-privacy'] = 'secure_POST edit_privacy';
$config['mod']['custom_pages']['/edit-abuse']   = 'secure_POST edit_abuse';
// Mod-context views of the public pages (with the mod bar + Edit link). Bans
// already have ?/bans. Any logged-in mod may view; editing stays admin-gated.
$config['mod']['custom_pages']['/rules'] = 'view_rules';
$config['mod']['custom_pages']['/news']  = 'view_news';

// Per-board name settings (default anon name + whether the name field shows).
$config['mod']['custom_pages']['/boards'] = 'secure_POST boards';
$config['mod']['custom_pages']['/nameroll']     = 'secure_POST nameroll';  // same permission as board names

// Site killswitch: JSID (permanent, Owner only) and Maintenance (temporary, any
// admin). GET renders the control screen; POST (CSRF-checked) toggles it.
$config['mod']['custom_pages']['/jsid']        = 'secure_POST jsid';
$config['mod']['custom_pages']['/maintenance'] = 'secure_POST temp_jsid';

// Proof-of-work check + Tor/I2P block: Turnstile-style settings pages (Manager+), shown as
// their own dashboard links next to Cloudflare Turnstile. Both default off.
$config['mod']['custom_pages']['/pow-check'] = 'secure_POST pow_settings';
$config['mod']['custom_pages']['/tor-i2p'] = 'secure_POST anon_settings';

// Admin-editable moderation log (edit / delete / add entries, and wipe it whole).
// Surfaced inline on the ?/log page itself; this POST route does the work.
$config['mod']['custom_pages']['/modlog-edit'] = 'secure_POST modlog_edit';

// Manager-editable staff capcode styles (colour / pattern per role capcode).
$config['mod']['custom_pages']['/capcode-styles'] = 'secure_POST capcode_styles';

// Manager-editable IP blocker: listed IPs/CIDRs get a 403 on every page but the mod panel.
$config['mod']['custom_pages']['/ip-block'] = 'secure_POST ip_block';
$config['mod']['custom_pages']['/fp-block'] = 'secure_POST fp_block';

// Cloudflare Turnstile: the Admin (40) turns it on and pastes the keys from the
// dashboard (?/turnstile) - no code change. Stored keys override the env defaults.
$config['mod']['custom_pages']['/turnstile'] = 'secure_POST turnstile';

// APIs & integrations dashboard (?/apis): one place for the Admin to configure the
// external services this board uses - Cloudflare Turnstile (captcha), StopForumSpam and
// proxycheck.io (VPN/proxy). Toggles + keys live in imgboard_settings and override the env
// defaults at load; no code change. Shares the Turnstile permission level.
$config['mod']['custom_pages']['/apis'] = 'secure_POST apis';

// Predefined ban reasons + curated visitor-facing messages, Manager-editable from
// ?/reasons (gated on edit_pages_content, the same permission as edit-rules/news).
$config['mod']['custom_pages']['/reasons'] = 'secure_POST reasons';

// Per-staffer role-guide controls: re-send the guide on demand, or opt out of the
// automatic delivery. Any staffer with a guide (rank in IMGBOARD_ROLE_RANKS).
$config['mod']['custom_pages']['/role-guide'] = 'secure_POST roleguide';

// Drag-to-reorder top bar editor (reorder/hide nav links + boards). The
// dashboard link lives in the Administration section (mod/dashboard.html),
// gated by edit_topbar so it only shows for roles that may use it.
$config['mod']['custom_pages']['/topbar'] = 'secure_POST topbar_edit';

// Overboard in mod mode: ?/o renders the ukko overboard with per-post moderation
// controls (delete/ban/etc.), like a board index mod view. Registered without a trailing
// slash; the ?/o/ form is normalised to ?/o in mod.php so both work (otherwise the
// built-in /(board)/ route would treat "o" as a board and error "Invalid board!").
$config['mod']['custom_pages']['/o'] = 'overboard';

// Schizo: nuclear reset. Deletes every board except /meta/ and fires all mods
// (deletes every mod account except admin). Owner only, exactly like JSID. GET
// renders a typed-confirmation screen; POST (CSRF-checked) performs the reset.
$config['mod']['custom_pages']['/schizo'] = 'secure_POST schizo';

// CattyWipe: per-board wipe. Deletes every thread on a board except stickied
// ones (keeping sticky OPs and their replies). Manager only. GET renders a
// confirm screen; POST (CSRF-checked) performs the wipe.
$config['mod']['custom_pages']['/(\%b)/cattywipe'] = 'secure_POST cattywipe';

// NOTE: the [B&D+]/[B&D++] control labels live in inc/config.php, not here.
// pending.php is require_once'd, so its config lines run only for the first
// (global) config load; loadConfig rebuilds a fresh config per board and
// re-runs inc/config.php but not this file, so per-board configs would miss
// any label defined here (the control would render with empty text).

// Don't jail the mod cookie to a path, so the homepage and rules/news pages
// can detect a logged-in admin (to show the "Edit" link).
$config['cookies']['jail'] = false;

/* ----------------------------------------------------------------------- *
 *  Shared helpers
 * ----------------------------------------------------------------------- */

// Boards the current mod may act on.
function imgboard_mod_boards(): array {
	global $mod;
	$out = [];
	foreach (listBoards() as $b) {
		if ($mod['boards'][0] === '*' || in_array($b['uri'], $mod['boards'])) {
			$out[] = $b;
		}
	}
	return $out;
}

// SQL condition on `board`: only those the current staff member works on.
function imgboard_my_boards_sql(string $column = '`board`'): string {
	global $mod, $pdo;
	if (empty($mod['boards'])) return '0';
	if ($mod['boards'][0] === '*') return '1';
	$mine = array_map([$pdo, 'quote'], array_column(imgboard_mod_boards(), 'uri'));
	return $mine ? "$column IN (" . implode(',', $mine) . ')' : '0';
}

// Every link a post shows, for the staff preview and the "Reject + ban link" action.
function imgboard_post_links(array $post): array {
	$out = [];
	if (preg_match_all('~<a\b(?=[^>]*\brel="nofollow")[^>]*\bhref="([^"]+)"~i', (string)($post['body'] ?? ''), $m)) {
		foreach ($m[1] as $u) { $out[] = html_entity_decode($u, ENT_QUOTES); }
	}
	foreach (imgboard_post_text_parts($post) as $part) {
		$out = array_merge($out, imgboard_detect_links($part));
	}
	if (!empty($post['embed'])) { $out[] = (string)$post['embed']; }
	return array_values(array_unique(array_filter($out)));
}

// Rendered post HTML as the reader sees it.
function imgboard_visible_text(string $html): string {
	return html_entity_decode(strip_tags((string)preg_replace('~<br\s*/?>~i', "\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

// Every visitor-written piece of a post that others get to see: what the link and word
// filters must look at. Works on a post being made and on a posts_* row.
function imgboard_post_text_parts(array $post): array {
	$parts = [
		(string)remove_modifiers((string)($post['body_nomarkup'] ?? '')),
		// As rendered: markup such as ''italics'' splits a link in the source text only.
		imgboard_visible_text((string)($post['body'] ?? '')),
	];
	foreach (['subject', 'name', 'email', 'poll_text'] as $field) {
		$parts[] = (string)($post[$field] ?? '');
	}
	$files = $post['files'] ?? [];
	if (is_string($files)) { $files = json_decode($files, true); }
	foreach (is_array($files) ? $files : [] as $file) {
		$file = (array)$file;
		$parts[] = (string)($file['filename'] ?? '');
	}
	return array_values(array_filter($parts, 'strlen'));
}

// Link Pending Approval: does anything in this post link, or name a site, somewhere else?
function imgboard_post_has_link(array $post): bool {
	if (!empty($post['embed']) || strpos((string)($post['body'] ?? ''), 'rel="nofollow"') !== false) {
		return true;
	}
	foreach (imgboard_post_text_parts($post) as $part) {
		if (imgboard_detect_links($part) !== []) { return true; }
	}
	return false;
}

// Domain endings that count as a link: the IANA list (inc/tlds.txt, refresh it from
// https://data.iana.org/TLD/tlds-alpha-by-domain.txt) plus darknet / alt-root ones.
function imgboard_link_tlds(): array {
	static $set = null;
	if ($set !== null) return $set;
	$list = file(__DIR__ . '/../tlds.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
	if (!$list) { throw new RuntimeException('inc/tlds.txt is missing: links cannot be detected.'); }
	$set = array_fill_keys(['onion', 'i2p', 'eth', 'loki', 'snode', 'bit', 'exit', 'gnu', 'zkey', 'ygg', 'crypto'], true);
	foreach ($list as $tld) {
		$tld = strtolower(trim($tld));
		if ($tld === '' || $tld[0] === '#') continue;
		$set[$tld] = true;
		// Internationalised endings are usually typed in their own script.
		if (strncmp($tld, 'xn--', 4) === 0 && function_exists('idn_to_utf8')
				&& ($native = idn_to_utf8($tld, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46)) !== false) {
			$set[$native] = true;
		}
	}
	return $set;
}

// Undo the usual ways of hiding a link. For scanning copies only, never for display.
function imgboard_deobfuscate(string $s): string {
	for ($i = 0; $i < 3; $i++) {
		$d = html_entity_decode(rawurldecode($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		if ($d === $s) break;
		$s = $d;
	}
	$s = mb_convert_encoding($s, 'UTF-8', 'UTF-8'); // decoding can leave invalid bytes
	$s = mb_convert_kana($s, 'a', 'UTF-8'); // full-width letters, digits and dots
	if (class_exists('Normalizer') && ($n = Normalizer::normalize($s, Normalizer::FORM_KC)) !== false) {
		$s = $n; // every other compatibility look-alike (needs ext-intl)
	}
	// Invisible characters and combining marks wedged inside a domain.
	$s = preg_replace('/[\p{Cf}\p{Mn}\p{Me}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{2800}]+/u', '', $s) ?? $s;
	return preg_replace([
		'/\s*[\[({<]\s*(?:\.|dot|d0t|punkt|punto)\s*[\])}>]\s*/iu',                    // evil[.]com  evil (dot) com
		'/(?<=[a-z0-9])\s+(?:\.|dot|d0t)\s+(?=[a-z])/iu',                              // evil dot com  evil . com
		'/(?<=[a-z0-9])[\x{3002}\x{00B7}\x{2022}\x{2219}\x{22C5}\x{30FB}\x{0589}\x{06D4}](?=[a-z])/iu', // look-alike dots
		'~\bh\s*[tx*_]\s*[tx*_]\s*p\s*(s?)\s*[:;]\s*[/\\\\]\s*[/\\\\]\s*~iu',          // hxxp://  h t t p : / /
	], ['.', '.', '.', 'http$1://'], $s) ?? $s;
}

// Detect link-shaped content: external anchors, scheme:// and magnet links, www.,
// protocol-relative //host, IP addresses, and bare or obfuscated domains. Errs towards
// detecting: a false hit only waits for approval. Pure string work - no DB, no network.
// shortcut: does not follow link shorteners, read text inside images, or catch a domain
// described in words; staff approval and the blocklist remain the backstop.
function imgboard_detect_links(string $text): array {
	$out = [];
	// External anchors in rendered markup (href + rel in either order).
	if (preg_match_all('~<a\b(?=[^>]*\brel="nofollow")[^>]*\bhref="([^"]+)"~i', $text, $m)) {
		foreach ($m[1] as $u) { $out[] = html_entity_decode($u, ENT_QUOTES); }
	}
	$s = imgboard_deobfuscate($text);
	$patterns = [
		'~(?<![a-z0-9+.\-])[a-z][a-z0-9+.\-]{1,20}://[^\s<>"\'\]]+~iu',
		'~\bmagnet:\?[^\s<>"\']+|\btg:\w[^\s<>"\']*|\bdata:(?:text|image|application)/[^\s<>"\']+~iu',
		'~(?<![\p{L}\p{N}])www\.[\p{L}\p{N}\-]+(?:\.[\p{L}\p{N}\-]+)+~iu',
		'~(?<![\p{N}.])(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)(?!\.?\p{N})~u',
	];
	// A scan the regex engine gives up on counts as a link: failing open would let it through.
	$unscannable = '(text too complex to scan)';
	foreach ($patterns as $p) {
		if (($n = preg_match_all($p, $s, $m2)) === false) { $out[] = $unscannable; }
		elseif ($n) { $out = array_merge($out, $m2[0]); }
	}
	// Protocol-relative //host
	if (preg_match_all('~(?<![a-z0-9:/])//((?:[a-z0-9\-_%]+\.)+[a-z0-9\-]+)~iu', $s, $m3)) {
		$out = array_merge($out, $m3[1]);
	}
	// [IPv6]
	if (preg_match_all('~\[([0-9a-f]{0,4}(?::[0-9a-f.]{0,15}){2,7})\]~i', $s, $m4)) {
		foreach ($m4[1] as $ip) { if (filter_var($ip, FILTER_VALIDATE_IP)) { $out[] = $ip; } }
	}
	// Bare domains. Two passes: ASCII (also finds a domain glued to other scripts), then any script.
	$tlds = imgboard_link_tlds();
	$file_like = array_fill_keys(['zip', 'mov', 'md', 'py', 'so', 'rs', 'pm'], true); // count only with a path
	$common = array_fill_keys(['com', 'net', 'org', 'xyz', 'ru', 'cn', 'io', 'gg', 'me', 'ly', 'top', 'onion', 'co', 'info', 'biz'], true);
	foreach (['a-z0-9_\-', '\p{L}\p{N}_\-'] as $chars) {
		// possessive (++): long dotted text must not exhaust the matcher
		$re = '~[' . $chars . ']++(?:\.[' . $chars . ']++)++(?=((?::\d{1,5})?/)?)~iu';
		if (($n = preg_match_all($re, $s, $m5, PREG_SET_ORDER)) === false) { $out[] = $unscannable; }
		if (!$n) continue;
		foreach ($m5 as $mm) {
			$labels = array_map(fn($l) => trim($l, '-_'), explode('.', mb_strtolower($mm[0], 'UTF-8')));
			$last = array_pop($labels);
			$hit = isset($tlds[$last]) && (!isset($file_like[$last]) || !empty($mm[1]));
			// evil.com.jpg: a well-known ending in the middle still names a site.
			foreach (array_slice($labels, 1) as $label) { $hit = $hit || isset($common[$label]); }
			if ($hit) { $out[] = $mm[0]; }
		}
	}
	return array_values(array_unique(array_filter($out)));
}

// Build a pending queue across boards for a given WHERE clause + approve action.
// $kind is 'file' or 'link' and selects the staff preview + reject actions.
function imgboard_pending_queue(string $where, string $approve_action, string $kind): array {
	global $mod, $config;
	$reject_action       = $kind === 'link' ? 'rejectlink'    : 'rejectfile';
	$reject_extra_action = $kind === 'link' ? 'rejectlinkban'  : 'rejectfilehb';
	$pending = [];
	foreach (imgboard_mod_boards() as $b) {
		openBoard($b['uri']);
		$query = query(sprintf("SELECT * FROM ``posts_%s`` WHERE $where ORDER BY `time` DESC", $b['uri']))
			or error(db_error());
		while ($post = $query->fetch(PDO::FETCH_ASSOC)) {
			$post['board'] = $b['uri'];
			// Build the preview with the real file/links shown (not the pending
			// placeholder): staff are reviewing exactly what they will approve.
			$build_row = $post;
			$build_row['approved']      = 1;
			$build_row['approved_link'] = 1;
			$po = $build_row['thread'] ? new Post($build_row, '?/', $mod) : new Thread($build_row, '?/', $mod, false);
			$post['built'] = $po->build(true);
			$post['link'] = $po->link();

			$post['approve_action'] = $approve_action;
			$post['approve_token']  = make_secure_link_token($b['uri'] . '/' . $approve_action . '/' . $post['id']);
			$post['reject_action']  = $reject_action;
			$post['reject_token']   = make_secure_link_token($b['uri'] . '/' . $reject_action . '/' . $post['id']);
			$post['reject_extra_action'] = hasPermission($config['mod']['reject_ban'], $b['uri']) ? $reject_extra_action : null;
			$post['reject_extra_token']  = make_secure_link_token($b['uri'] . '/' . $reject_extra_action . '/' . $post['id']);

			// Staff-only preview of the real content behind the placeholder.
			if ($kind === 'file') {
				$post['previews'] = [];
				$files = @json_decode($post['files']);
				if (is_array($files)) {
					foreach ($files as $f) {
						if (!isset($f->thumb) || $f->thumb === 'file' || (isset($f->file) && $f->file === 'deleted')) {
							continue;
						}
						$post['previews'][] = [
							'thumb' => $config['uri_thumb'] . $f->thumb,
							'src'   => $config['uri_img'] . $f->file,
							'name'  => isset($f->name) ? $f->name : '',
						];
					}
				}
			} else {
				$post['preview_links'] = imgboard_post_links($post);
			}

			// Pass holders' items are flagged and floated to the top (priority review).
			$post['is_pass'] = !empty($post['pass_id']);

			$pending[] = $post;
		}
	}
	// Priority: pass holders first, then newest first within each group.
	usort($pending, function ($a, $b) {
		$pa = empty($a['is_pass']) ? 0 : 1;
		$pb = empty($b['is_pass']) ? 0 : 1;
		if ($pa !== $pb) return $pb - $pa;
		return ((int)($b['time'] ?? 0)) <=> ((int)($a['time'] ?? 0));
	});
	return $pending;
}

// Approve one post by flipping a column, then rebuild.
function imgboard_approve($config, $board, $post, string $column, string $logmsg, string $redirect) {
	if (!openBoard($board))
		error($config['error']['noboard']);
	$post = (int)$post;

	$q = prepare(sprintf("SELECT `thread`, `files` FROM ``posts_%s`` WHERE `id` = :id", $board));
	$q->bindValue(':id', $post, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	$row = $q->fetch(PDO::FETCH_ASSOC);
	if ($row === false)
		error($config['error']['invalidpost']);

	$q = prepare(sprintf("UPDATE ``posts_%s`` SET `$column` = 1 WHERE `id` = :id AND `$column` = 0", $board));
	$q->bindValue(':id', $post, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));

	// Only whoever approved it first renames the files: two at once would lose them.
	if ($column === 'approved' && $q->rowCount() && is_array($files = json_decode((string)$row['files'], true))) {
		$q = prepare(sprintf("UPDATE ``posts_%s`` SET `files` = :files WHERE `id` = :id", $board));
		$q->bindValue(':files', json_encode(imgboard_short_file_names($files, $GLOBALS['board']['dir'])));
		$q->bindValue(':id', $post, PDO::PARAM_INT);
		$q->execute() or error(db_error($q));
	}

	$is_op = empty($row['thread']);
	buildThread($is_op ? $post : $row['thread']);
	buildIndex();
	// Rebuild the catalog (and other themes) too: buildThread/buildIndex only touch the
	// thread page + board index, so without this the catalog kept showing the file-pending
	// ("mpa") placeholder for an OP whose media had just been approved - visible in the
	// thread but stale in the catalog. post-thread always rebuilds the catalog; post honours
	// its update_on_posts setting (mirrors post.php's publish path).
	\Vichan\Functions\Theme\rebuild_themes($is_op ? 'post-thread' : 'post', $board);
	modLog($logmsg, $board);
	header('Location: ' . $redirect, true, $config['redirect_http']);
}

/* ----------------------------------------------------------------------- *
 *  Pending files
 * ----------------------------------------------------------------------- */

function mod_pending_files(Context $ctx) {
	global $mod;
	$config = $ctx->get('config');
	if (!hasPermission($config['mod']['approve_files']))
		error($config['error']['noaccess']);

	echo mod_page('Pending files', 'mod/pending.html', [
		'pending'   => imgboard_pending_queue('`approved` = 0 AND `num_files` > 0', 'approvefile', 'file'),
		'pending_kind' => 'file',
	], $mod);
}

function mod_approve_file(Context $ctx, $board, $post) {
	global $config, $mod;
	if (!hasPermission($config['mod']['approve_files'], $board))
		error($config['error']['noaccess']);
	imgboard_approve($config, $board, $post, 'approved', 'Approved file', '?/pending');
}

/* ----------------------------------------------------------------------- *
 *  Pending links
 * ----------------------------------------------------------------------- */

function mod_pending_links(Context $ctx) {
	global $mod;
	$config = $ctx->get('config');
	if (!hasPermission($config['mod']['approve_links']))
		error($config['error']['noaccess']);

	echo mod_page('Pending links', 'mod/pending.html', [
		'pending'   => imgboard_pending_queue('`approved_link` = 0', 'approvelink', 'link'),
		'pending_kind' => 'link',
	], $mod);
}

function mod_approve_link(Context $ctx, $board, $post) {
	global $config, $mod;
	if (!hasPermission($config['mod']['approve_links'], $board))
		error($config['error']['noaccess']);
	imgboard_approve($config, $board, $post, 'approved_link', 'Approved link', '?/pending');
}

/* ----------------------------------------------------------------------- *
 *  Combined pending queue (/pending) - files + links in one page.
 *  Shows whichever sections the current mod may act on.
 * ----------------------------------------------------------------------- */

function mod_pending_all(Context $ctx) {
	global $mod;
	$config = $ctx->get('config');
	$may_files = hasPermission($config['mod']['approve_files']);
	$may_links = hasPermission($config['mod']['approve_links']);
	$may_posts = hasPermission($config['mod']['ppa_approve'] ?? 10);
	if (!$may_files && !$may_links && !$may_posts)
		error($config['error']['noaccess']);

	$sections = [];
	if ($may_files) {
		$sections[] = [
			'kind'    => 'file',
			'title'   => 'Pending files',
			'anchor'  => 'files',
			'pending' => imgboard_pending_queue('`approved` = 0 AND `num_files` > 0', 'approvefile', 'file'),
		];
	}
	if ($may_links) {
		$sections[] = [
			'kind'    => 'link',
			'title'   => 'Pending links',
			'anchor'  => 'links',
			'pending' => imgboard_pending_queue('`approved_link` = 0', 'approvelink', 'link'),
		];
	}

	// Post Pending approval: whole posts held for approval (if the viewer may act).
	$pending_posts = [];
	$ppa_enabled = false;
	$ppa_board_toggles = [];
	if ($may_posts) {
		imgboard_ppa_table();
		if ($q = query("SELECT `id`,`board`,`thread`,`is_op`,`subject`,`name`,`body_preview`,`num_files`,`ip`,`cookie_id`,`fp_hash`,`time`,`data` FROM ``imgboard_pending_posts`` WHERE " . imgboard_my_boards_sql() . ' ORDER BY `time` ASC')) {
			$pending_posts = $q->fetchAll(PDO::FETCH_ASSOC);
		}
		foreach ($pending_posts as &$pp) {
			$data = json_decode($pp['data'], true);
			unset($pp['data']);
			$pp['held_for'] = (string)($data['held_for'] ?? '');
			$pp['approve_token'] = make_secure_link_token('ppa/approve/' . $pp['id']);
			$pp['reject_token']  = make_secure_link_token('ppa/reject/' . $pp['id']);
		}
		unset($pp);
		$ppa_enabled = imgboard_ppa_enabled();
		foreach (imgboard_mod_boards() as $b) {
			$ppa_board_toggles[] = [
				'uri'   => $b['uri'],
				'on'    => imgboard_ppa_enabled($b['uri']),
				'token' => make_secure_link_token('ppa/toggle/' . $b['uri']),
			];
		}
	}

	echo mod_page('Pending', 'mod/pending.html', [
		'sections'       => $sections,
		'pending_posts'  => $pending_posts,
		'ppa_enabled'    => $ppa_enabled,
		'ppa_board_toggles' => $ppa_board_toggles,
		'ppa_can_toggle' => hasPermission($config['mod']['ppa_toggle'] ?? 30),
	], $mod);
}

// Old /pending-links path now lives under /pending; keep the URL working.
function mod_pending_links_redirect(Context $ctx) {
	global $config;
	header('Location: ' . $config['root'] . '?/pending#pending-links', true, $config['redirect_http']);
}

/* ----------------------------------------------------------------------- *
 *  Overboard in mod mode (?/o/)
 *
 *  Renders the ukko overboard with $mod set so each post gets the usual
 *  per-post moderation controls, exactly like a board index mod view. Any
 *  logged-in mod may view; individual actions are gated by their own perms.
 * ----------------------------------------------------------------------- */
function mod_overboard(Context $ctx) {
	global $mod, $config;
	if (!$mod) {
		error($config['error']['noaccess']);
	}
	// Load the ukko theme class (its own `require 'info.php'` resolves against
	// the theme dir). require_once is a no-op if 'all' already pulled it in.
	require_once $config['dir']['themes'] . '/ukko/theme.php';
	if (!class_exists('ukko')) {
		error('Overboard theme (ukko) is not available.');
	}
	$u = new ukko();
	$u->settings = \Vichan\Functions\Theme\theme_settings('ukko');
	echo $u->build($mod);
}

/* ----------------------------------------------------------------------- *
 *  Delete every post by an IP (used by B&D+ / B&D++ in mod_ban_post).
 *  Mirrors mod_deletebyip's deletion loop, minus the permission check and
 *  redirect (the caller owns those). $boardName is the current board uri.
 * ----------------------------------------------------------------------- */
// Delete posts given as rows of board, id and thread, then rebuild each page they were on once.
function imgboard_remove_posts(array $rows, ?string $reason, bool $banned = false): void {
	global $config, $mod;
	@set_time_limit($config['mod']['rebuild_timelimit']);
	$touched = $gone = [];
	foreach ($rows as $row) {
		openBoard($row['board']);
		deletePost($row['id'], false, false, true, [ 'mod' => $mod['username'] ?? null, 'reason' => $reason, 'banned' => $banned ]);
		$touched[$row['board']] ??= [];
		if ($row['thread']) $touched[$row['board']][$row['thread']] = true;
		else $gone[$row['board']][$row['id']] = true;
	}
	foreach ($touched as $uri => $threads) {
		openBoard($uri);
		foreach (array_keys(array_diff_key($threads, $gone[$uri] ?? [])) as $thread) buildThread($thread);
		buildIndex();
		\Vichan\Functions\Theme\rebuild_themes('post-delete', $uri);
	}
}

function imgboard_delete_posts_by_ip(string $ip, bool $global, string $boardName, $reason = null): void {
	global $config, $board, $mod;

	$boards = $global ? listBoards() : [ [ 'uri' => $boardName ] ];

	$sql = '';
	foreach ($boards as $_b) {
		$sql .= sprintf("SELECT `thread`, `id`, '%s' AS `board` FROM ``posts_%s`` WHERE `ip` = :ip UNION ALL ", $_b['uri'], $_b['uri']);
	}
	$sql = preg_replace('/UNION ALL $/', '', $sql);

	$q = prepare($sql);
	$q->bindValue(':ip', $ip);
	$q->execute() or error(db_error($q));

	imgboard_remove_posts($q->fetchAll(PDO::FETCH_ASSOC), $reason, true);

	if ($global) {
		$board = false;
	}

	$cip = cloak_ip($ip);
	modLog("Banned & deleted all posts by IP address: <a href=\"?/IP/$cip\">$cip</a>");
}

/* ----------------------------------------------------------------------- *
 *  Customisable top bar
 *
 *  The top bar (createBoardlist) is rendered from an ordered catalog of
 *  "items": nav links (home/rules/news/bans/overboard), group-break
 *  separators, each public board, and any future boards. Managers reorder and
 *  hide items on the ?/topbar page; the order + hidden set persist in
 *  imgboard_settings and are honoured on every page build.
 * ----------------------------------------------------------------------- */

// token => [ 'type' => nav|sep|board|future, 'label' => editor label, 'html' => rendered ]
// When $mod is set, the overboard links to its mod view (?/o/) so a logged-in
// mod lands on the overboard with moderation controls.
function imgboard_topbar_catalog(string $root, $mod = false): array {
	global $config;

	// Mod links are absolute to mod.php so they work even when the mod bar is
	// rendered on a page that isn't served by mod.php (e.g. the public homepage,
	// where a bare "?/news" would resolve to "/?/news"). Non-mods get the public
	// pages.
	$modp = $root . $config['file_mod'];   // e.g. /mod.php
	$overboard_href = $mod ? $modp . '?/o/'    : $root . 'o/';
	$rules_href     = $mod ? $modp . '?/rules' : $root . 'rules.php';
	$news_href      = $mod ? $modp . '?/news'  : $root . 'news.php';
	$bans_href      = $mod ? $modp . '?/bans'  : $root . 'bans.html';

	$cat = [];
	$home_href      = $mod ? $modp . '?/' : $root;
	$cat['home']      = ['type' => 'nav', 'label' => 'home',      'html' => '<a href="' . $home_href . '">home</a>'];
	$cat['rules']     = ['type' => 'nav', 'label' => 'rules',     'html' => '<a href="' . $rules_href . '">rules</a>'];
	$cat['news']      = ['type' => 'nav', 'label' => 'news',      'html' => '<a href="' . $news_href . '">news</a>'];
	$cat['bans']      = ['type' => 'nav', 'label' => 'bans',      'html' => '<a href="' . $bans_href . '">bans</a>'];
	$cat['search']    = ['type' => 'nav', 'label' => 'search',    'html' => '<a href="' . $root . 'search.php">search</a>'];
	$cat['overboard'] = ['type' => 'nav', 'label' => 'overboard', 'html' => '<a href="' . $overboard_href . '">overboard</a>'];
	if (function_exists('imgboard_pass_name') && ($config['pass']['enabled'] ?? true)) {
		$label = mb_strtolower(imgboard_pass_name());
		$cat['pass'] = ['type' => 'nav', 'label' => $label, 'html' => '<a href="' . $root . 'pass.php">' . utf8tohtml($label) . '</a>'];
	}
	$cat['sep']       = ['type' => 'sep', 'label' => '- group break -', 'html' => ''];

	foreach (listBoards() as $b) {
		if (function_exists('imgboard_is_staff_board') && imgboard_is_staff_board($b['uri'])) {
			continue;
		}
		// Imgboard: show the vichan /…/ wrapper (board_abbreviation) in the bar, and
		// space-separate boards (see imgboard_topbar_build) so it reads "[ /a/ /b/ ]"
		// like a stock vichan boardlist. The editor chips use the same label so the
		// preview matches the real bar.
		$abbr = sprintf($config['board_abbreviation'], $b['uri']);
		$cat['board:' . $b['uri']] = [
			'type'  => 'board',
			'label' => $abbr,
			// Mods browse boards through mod.php so every page keeps the mod controls.
			'html'  => '<a href="' . ($mod ? $modp . '?/' . $b['uri'] . '/' . $config['file_index'] : $root . $b['uri'] . '/') . '">' . $abbr . '</a>',
		];
	}
	if (!empty($config['future_boards'])) {
		foreach ($config['future_boards'] as $fb) {
			$fabbr = sprintf($config['board_abbreviation'], $fb);
			$cat['future:' . $fb] = [
				'type'  => 'future',
				'label' => $fabbr . ' (soon)',
				'html'  => '<span class="future-board unimportant" title="coming soon">' . $fabbr . '</span>',
			];
		}
	}
	return $cat;
}

// The saved order, reconciled with the live catalog: saved tokens first (valid
// ones only), then any catalog tokens not yet placed (so new boards appear).
function imgboard_topbar_order(array $valid): array {
	$saved = function_exists('imgboard_setting_get') ? imgboard_setting_get('topbar_order', '') : '';
	$order = json_decode($saved, true);
	if (!is_array($order)) {
		// Never configured: use the catalog's natural order, which already has
		// one group break sitting between the nav links and the boards.
		return $valid;
	}
	$final = [];
	foreach ($order as $t) {
		if (!is_string($t)) continue;
		if ($t === 'sep') { $final[] = 'sep'; continue; }   // group breaks may repeat
		if (in_array($t, $valid, true) && !in_array($t, $final, true)) {
			$final[] = $t;
		}
	}
	// A layout saved before the pass link existed gets it with the nav links, not after the boards.
	$after = array_search('overboard', $final, true);
	if ($after !== false && in_array('pass', $valid, true) && !in_array('pass', $final, true)) {
		array_splice($final, $after + 1, 0, 'pass');
	}
	// Append any catalog item the saved order didn't mention (e.g. a new board),
	// but never auto-insert a group break the admin didn't place.
	foreach ($valid as $t) {
		if ($t === 'sep') continue;
		if (!in_array($t, $final, true)) {
			$final[] = $t;
		}
	}
	return $final;
}

function imgboard_topbar_hidden(): array {
	$saved = function_exists('imgboard_setting_get') ? imgboard_setting_get('topbar_hidden', '') : '';
	$h = json_decode($saved, true);
	return is_array($h) ? array_values(array_filter($h, 'is_string')) : [];
}

// Render the nav+boards portion of the top bar as one or more bracketed groups.
// A 'sep' item starts a new bracket; hidden items are skipped.
function imgboard_topbar_build(string $root, $mod = false): string {
	$cat    = imgboard_topbar_catalog($root, $mod);
	$order  = imgboard_topbar_order(array_keys($cat));
	$hidden = imgboard_topbar_hidden();

	$groups = [[]];
	foreach ($order as $tok) {
		if (!isset($cat[$tok]) || in_array($tok, $hidden, true)) {
			continue;
		}
		if ($cat[$tok]['type'] === 'sep') {
			$groups[] = [];
			continue;
		}
		$groups[count($groups) - 1][] = $cat[$tok];
	}

	$out = [];
	foreach ($groups as $g) {
		if (!$g) {
			continue;
		}
		$html = array_map(function ($it) { return $it['html']; }, $g);
		// Nav groups read "[ home / rules / news ]"; board groups read
		// "[ /a/ /b/ /c/ ]" (space-separated /…/ tags), matching a stock vichan bar.
		$is_boards = in_array($g[0]['type'], ['board', 'future'], true);
		$out[] = '[ ' . implode($is_boards ? ' ' : ' / ', $html) . ' ]';
	}
	return implode(' ', $out);
}

// Full static rebuild so a reordered bar takes effect on every already-built
// page (the bar is baked into indexes, threads and themed pages).
function imgboard_topbar_rebuild_all(): void {
	global $config, $board;
	@set_time_limit(0);

	Vichan\Functions\Theme\rebuild_themes('all');
	foreach (listBoards() as $b) {
		openBoard($b['uri']);
		$config['try_smarter'] = false;
		buildIndex();
		$q = query(sprintf("SELECT `id` FROM ``posts_%s`` WHERE `thread` IS NULL", $b['uri'])) or error(db_error());
		while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
			openBoard($b['uri']);
			buildThread($row['id']);
		}
	}
}

function mod_topbar_edit(Context $ctx) {
	global $mod, $config;
	if (!hasPermission($config['mod']['edit_topbar'])) {
		error($config['error']['noaccess']);
	}

	$cat   = imgboard_topbar_catalog($config['root']);
	$valid = array_keys($cat);

	if (isset($_POST['order'])) {
		$order = json_decode($_POST['order'], true);
		if (!is_array($order)) {
			$order = [];
		}
		// Keep only known tokens, de-duplicated, in the submitted order - except
		// group breaks ('sep'), which may appear as many times as the admin wants.
		$clean = [];
		foreach ($order as $t) {
			if (!is_string($t)) continue;
			if ($t === 'sep') { $clean[] = 'sep'; continue; }
			if (in_array($t, $valid, true) && !in_array($t, $clean, true)) {
				$clean[] = $t;
			}
		}
		$hidden = json_decode($_POST['hidden'] ?? '[]', true);
		if (!is_array($hidden)) {
			$hidden = [];
		}
		$clean_hidden = [];
		foreach ($hidden as $t) {
			if (is_string($t) && in_array($t, $valid, true) && !in_array($t, $clean_hidden, true)) {
				$clean_hidden[] = $t;
			}
		}

		// An empty layout only ever comes from a broken/blocked editor script; never
		// save it, or the whole bar would be wiped.
		if (!$clean) {
			header('Location: ' . $config['root'] . '?/topbar', true, $config['redirect_http']);
			return;
		}
		imgboard_setting_set('topbar_order',  json_encode($clean));
		imgboard_setting_set('topbar_hidden', json_encode($clean_hidden));
		modLog('Edited the top bar layout');
		imgboard_topbar_rebuild_all();

		header('Location: ' . $config['root'] . '?/topbar&saved=1', true, $config['redirect_http']);
		return;
	}

	// GET: list items in current order, flagging hidden ones.
	$order  = imgboard_topbar_order($valid);
	$hidden = imgboard_topbar_hidden();
	$items  = [];
	foreach ($order as $tok) {
		$items[] = [
			'token'  => $tok,
			'label'  => $cat[$tok]['label'],
			'type'   => $cat[$tok]['type'],
			'html'   => $cat[$tok]['html'],
			'hidden' => in_array($tok, $hidden, true),
		];
	}

	// Static preview of the mod-only group (staff boards + dashboard + pending),
	// which createBoardlist appends to every mod's bar but which isn't part of
	// the reorderable catalog. Shown read-only so the editor preview matches the
	// full bar a mod actually sees.
	$parts = [];
	foreach (listBoards() as $b) {
		if (function_exists('imgboard_is_staff_board') && imgboard_is_staff_board($b['uri'])) {
			$parts[] = $b['uri'];
		}
	}
	$pf = function_exists('imgboard_pending_count') ? imgboard_pending_count('files') : 0;
	$pl = function_exists('imgboard_pending_count') ? imgboard_pending_count('links') : 0;
	$parts[] = 'dashboard';
	$parts[] = 'pending (' . ($pf + $pl + imgboard_ppa_count()) . ')';
	$mod_preview = '[ ' . implode(' / ', $parts) . ' ]';

	echo mod_page('Edit top bar', 'mod/topbar.html', [
		'items'       => $items,
		'preview'     => strip_tags(imgboard_topbar_build($config['root'], false)),
		'mod_preview' => $mod_preview,
		'saved'       => isset($_GET['saved']),
		'token'       => make_secure_link_token('topbar'),
	], $mod);
}

/* ----------------------------------------------------------------------- *
 *  Rejecting pending files / links
 *
 *  Reject deletes the offending post. The "+ hashban" / "+ ban link" variants
 *  also record the file hash(es) / link(s) so the same content is refused on
 *  future posts (enforced in post.php).
 * ----------------------------------------------------------------------- */

// Banned file hashes (md5), checked against uploads in post.php.
function imgboard_filehash_table(): string {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``banned_file_hashes`` (
		`hash` varchar(32) CHARACTER SET ascii NOT NULL,
		`added_by` varchar(30) DEFAULT NULL,
		`time` int(11) NOT NULL,
		PRIMARY KEY (`hash`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());
	return 'banned_file_hashes';
}

function imgboard_filehash_ban(array $hashes, ?string $by): void {
	imgboard_filehash_table();
	foreach (array_unique(array_filter($hashes)) as $h) {
		$q = prepare("REPLACE INTO ``banned_file_hashes`` (`hash`, `added_by`, `time`) VALUES (:h, :u, :t)");
		$q->bindValue(':h', $h);
		$q->bindValue(':u', $by);
		$q->bindValue(':t', time(), PDO::PARAM_INT);
		$q->execute() or error(db_error($q));
	}
	cache::delete('imgboard_filehash_bans');
}

function imgboard_filehash_banned_list(): array {
	global $config;
	$key = 'imgboard_filehash_bans';
	if ($config['cache']['enabled'] && ($v = cache::get($key)) !== false) {
		return $v;
	}
	imgboard_filehash_table();
	$rows = query("SELECT `hash` FROM ``banned_file_hashes``") or error(db_error());
	$out = [];
	while ($r = $rows->fetch(PDO::FETCH_ASSOC)) {
		$out[] = $r['hash'];
	}
	if ($config['cache']['enabled']) {
		cache::set($key, $out);
	}
	return $out;
}

// Every banned file hash with its metadata, newest first (for the Hash Blocker UI).
function imgboard_filehash_all(): array {
	imgboard_filehash_table();
	$rows = query("SELECT `hash`, `added_by`, `time` FROM ``banned_file_hashes`` ORDER BY `time` DESC") or error(db_error());
	return $rows->fetchAll(PDO::FETCH_ASSOC);
}

// Replace the whole banned-hash set with $hashes (one md5 each). Survivors keep their
// `added_by`/`time`; new ones are stamped; removed ones are dropped. Non-md5 lines ignored.
function imgboard_filehash_set(array $hashes, ?string $by): void {
	imgboard_filehash_table();
	$want = [];
	foreach ($hashes as $h) {
		$h = strtolower(trim((string)$h));
		if (preg_match('/^[a-f0-9]{32}$/', $h)) $want[$h] = true;
	}
	$existing = [];
	$rows = query("SELECT `hash` FROM ``banned_file_hashes``");
	foreach ($rows ? $rows->fetchAll(PDO::FETCH_ASSOC) : [] as $r) $existing[$r['hash']] = true;
	foreach (array_keys($existing) as $h) {
		if (!isset($want[$h])) {
			$d = prepare("DELETE FROM ``banned_file_hashes`` WHERE `hash` = :h");
			$d->bindValue(':h', $h);
			$d->execute() or error(db_error($d));
		}
	}
	foreach (array_keys($want) as $h) {
		if (!isset($existing[$h])) {
			$i = prepare("INSERT IGNORE INTO ``banned_file_hashes`` (`hash`, `added_by`, `time`) VALUES (:h, :u, :t)");
			$i->bindValue(':h', $h);
			$i->bindValue(':u', $by);
			$i->bindValue(':t', time(), PDO::PARAM_INT);
			$i->execute() or error(db_error($i));
		}
	}
	cache::delete('imgboard_filehash_bans');
}

// Called from post.php: true if any of these file hashes is banned.
function imgboard_filehash_is_banned(array $hashes): bool {
	$banned = imgboard_filehash_banned_list();
	if (!$banned) {
		return false;
	}
	foreach ($hashes as $h) {
		if ($h && in_array($h, $banned, true)) {
			return true;
		}
	}
	return false;
}

// Add a value to a blocklist (reused by Reject + ban link).
function imgboard_blocklist_add(string $type, string $value, ?string $by, string $status = 'active'): void {
	$value = mb_substr(trim($value), 0, 255);
	if ($value === '') {
		return;
	}
	$table = imgboard_blocklist_table($type);
	$q = prepare("INSERT INTO ``$table`` (`value`, `status`, `added_by`, `time`) VALUES (:v, :s, :u, :t)");
	$q->bindValue(':v', $value);
	$q->bindValue(':s', $status);
	$q->bindValue(':u', $by);
	$q->bindValue(':t', time(), PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	cache_delete_blocklist($type);
}

function imgboard_reject(string $board, $post, bool $hashban, bool $banlinks, bool $is_link, string $redirect = '?/pending') {
	global $config, $mod;
	// Reject needs the same authority as approving that kind.
	$perm = $is_link || $banlinks
		? $config['mod']['approve_links'] : $config['mod']['approve_files'];
	if (!hasPermission($perm, $board) || (($hashban || $banlinks) && !hasPermission($config['mod']['reject_ban'], $board)))
		error($config['error']['noaccess']);
	if (!openBoard($board))
		error($config['error']['noboard']);
	$post = (int)$post;

	$q = prepare(sprintf("SELECT * FROM ``posts_%s`` WHERE `id` = :id", $board));
	$q->bindValue(':id', $post, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	$row = $q->fetch(PDO::FETCH_ASSOC);
	if ($row === false)
		error($config['error']['invalidpost']);
	// Rejecting deletes the post, so it must really be waiting in that queue; otherwise
	// a Mediator could delete any post here, which only a proposal may do.
	if ($is_link ? (int)$row['approved_link'] !== 0 : ((int)$row['approved'] !== 0 || (int)$row['num_files'] < 1))
		error($config['error']['invalidpost']);

	if ($hashban) {
		$hashes = [];
		if (!empty($row['filehash'])) {
			$hashes[] = $row['filehash'];
		}
		$files = @json_decode($row['files']);
		if (is_array($files)) {
			foreach ($files as $f) {
				if (isset($f->hash)) {
					$hashes[] = $f->hash;
				}
			}
		}
		imgboard_filehash_ban($hashes, $mod['username']);
	}
	if ($banlinks) {
		foreach (imgboard_post_links($row) as $url) {
			imgboard_blocklist_add('links', $url, $mod['username']);
		}
	}

	// One clean action label, used for both the archive reason and the mod log.
	$is_link = $is_link || $banlinks;
	$label = $is_link
		? ($banlinks ? 'Rejected + Banned link' : 'Rejected link')
		: ($hashban  ? 'Rejected + Hashbanned file' : 'Rejected file');

	// Archive the post so it stays visible in the Deleted posts section for review, then
	// delete it: the archive keeps the text/metadata but NOT the media (deletePost stores
	// file paths as "deleted" placeholders and shreds the real files, which may be illegal).
	deletePost($post, true, true, true, array(
		'mod'    => isset($mod['username']) ? $mod['username'] : null,
		'reason' => $label,
		'banned' => $hashban || $banlinks,
	)); // rebuilds the thread/index

	// deletePost only rebuilds the thread + index; rebuild the catalog/themes too so a
	// rejected OP file drops out of the catalog instead of lingering as a stale thumbnail.
	\Vichan\Functions\Theme\rebuild_themes('post-delete', $board);
	modLog($label, $board);
	header('Location: ' . $redirect, true, $config['redirect_http']);
}

function mod_reject_file(Context $ctx, $board, $post)         { imgboard_reject($board, $post, false, false, false, '?/pending'); }
function mod_reject_file_hashban(Context $ctx, $board, $post) { imgboard_reject($board, $post, true,  false, false, '?/pending'); }
function mod_reject_link(Context $ctx, $board, $post)         { imgboard_reject($board, $post, false, false, true,  '?/pending'); }
function mod_reject_link_ban(Context $ctx, $board, $post)     { imgboard_reject($board, $post, false, true,  true,  '?/pending'); }

/* ----------------------------------------------------------------------- *
 *  Mediator moderation-by-proposal  (vote-to-delete / vote-to-ban)
 *
 *  A Mediator cannot delete or ban directly. Instead they file a *request*
 *  (a "vote") that lands in the /mod-requests queue, where a Janitor or higher
 *  approves or denies it. Approving executes the action - delete the post, or
 *  ban the poster's IP (the ban is attributed to the approver). Requests live
 *  in the mod_action_requests table.
 * ----------------------------------------------------------------------- */

function imgboard_modreq_table(): string {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``mod_action_requests`` (
		`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
		`board` varchar(58) NOT NULL,
		`post_id` int(11) unsigned NOT NULL,
		`action` enum('delete','ban') NOT NULL,
		`reason` text,
		`duration` varchar(64) DEFAULT NULL,
		`requested_by` varchar(30) DEFAULT NULL,
		`time` int(11) NOT NULL,
		`status` enum('pending','approved','denied') NOT NULL DEFAULT 'pending',
		`handled_by` varchar(30) DEFAULT NULL,
		`handled_time` int(11) DEFAULT NULL,
		PRIMARY KEY (`id`),
		KEY `status` (`status`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());
	return 'mod_action_requests';
}

// Open proposals count (dashboard badge). 0 for roles that can't approve.
function imgboard_modreq_count(): int {
	global $mod, $config;
	if (!$mod || !hasPermission($config['mod']['approve_mod_requests'] ?? 10)) {
		return 0;
	}
	imgboard_modreq_table();
	$q = query("SELECT COUNT(*) AS c FROM ``mod_action_requests`` WHERE `status` = 'pending' AND " . imgboard_my_boards_sql());
	$r = $q ? $q->fetch(PDO::FETCH_ASSOC) : false;
	return $r ? (int)$r['c'] : 0;
}

// Fetch one post row (or null) for a board; opens the board as a side effect.
function imgboard_modreq_fetch_post(string $board, int $post): ?array {
	if (!openBoard($board)) {
		return null;
	}
	$q = prepare(sprintf("SELECT * FROM ``posts_%s`` WHERE `id` = :id", $board));
	$q->bindValue(':id', $post, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	$row = $q->fetch(PDO::FETCH_ASSOC);
	return $row === false ? null : $row;
}

// Shared GET(form) / POST(file request) handler for a proposal.
function imgboard_vote(Context $ctx, string $board, $post, string $action) {
	global $mod;
	$config = $ctx->get('config');
	$perm = $action === 'ban' ? $config['mod']['vote_ban'] : $config['mod']['vote_delete'];
	if (!hasPermission($perm, $board)) {
		error($config['error']['noaccess']);
	}

	$post = (int)$post;
	$row = imgboard_modreq_fetch_post($board, $post);
	if ($row === null) {
		error($config['error']['invalidpost']);
	}

	if (isset($_POST['reason'])) {
		imgboard_modreq_table();
		// One open request per (board, post, action, requester) - ignore repeats.
		$dup = prepare("SELECT `id` FROM ``mod_action_requests`` WHERE `board` = :b AND `post_id` = :p AND `action` = :a AND `requested_by` = :u AND `status` = 'pending'");
		$dup->bindValue(':b', $board);
		$dup->bindValue(':p', $post, PDO::PARAM_INT);
		$dup->bindValue(':a', $action);
		$dup->bindValue(':u', $mod['username']);
		$dup->execute() or error(db_error($dup));
		if (!$dup->fetch()) {
			$ins = prepare("INSERT INTO ``mod_action_requests`` (`board`, `post_id`, `action`, `reason`, `duration`, `requested_by`, `time`, `status`) VALUES (:b, :p, :a, :r, :d, :u, :t, 'pending')");
			$ins->bindValue(':b', $board);
			$ins->bindValue(':p', $post, PDO::PARAM_INT);
			$ins->bindValue(':a', $action);
			$ins->bindValue(':r', trim((string)$_POST['reason']));
			$ins->bindValue(':d', $action === 'ban' ? trim((string)($_POST['duration'] ?? '')) : null);
			$ins->bindValue(':u', $mod['username']);
			$ins->bindValue(':t', time(), PDO::PARAM_INT);
			$ins->execute() or error(db_error($ins));
			modLog(($action === 'ban' ? 'Proposed a ban for' : 'Proposed deletion of') . " post #{$post}", $board);
			if (function_exists('imgboard_notify_item')) { imgboard_notify_item('mod request', '/mod.php?/mod-requests', $config['mod']['approve_mod_requests'], $board); }
		}
		header('Location: ?/' . sprintf($config['board_path'], $board) . $config['file_index'], true, $config['redirect_http']);
		return;
	}

	// GET: the proposal form.
	echo mod_page($action === 'ban' ? 'Propose ban' : 'Propose deletion', 'mod/modreq_form.html', [
		'action'  => $action,
		'board'   => $board,
		'post_id' => $post,
		'snippet' => mb_substr(trim(strip_tags((string)($row['body_nomarkup'] ?? ''))), 0, 300),
		'token'   => make_secure_link_token($board . '/' . ($action === 'ban' ? 'voteban' : 'votedelete') . '/' . $post),
	], $mod);
}

function mod_votedelete(Context $ctx, $board, $post) { imgboard_vote($ctx, $board, $post, 'delete'); }
function mod_voteban(Context $ctx, $board, $post)    { imgboard_vote($ctx, $board, $post, 'ban'); }

// Quick "note on this poster" from a post's controls. The IP is resolved and used
// only server-side: roles without show_ip must never receive it, not even in a URL.
function mod_noteip(Context $ctx, $board, $post) {
	global $config, $mod;
	if (!hasPermission($config['mod']['create_notes'], $board)) {
		error($config['error']['noaccess']);
	}
	$row = imgboard_modreq_fetch_post($board, (int)$post);
	if ($row === null || !isset($row['ip'])) {
		error($config['error']['invalidpost']);
	}
	if (isset($_POST['note'])) {
		$note = escape_markup_modifiers($_POST['note']);
		markup($note);
		$q = prepare('INSERT INTO ``ip_notes`` VALUES (NULL, :ip, :mod, :time, :body)');
		$q->bindValue(':ip', $row['ip']);
		$q->bindValue(':mod', $mod['id']);
		$q->bindValue(':time', time(), PDO::PARAM_INT);
		$q->bindValue(':body', $note);
		$q->execute() or error(db_error($q));
		modLog('Added a note on the poster of post #' . (int)$post, $board);
		header('Location: ?/' . sprintf($config['board_path'], $board) . $config['file_index'], true, $config['redirect_http']);
		return;
	}
	echo mod_page('Note on poster', 'mod/note_form.html', [
		'board'   => $board,
		'post_id' => (int)$post,
		'token'   => make_secure_link_token($board . '/noteip/' . (int)$post),
	], $mod);
}

function mod_modreq_queue(Context $ctx) {
	global $mod;
	$config = $ctx->get('config');
	if (!hasPermission($config['mod']['approve_mod_requests'])) {
		error($config['error']['noaccess']);
	}
	imgboard_modreq_table();

	$rows = query("SELECT * FROM ``mod_action_requests`` WHERE `status` = 'pending' AND " . imgboard_my_boards_sql() . ' ORDER BY `time` ASC') or error(db_error());
	$requests = [];
	foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
		$post = imgboard_modreq_fetch_post($r['board'], (int)$r['post_id']);
		if ($post !== null) {
			$post['board'] = $r['board'];
			$po = $post['thread'] ? new Post($post, '?/', $mod) : new Thread($post, '?/', $mod, false);
			$r['built'] = $po->build(true);
		} else {
			$r['built'] = '<em>(post no longer exists)</em>';
		}
		$r['missing']       = ($post === null);
		$r['approve_token'] = make_secure_link_token('mod-requests/approve/' . $r['id']);
		$r['deny_token']    = make_secure_link_token('mod-requests/deny/' . $r['id']);
		$requests[] = $r;
	}

	echo mod_page('Mod requests', 'mod/modreq_queue.html', [ 'requests' => $requests ], $mod);
}

function imgboard_modreq_load(int $id): ?array {
	imgboard_modreq_table();
	$q = prepare("SELECT * FROM ``mod_action_requests`` WHERE `id` = :id");
	$q->bindValue(':id', $id, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	$r = $q->fetch(PDO::FETCH_ASSOC);
	return $r === false ? null : $r;
}

function imgboard_modreq_close(int $id, string $status): void {
	global $mod;
	$q = prepare("UPDATE ``mod_action_requests`` SET `status` = :s, `handled_by` = :h, `handled_time` = :t WHERE `id` = :id");
	$q->bindValue(':s', $status);
	$q->bindValue(':h', $mod['username']);
	$q->bindValue(':t', time(), PDO::PARAM_INT);
	$q->bindValue(':id', $id, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
}

function mod_modreq_approve(Context $ctx, $id) {
	global $mod;
	$config = $ctx->get('config');
	if (!hasPermission($config['mod']['approve_mod_requests'])) {
		error($config['error']['noaccess']);
	}
	$id = (int)$id;
	$req = imgboard_modreq_load($id);
	if ($req === null || $req['status'] !== 'pending') {
		error('No such open request.');
	}
	// Per-board authority (honours per-board mod assignments).
	if (!hasPermission($config['mod']['approve_mod_requests'], $req['board'])) {
		error($config['error']['noaccess']);
	}

	$post = imgboard_modreq_fetch_post($req['board'], (int)$req['post_id']);

	if ($req['action'] === 'delete') {
		if ($post !== null) {
			deletePost((int)$req['post_id'], true, true, true, [
				'mod'    => $mod['username'],
				'reason' => trim("Proposed by {$req['requested_by']}: {$req['reason']}", ': '),
			]);
			buildIndex();
			Vichan\Functions\Theme\rebuild_themes('post-delete', $req['board']);
			modLog("Approved deletion of post #{$req['post_id']} (proposed by {$req['requested_by']})", $req['board']);
		}
	} else { // ban
		if ($post === null)
			error('That post no longer exists, so there is nobody to ban. Deny the request to clear it.');
		if (isset($post['ip'])) {
			$length = ($req['duration'] !== null && $req['duration'] !== '') ? $req['duration'] : false;
			// Site-wide only if the approver is assigned every board.
			$scope = hasPermission($config['mod']['ban'], '*') ? false : $req['board'];
			Bans::new_ban($post['ip'], $req['reason'], $length, $scope, false,
				$config['ban_show_post'] ? $post : false, $post);
			modLog("Approved " . ($scope ? 'board' : 'site-wide') . " ban of post #{$req['post_id']} (proposed by {$req['requested_by']})", $req['board']);
		}
	}

	imgboard_modreq_close($id, 'approved');
	header('Location: ?/' . imgboard_mod_ext('mod-requests'), true, $config['redirect_http']);
}

function mod_modreq_deny(Context $ctx, $id) {
	global $config;
	if (!hasPermission($config['mod']['approve_mod_requests'])) {
		error($config['error']['noaccess']);
	}
	$id = (int)$id;
	$req = imgboard_modreq_load($id);
	if ($req === null || $req['status'] !== 'pending') {
		error('No such open request.');
	}
	if (!hasPermission($config['mod']['approve_mod_requests'], $req['board'])) {
		error($config['error']['noaccess']);
	}
	imgboard_modreq_close($id, 'denied');
	modLog("Denied a {$req['action']} proposal for post #{$req['post_id']} (proposed by {$req['requested_by']})", $req['board']);
	header('Location: ?/' . imgboard_mod_ext('mod-requests'), true, $config['redirect_http']);
}

/* ----------------------------------------------------------------------- *
 *  Blocked words / Blocked links
 * ----------------------------------------------------------------------- */

// Map the URL token to a table name and ensure the table exists.
function imgboard_blocklist_table(string $type): string {
	$table = $type === 'words' ? 'blocked_words' : 'blocked_links';
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``$table`` (
		`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
		`value` varchar(255) NOT NULL,
		`status` enum('active','suggested') NOT NULL DEFAULT 'active',
		`added_by` varchar(30) DEFAULT NULL,
		`time` int(11) NOT NULL,
		PRIMARY KEY (`id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());
	return $table;
}

// Count of pending suggestions awaiting a moderator's approve/dismiss. Shown as
// a badge next to the Blocked words/links links on the dashboard.
function imgboard_blocklist_suggested_count(string $type): int {
	$table = imgboard_blocklist_table($type);
	$q = query("SELECT COUNT(*) AS c FROM ``$table`` WHERE `status` = 'suggested'");
	$r = $q ? $q->fetch(PDO::FETCH_ASSOC) : null;
	return $r ? (int)$r['c'] : 0;
}

// Active values for enforcement (cached). Used by post.php too.
function imgboard_blocklist_active(string $type): array {
	$table = imgboard_blocklist_table($type);
	$rows = query("SELECT `value` FROM ``$table`` WHERE `status` = 'active'") or error(db_error());
	$out = [];
	while ($r = $rows->fetch(PDO::FETCH_ASSOC)) {
		$out[] = $r['value'];
	}
	return $out;
}

function mod_blocklist(Context $ctx, $type) {
	global $mod;
	$config = $ctx->get('config');
	$type = ($type === 'links') ? 'links' : 'words';
	$table = imgboard_blocklist_table($type);

	$can_edit    = hasPermission($config['mod']['edit_blocklists']);
	$can_suggest = hasPermission($config['mod']['suggest_blocklists']);
	if (!$can_edit && !$can_suggest)
		error($config['error']['noaccess']);

	// Bulk edit: the whole active list arrives as one entry per line from the
	// code box. Replace the active set wholesale; leave suggestions untouched.
	if ($can_edit && isset($_POST['content'])) {
		$seen = [];
		$values = [];
		foreach (preg_split('/\r\n|\r|\n/', $_POST['content']) as $line) {
			$v = trim($line);
			if ($v === '') continue;
			// Checked before the old list is cleared, or a failed save would lose it.
			if (mb_strlen($v) > 255) error('Nothing was saved. This line is longer than 255 characters: ' . htmlspecialchars(mb_substr($v, 0, 60)) . '...');
			$k = mb_strtolower($v);
			if (isset($seen[$k])) continue;   // de-dupe, case-insensitively
			$seen[$k] = true;
			$values[] = $v;
		}
		query("DELETE FROM ``$table`` WHERE `status` = 'active'") or error(db_error());
		if ($values) {
			$ins = prepare("INSERT INTO ``$table`` (`value`, `status`, `added_by`, `time`) VALUES (:v, 'active', :u, :t)");
			foreach ($values as $v) {
				$ins->bindValue(':v', $v);
				$ins->bindValue(':u', $mod['username']);
				$ins->bindValue(':t', time(), PDO::PARAM_INT);
				$ins->execute() or error(db_error($ins));
			}
		}
		modLog("Edited the blocked " . $type . " list (" . count($values) . " entries)");
		cache_delete_blocklist($type);
		header('Location: ?/Blocks#' . $type, true, $config['redirect_http']);
		return;
	}

	// Suggest a single value (roles that may suggest but not edit the list).
	if (!$can_edit && $can_suggest && isset($_POST['value']) && $_POST['value'] !== '') {
		$q = prepare("INSERT INTO ``$table`` (`value`, `status`, `added_by`, `time`) VALUES (:v, 'suggested', :u, :t)");
		$q->bindValue(':v', mb_substr((string)$_POST['value'], 0, 255));
		$q->bindValue(':u', $mod['username']);
		$q->bindValue(':t', time(), PDO::PARAM_INT);
		$q->execute() or error(db_error($q));
		modLog("Suggested a blocked " . rtrim($type, 's') . ": " . utf8tohtml((string)$_POST['value']));
		cache_delete_blocklist($type);
		header('Location: ?/Blocks#' . $type, true, $config['redirect_http']);
		return;
	}

	// The editor now lives on the unified ?/Blocks page; the forms still post here.
	header('Location: ?/Blocks#' . ($type === 'links' ? 'links' : 'words'), true, $config['redirect_http']);
}

// Args for one blocklist section (words or links), shared by ?/Blocks.
function imgboard_blocklist_view_args(string $type): array {
	global $config;
	$type  = ($type === 'links') ? 'links' : 'words';
	$table = imgboard_blocklist_table($type);
	$can_edit    = hasPermission($config['mod']['edit_blocklists']);
	$can_suggest = hasPermission($config['mod']['suggest_blocklists']);

	$arows = query("SELECT `value` FROM ``$table`` WHERE `status` = 'active' ORDER BY `id` ASC") or error(db_error());
	$active_text = implode("\n", array_map(fn($r) => $r['value'], $arows->fetchAll(PDO::FETCH_ASSOC)));

	$srows = query("SELECT * FROM ``$table`` WHERE `status` = 'suggested' ORDER BY `id` DESC") or error(db_error());
	$suggested = $srows->fetchAll(PDO::FETCH_ASSOC);
	foreach ($suggested as &$it) {
		$it['approve_token'] = make_secure_link_token("blocked-$type/approve/" . $it['id']);
		$it['delete_token']  = make_secure_link_token("blocked-$type/delete/" . $it['id']);
	}
	unset($it);

	return [
		'type'        => $type,
		'active_text' => $active_text,
		'suggested'   => $suggested,
		'can_edit'    => $can_edit,
		'can_suggest' => $can_suggest,
		'token'       => make_secure_link_token("blocked-$type"),
	];
}

function mod_blocklist_approve(Context $ctx, $type, $id) {
	global $config;
	$type = ($type === 'links') ? 'links' : 'words';
	if (!hasPermission($config['mod']['edit_blocklists']))
		error($config['error']['noaccess']);
	$table = imgboard_blocklist_table($type);
	$q = prepare("UPDATE ``$table`` SET `status` = 'active' WHERE `id` = :id");
	$q->bindValue(':id', (int)$id, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	modLog("Approved a suggested blocked " . rtrim($type, 's') . " (#" . (int)$id . ")");
	cache_delete_blocklist($type);
	header('Location: ?/Blocks#' . $type, true, $config['redirect_http']);
}

function mod_blocklist_delete(Context $ctx, $type, $id) {
	global $config;
	$type = ($type === 'links') ? 'links' : 'words';
	if (!hasPermission($config['mod']['edit_blocklists']))
		error($config['error']['noaccess']);
	$table = imgboard_blocklist_table($type);
	$q = prepare("DELETE FROM ``$table`` WHERE `id` = :id");
	$q->bindValue(':id', (int)$id, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	modLog("Deleted a blocked " . rtrim($type, 's') . " (#" . (int)$id . ")");
	cache_delete_blocklist($type);
	header('Location: ?/Blocks#' . $type, true, $config['redirect_http']);
}

/* ----------------------------------------------------------------------- *
 *  Schema upgrade (admin): add any columns this build expects that older
 *  boards are missing. Idempotent and safe to run repeatedly. Visit
 *  ?/upgrade-db as an admin after deploying a build that adds post columns.
 * ----------------------------------------------------------------------- */

function mod_upgrade_db(Context $ctx) {
	global $mod, $config;
	if (!hasPermission($config['mod']['upgrade_db'] ?? 30))
		error($config['error']['noaccess']);

	// Columns this build expects on every posts_<board> table.
	// unhashed_password/unhashed_tripcode (1.7.6+) sit mid-row in posts.sql, so they are
	// added with an explicit AFTER to keep the positional post INSERT aligned.
	$required = [
		'unhashed_password' => "varchar(64) DEFAULT NULL AFTER `password`",
		'unhashed_tripcode' => "varchar(64) DEFAULT NULL AFTER `unhashed_password`",
		'approved'       => "tinyint(1) NOT NULL DEFAULT 1",
		'approved_link'  => "tinyint(1) NOT NULL DEFAULT 1",
		'cookie_id'      => "varchar(64) CHARACTER SET ascii DEFAULT NULL",
		'hwid'           => "varchar(64) CHARACTER SET ascii DEFAULT NULL",
		'is_vpn'         => "tinyint(1) NOT NULL DEFAULT 0",
		'show_poster_id' => "tinyint(1) NOT NULL DEFAULT 0",
		'mod_id'         => "int(11) DEFAULT NULL",
		// Appended last to match posts.sql order (positional post INSERT).
		'fp_hash'        => "varchar(32) CHARACTER SET ascii DEFAULT NULL",
		'pass_id'        => "int(10) unsigned DEFAULT NULL",
	];
	$db = $config['db']['database'];
	$report = [];

	// Browser-fingerprint store (DTEG (js/dteg/) -> fp.php).
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_fp`` (
		`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
		`fp_hash` varchar(32) CHARACTER SET ascii NOT NULL,
		`stable_hash` varchar(32) CHARACTER SET ascii NOT NULL,
		`cookie_id` varchar(64) CHARACTER SET ascii NOT NULL DEFAULT '',
		`hwid` varchar(64) CHARACTER SET ascii DEFAULT NULL,
		`ip` varchar(45) CHARACTER SET ascii DEFAULT NULL,
		`trust` tinyint(3) unsigned DEFAULT NULL,
		`lies` text,
		`components` mediumtext,
		`user_agent` varchar(512) DEFAULT NULL,
		`first_seen` int(11) NOT NULL,
		`last_seen` int(11) NOT NULL,
		`hits` int(11) NOT NULL DEFAULT 1,
		PRIMARY KEY (`id`),
		UNIQUE KEY `sighting` (`stable_hash`,`cookie_id`,`ip`),
		KEY `k_fp` (`fp_hash`),
		KEY `k_stable` (`stable_hash`),
		KEY `k_cookie` (`cookie_id`),
		KEY `k_hwid` (`hwid`),
		KEY `k_ip` (`ip`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());

	foreach (listBoards() as $b) {
		$table = 'posts_' . $b['uri'];
		$q = prepare("SELECT `COLUMN_NAME` FROM information_schema.columns WHERE table_schema = :db AND table_name = :t");
		$q->bindValue(':db', $db);
		$q->bindValue(':t', $table);
		$q->execute() or error(db_error($q));
		$have = array_map(fn($r) => $r['COLUMN_NAME'], $q->fetchAll(PDO::FETCH_ASSOC));

		$added = [];
		foreach ($required as $col => $def) {
			if (!in_array($col, $have, true)) {
				query(sprintf("ALTER TABLE ``%s`` ADD COLUMN ``%s`` %s", $table, $col, $def)) or error(db_error());
				$added[] = $col;
			}
		}
		$report[] = '/' . $b['uri'] . '/ : ' . ($added ? 'added ' . implode(', ', $added) : 'already up to date');
	}

	// Activate the Public Banlist theme (generates /bans.html) if not already on.
	$q = query("SELECT 1 FROM ``theme_settings`` WHERE `theme` = 'public_banlist' AND `name` IS NULL AND `value` IS NULL");
	if ($q && !$q->fetch()) {
		query("INSERT INTO ``theme_settings`` (`theme`, `name`, `value`) VALUES
			('public_banlist', NULL, NULL),
			('public_banlist', 'file_json', 'bans.json'),
			('public_banlist', 'file_bans', 'bans.html')") or error(db_error());
		cache::delete('themes');
		$report[] = 'Public Banlist theme: activated (rebuild to generate bans.html)';
	} else {
		$report[] = 'Public Banlist theme: already active';
	}

	// Seed the editable page content if empty.
	if (imgboard_setting_get('rules', '') === '') { imgboard_setting_set('rules', IMGBOARD_DEFAULT_RULES); $report[] = 'Rules page: seeded default'; }
	if (imgboard_setting_get('news', '') === '')  { imgboard_setting_set('news', IMGBOARD_DEFAULT_NEWS);  $report[] = 'News page: seeded default'; }

	if ($report) {
		modLog('Ran schema/setup upgrade');
	}

	echo mod_page('Upgrade database', 'mod/upgrade_db.html', [ 'report' => $report ], $mod);
}

/* ----------------------------------------------------------------------- *
 *  Site settings store (rules / news page content), admin-editable.
 * ----------------------------------------------------------------------- */

// The settings store itself (imgboard_setting_get / _set) is in inc/settings.php.

// The numbered rules from rules.php, for the ban / propose-ban rule picker:
// [ ['n' => 1, 'text' => '...'], ... ] from the top-level ordered list of the
// (admin-editable) rules HTML. Cached per request.
// shortcut: top-level <ol> only; nested sub-points fold into their parent's text.
function imgboard_rules_list(int $max = 200): array {
	static $cache = [];
	if (isset($cache[$max])) return $cache[$max];
	$html = imgboard_setting_get('rules', IMGBOARD_DEFAULT_RULES);
	$out = [];
	if (trim($html) !== '') {
		$d = new DOMDocument();
		libxml_use_internal_errors(true);
		$d->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
		libxml_clear_errors();
		$ol = $d->getElementsByTagName('ol')->item(0);
		if ($ol) {
			$n = 0;
			foreach ($ol->childNodes as $li) {
				if (strtolower($li->nodeName) !== 'li') continue;
				// Keep nested sub-points apart once the tags are gone.
				foreach ($li->getElementsByTagName('li') as $i => $sub) {
					$sub->insertBefore($d->createTextNode($i ? '; ' : ' '), $sub->firstChild);
				}
				$text = trim(preg_replace([ '/\s+/u', '/\.? ?; /' ], [ ' ', '; ' ], $li->textContent));
				if ($text === '') continue;
				$out[] = ['n' => ++$n, 'text' => mb_substr($text, 0, $max)];
			}
		}
	}
	return $cache[$max] = $out;
}

// Default page content (shown until an admin edits it).
const IMGBOARD_DEFAULT_RULES = <<<'HTML'
<ol>
	<li>You must be 18 years or older to use this site.</li>
	<li>You will not upload, post, request, or link to content that puts the site at risk, including but not limited to:
		<ul><li>Child abuse</li><li>Animal crush</li><li>Credible threats of violence</li></ul></li>
	<li>You will not post the following types of content intended to harm other users or their browsing experiences:
		<ul><li>IP grabbers</li><li>Malware</li><li>Text formatting abuse that slows down browsers</li></ul></li>
	<li>You will not upload pornographic content.
		<ul><li>Goatse and cado are exceptions to this rule.</li></ul></li>
	<li>Evading bans or other moderation actions is not tolerated and will result in further action.</li>
	<li>Unsolicited advertising is not welcome.</li>
	<li>Posts irrelevant to the board will be deleted.</li>
	<li>Do not attempt to make yourself identifiable across the board unless the name field is present.</li>
	<li>Bots and automated posting scripts are prohibited.</li>
	<li>Pedophilia, zoophilia, and entomophilia are not permitted.</li>
</ol>
HTML;

const IMGBOARD_DEFAULT_NEWS = '<p>No news to show.</p>';

// Footer pages. These are the starting texts; the owner edits them from the page itself
// ([ Edit this page ], Manager+). They describe what the site actually does today - update
// them if the site changes (what is collected, who it is shared with).
// NOTE: this is protective boilerplate, NOT legal advice. Before you launch, set a real
// [jurisdiction] in the Governing law clause, replace example.com, and have a lawyer review
// it for your country and host - liability waivers are not enforceable everywhere.
const IMGBOARD_DEFAULT_TOS = <<<'HTML'
<p class="unimportant">Last updated: November 2026</p>
<p>By accessing or using example.com (including its Tor and I2P mirrors) you agree to these Terms and to the <a href="/rules.php">Rules</a>, which are incorporated by reference. If you do not agree, do not use the site.</p>
<h4>Eligibility</h4>
<p>You must be at least 18 years old and old enough to form a binding contract where you live. By using the site you represent and warrant that you meet this requirement.</p>
<h4>Your content</h4>
<ul>
	<li>You are solely responsible for everything you post or upload and for any consequence of it. Do not post anything you do not have the right to post.</li>
	<li>You keep ownership of your content. By posting it you grant the operator a non-exclusive, royalty-free, worldwide licence to store, display, copy, adapt and distribute it as needed to run the site.</li>
	<li>Posts are public. Anything you post may be seen, copied and quoted by anyone, and may remain visible or cached elsewhere after it is removed here.</li>
</ul>
<h4>User content and no endorsement</h4>
<p>The site hosts content submitted by its users. The operator does not create, endorse, verify, monitor or adopt user content, and is not responsible or liable for it. Any views expressed are those of the user who posted them, not the operator. You access and rely on any content at your own risk.</p>
<h4>Illegal content</h4>
<p>Child sexual abuse material (CSAM), and any other content that is illegal, is forbidden with no exceptions. It is removed, the poster is banned, and it is reported to the authorities (for CSAM, the NCMEC CyberTipline) along with the information we hold about the poster.</p>
<h4>Moderation</h4>
<ul>
	<li>Staff may remove any content and ban any user at any time, with or without a reason or notice. Evading a ban is itself a violation.</li>
	<li>Posts made through the Tor and I2P mirrors are held for staff approval before they appear.</li>
	<li>Moderation is provided on a best-effort basis. We do not promise to review, remove or retain any particular content, and not acting on something is not a waiver of any right.</li>
</ul>
<h4>No warranty</h4>
<p>The site is provided "as is" and "as available", without warranties of any kind, express or implied, including merchantability, fitness for a particular purpose, availability, accuracy or non-infringement, to the maximum extent permitted by law. It may be slow, change, go offline or lose data at any time, and we do not guarantee that any content will be kept. We are not responsible for user content or for links to other sites.</p>
<h4>Limitation of liability</h4>
<p>To the maximum extent permitted by law, the operator, its staff and its providers are not liable for any indirect, incidental, special, consequential or punitive damages, or for any loss of data, profits, goodwill or content, arising from or relating to your use of the site or any content on it, whether based in contract, tort or any other theory, even if advised of the possibility. Where liability cannot lawfully be excluded, it is limited to the smallest amount the law permits.</p>
<h4>Assumption of risk and indemnification</h4>
<p>You use the site at your own risk. You agree to indemnify and hold harmless the operator and its staff from any claim, demand, loss or expense (including reasonable legal fees) arising from your content, your use of the site, or your breach of these Terms, the Rules, or any law or third-party right.</p>
<h4>Governing law and severability</h4>
<p>These Terms are governed by the laws of [jurisdiction], without regard to conflict-of-laws rules, and any dispute is subject to the exclusive jurisdiction of its courts. If any part of these Terms is held unenforceable, the rest stays in effect.</p>
<h4>Changes and contact</h4>
<p>We may change these Terms at any time; continued use means you accept the new version. To report content or reach staff, see <a href="/abuse.php">Report Abuse</a>. How we handle information is described in the <a href="/privacy.php">Privacy Policy</a>.</p>
HTML;

const IMGBOARD_DEFAULT_PRIVACY = <<<'HTML'
<p class="unimportant">Last updated: December 2026</p>
<p>This describes what example.com collects and who can see it. You do not need an account to post. A pass is an optional account you can apply for.</p>
<h4>What is collected</h4>
<ul>
	<li><b>What you post:</b> the text, name, files, file names and file hashes you submit, and the deletion password you choose.</li>
	<li><b>Your IP address,</b> stored with each post and used to moderate and stop abuse.</li>
	<li><b>Cookies:</b> a random ID that is stamped on your posts, a short-lived captcha cookie, and on the Tor and I2P mirrors a random cookie that stands in for an IP address. Staff use a login cookie.</li>
	<li><b>Device information:</b> the technical headers your browser sends (such as its name, language and the page you came from), recorded when you post and when scripts report back. When scripts are enabled we also collect a detailed browser and device fingerprint: screen, graphics, fonts, audio, time zone, hardware, battery, network type, permission states, traces that browser extensions leave in the page, timing of typing and mouse movement (never what you type). This is collected when you load pages, whether or not you post, and used to identify visitors who break the rules.</li>
	<li><b>Pass accounts:</b> if you apply for one, the username you choose, your password (stored only as a hash), the reason you give, your email address if you add one, the IP address you applied from and the one you last logged in from, and when you applied and logged in. Logging in sets a cookie. IP addresses of failed logins are recorded to limit password guessing. Applications and accounts are kept until staff delete them.</li>
	<li><b>Surveys and polls:</b> if you answer one, your answers, the time, your IP address and a random cookie id. The address and cookie id stop the same person from answering twice. Only staff can see them. All of it is deleted with the survey.</li>
</ul>
<h4>Who can see it</h4>
<p>Only staff. What a staff member can see depends on their rank: lower ranks see only scrambled identifiers; higher ranks see IP addresses and fingerprint details. Your IP address and device details are not shown to other users.</p>
<h4>Other services</h4>
<ul>
	<li>The site is served through <b>Cloudflare</b>, which handles your connection and sees your IP address. New threads may require a Cloudflare Turnstile challenge. Country flags are taken from Cloudflare.</li>
	<li>IP addresses of people who post may be checked against a VPN and proxy detection service (proxycheck.io).</li>
	<li>IP addresses of visitors may be checked against lists of addresses reported for spam or abuse (StopForumSpam, AbuseIPDB). A listed address can be blocked.</li>
	<li>Requests that look like an attack are kept for up to 90 days, and requests that fail or are refused for up to 14 days, with the IP address, browser and visitor cookies that sent them.</li>
	<li>The Tor and I2P mirrors do not see your real IP address; each visitor is given a stand-in address derived from a cookie.</li>
</ul>
<h4>Keeping and sharing</h4>
<ul>
	<li>Posts and the information above are kept, including a history of earlier visits, for moderation and abuse prevention. There is no fixed deletion schedule.</li>
	<li>We do not sell this information. We may share it with law enforcement or others when the law requires it, or to deal with illegal content such as CSAM.</li>
</ul>
<h4>Your choices</h4>
<p>You can delete your own posts with the deletion password you set, and avoid cookies and scripts by blocking them in your browser (some features will stop working). To ask about information that relates to you, see <a href="/abuse.php">Report Abuse</a> for how to contact staff. You must be 18 or older to use the site.</p>
HTML;

const IMGBOARD_DEFAULT_ABUSE = <<<'HTML'
<p>Use this page to report content or behaviour that breaks the <a href="/rules.php">Rules</a> or the law.</p>
<h4>Report a post</h4>
<p>The fastest way is on the post itself: tick the box next to the post, then click <b>Report</b> at the bottom of the page and say what is wrong. Staff review every report. Reports about illegal content are handled first.</p>
<h4>Illegal content (including child sexual abuse material)</h4>
<ul>
	<li>Report it immediately with the Report button. Do not download, copy or share it.</li>
	<li>We remove it, ban the poster, keep the evidence and report it to the authorities.</li>
	<li>You can also report CSAM straight to the <a href="https://report.cybertip.org/" rel="noreferrer">NCMEC CyberTipline</a> (report.cybertip.org), or to your local police.</li>
</ul>
<!-- TODO: replace contact@example.com (below and in the Contact staff section) with your own contact info. -->
<h4>Copyright and takedown requests</h4>
<p>If you own content that was posted without permission, email <a href="mailto:contact@example.com">contact@example.com</a> with: what the work is, the link to each post, how we can reach you, and a statement that you are the owner or authorised to act for them.</p>
<h4>Contact staff</h4>
<p>For takedown requests and any other abuse report, email <a href="mailto:contact@example.com">contact@example.com</a>. Include the link to each post you are reporting and what is wrong with it. The Report button on a post is still the fastest way to flag something for review.</p>
<p>For legal reasons, site/hosting inquiries and other general inquiries, email <a href="mailto:contact@example.com">contact@example.com</a>.</p>
HTML;

// The text each footer/content page starts with, until an admin edits it.
const IMGBOARD_PAGE_DEFAULTS = [
	'rules'   => IMGBOARD_DEFAULT_RULES,
	'news'    => IMGBOARD_DEFAULT_NEWS,
	'tos'     => IMGBOARD_DEFAULT_TOS,
	'privacy' => IMGBOARD_DEFAULT_PRIVACY,
	'abuse'   => IMGBOARD_DEFAULT_ABUSE,
];

function imgboard_edit_page_content(Context $ctx, string $key, string $title, string $view) {
	global $mod, $config;
	if (!hasPermission($config['mod']['edit_pages_content']))
		error($config['error']['noaccess']);

	if (isset($_POST['content'])) {
		imgboard_setting_set($key, $_POST['content']);
		modLog("Edited the {$key} page");
		header('Location: ' . $config['root'] . $view, true, $config['redirect_http']);
		return;
	}

	$default = IMGBOARD_PAGE_DEFAULTS[$key] ?? '';
	echo mod_page('Edit ' . $title, 'mod/edit_page.html', [
		'key'        => $key,
		'page_title' => $title,
		// printed inside a <textarea>: unescaped, "</textarea><script>" would run
		'content'    => htmlspecialchars(imgboard_setting_get($key, $default), ENT_QUOTES, 'UTF-8'),
		'token'      => make_secure_link_token('edit-' . $key),
		'view'       => $config['root'] . $view,
	], $mod);
}

function mod_edit_rules(Context $ctx) { imgboard_edit_page_content($ctx, 'rules', 'Rules', 'rules.php'); }
function mod_edit_tos(Context $ctx)     { imgboard_edit_page_content($ctx, 'tos', 'Terms of Service', 'tos.php'); }
function mod_edit_privacy(Context $ctx) { imgboard_edit_page_content($ctx, 'privacy', 'Privacy Policy', 'privacy.php'); }
function mod_edit_abuse(Context $ctx)   { imgboard_edit_page_content($ctx, 'abuse', 'Report Abuse', 'abuse.php'); }

// Mod-context views of the public pages: ?/rules and ?/news render the page
// with the mod bar and (for admins) the Edit link, so staff can read them and
// jump to editing without leaving mod.php. Bans already live at ?/bans.
function mod_view_rules(Context $ctx) { imgboard_render_content_page('rules', 'Rules', IMGBOARD_DEFAULT_RULES, true); }
function mod_view_news(Context $ctx)  { imgboard_render_news_page(true); }


// Public News page. News is managed through vichan's NATIVE news system
// (?/edit_news, the ``news`` table), so this renders those entries and points
// the Edit link there - not at the custom settings store.
function imgboard_render_news_page(bool $as_mod = false) {
	global $config, $mod;

	if ($as_mod) {
		// Called from the mod ?/news route: $mod is already set by mod.php, so
		// show the mod bar and keep the mod context.
		$show_mod = $mod;
	} else {
		$ctx = Vichan\build_context($config);
		$mod = false;
		if (imgboard_has_staff_cookie()) {
			check_login($ctx, false);
		}
		$show_mod = false;
	}
	$is_admin = $mod && $mod['type'] >= ($config['mod']['news'] ?? 20);

	$entries = [];
	if ($q = query("SELECT * FROM ``news`` ORDER BY `id` DESC LIMIT 50")) {
		$entries = $q->fetchAll(PDO::FETCH_ASSOC);
		foreach ($entries as &$e) { $e['body'] = imgboard_sanitize_html((string)$e['body']); }
		unset($e);
	}

	echo Element('page.html', [
		'config'              => $config,
		'mod'                 => $show_mod,
		'hide_dashboard_link' => true,
		'title'               => 'News',
		'seo_path'            => $as_mod ? '' : 'news.php',
		'subtitle'            => '',
		'boardlist'           => createBoardlist($as_mod),
		'body'                => Element('imgboard_news_page.html', [
			'config'   => $config,
			'entries'  => $entries,
			'is_admin' => $is_admin,
			'edit_url' => $config['root'] . $config['file_mod'] . '?/edit_news',
		]),
	]);
}

// Render a public content page (rules / news) with the site chrome, plus an
// Edit link when an admin is viewing. Called from the rules.php / news.php
// front controllers.
function imgboard_render_content_page(string $key, string $title, string $default, bool $as_mod = false) {
	global $config, $mod;

	if ($as_mod) {
		// Called from the mod ?/rules route: $mod is already set by mod.php, so
		// show the mod bar and keep the mod context.
		$show_mod = $mod;
	} else {
		$ctx = Vichan\build_context($config);
		$mod = false;
		// Soft login check so we can show the Edit link to admins (needs jail=false).
		if (imgboard_has_staff_cookie()) {
			check_login($ctx, false);
		}
		$show_mod = false;
	}
	$is_admin = $mod && $mod['type'] >= $config['mod']['edit_pages_content'];

	echo Element('page.html', [
		'config'              => $config,
		'mod'                 => $show_mod,
		'hide_dashboard_link' => true,
		'title'               => $title,
		'seo_path'            => $as_mod ? '' : $key . '.php',
		'subtitle'            => '',
		'boardlist'           => createBoardlist($as_mod),
		'body'                => Element('imgboard_content_page.html', [
			'config'   => $config,
			'heading'  => $title,
			'content'  => imgboard_sanitize_html(imgboard_setting_get($key, $default)),
			'is_admin' => $is_admin,
			'edit_url' => $config['root'] . $config['file_mod'] . '?/edit-' . $key,
		]),
	]);
}

/* ----------------------------------------------------------------------- *
 *  Pending counts (dashboard badges + top bar)
 * ----------------------------------------------------------------------- */

// Live count of pending files/links across the current mod's boards. Exposed
// to templates as the Twig function imgboard_pending_count() (see inc/template.php)
// and called directly from createBoardlist() for the mod top bar.
function imgboard_pending_count(string $type): int {
	global $mod;
	if (!$mod) return 0;
	$where = $type === 'links'
		? '`approved_link` = 0'
		: '`approved` = 0 AND `num_files` > 0';
	$total = 0;
	foreach (imgboard_mod_boards() as $b) {
		$q = query(sprintf("SELECT COUNT(*) AS c FROM ``posts_%s`` WHERE $where", $b['uri']));
		if ($q && ($r = $q->fetch(PDO::FETCH_ASSOC))) {
			$total += (int)$r['c'];
		}
	}
	return $total;
}

/* ----------------------------------------------------------------------- *
 *  Per-board name settings
 *
 *  Boards show the name field by default (inc/config.php). An admin can, per board,
 *  hide the name field (forced anon) and/or set a custom default (anonymous) name
 *  from the ?/boards page. Settings are stored in imgboard_settings:
 *    board_<uri>_name_field : '1' = show the name field, '0' = forced anon
 *    board_<uri>_anon_name  : custom default name (blank = use the global one)
 * ----------------------------------------------------------------------- */

// Called from inc/instance-config.php on every (uncached) loadConfig, so it
// sees $board when a board is open; the result is cached per board URI.
function imgboard_apply_board_overrides(): void {
	global $board, $config;
	if (!isset($board['uri'])) {
		return;
	}
	try {
		$uri = $board['uri'];
		$name_field = imgboard_setting_get('board_' . $uri . '_name_field', '');
		if ($name_field !== '') {
			$config['field_disable_name'] = ($name_field !== '1');
		}
		$anon = imgboard_setting_get('board_' . $uri . '_anon_name', '');
		if ($anon !== '') {
			$config['anonymous'] = $anon;
		}
		$cflags = imgboard_setting_get('board_' . $uri . '_country_flags', '');
		if ($cflags !== '') {
			$config['country_flags'] = ($cflags === '1');
		}
		$pids = imgboard_setting_get('board_' . $uri . '_poster_ids', '');
		if ($pids !== '') {
			$config['poster_ids'] = ($pids === '1');
		}
		$opts = imgboard_setting_get('board_' . $uri . '_thread_opts', '');
		if ($opts !== '') {
			// 'trips' (per-thread tripcode opt-in) is retired: tripcodes come from the name
			// field now, so any stored 'trips' is dropped and such boards stay anonymous.
			$config['thread_opts'] = array_values(array_filter(explode(',', $opts), fn($o) => $o !== 'trips'));
		}
		// Board-wide permanent Staff IDs (SIDs): same ID for a poster across every
		// thread on the board. Enabling SIDs implies showing the ID.
		$sids = imgboard_setting_get('board_' . $uri . '_sids', '');
		if ($sids === '1') {
			$config['imgboard_sids'] = true;
			$config['poster_ids']  = true;
		} elseif (function_exists('imgboard_is_pass_board') && imgboard_is_pass_board($uri)) {
			$config['imgboard_sids'] = true;
			$config['imgboard_pass_ids'] = true;
			$config['poster_ids'] = true;
		}
	} catch (\Throwable $e) {
		// DB not ready during an early config load - keep the global defaults.
	}
}

// True if a board is staff-only (hidden from the public, staff-only posting).
function imgboard_is_staff_board(string $uri): bool {
	global $config;
	return in_array($uri, $config['imgboard_staff_boards'] ?? [], true);
}

// Boards a given viewer may see: everyone sees normal boards; only logged-in
// staff see staff-only boards.
function imgboard_visible_boards($mod): array {
	$out = [];
	foreach (listBoards() as $b) {
		if (imgboard_is_staff_board($b['uri']) && !$mod) {
			continue;
		}
		$out[] = $b;
	}
	return $out;
}

/* ----------------------------------------------------------------------- *
 *  Site killswitch (JSID / Maintenance)
 *
 *  State lives in imgboard_settings; a flag file in the web root lets nginx gate
 *  public pages (see docker/nginx/vichan.conf + killswitch.php). mod.php and
 *  post.php stay reachable so staff keep operating through the mod panel.
 *    - jsid : permanent-style shutdown, only Owner can toggle or operate.
 *    - temp : temporary shutdown, any Manager can toggle; any staff can operate.
 * ----------------------------------------------------------------------- */

// Path to the flag file nginx checks. The web root is this process's cwd
// (bootstrap chdir's to it); fall back to /var/www.
function imgboard_killswitch_flag(): string {
	global $config;
	// root_file is false by default, so use ?: (not ??) to fall back to the cwd,
	// which is the web root (/var/www) during a request.
	$root = ($config['root_file'] ?? false) ?: (getcwd() ?: '/var/www');
	return rtrim($root, '/') . '/killswitch.flag';
}

// While this file exists nginx runs the Anubis proof-of-work check.
function imgboard_pow_flag(): string {
	return dirname(imgboard_killswitch_flag()) . '/anubis-on.flag';
}

function imgboard_pow_on(): bool {
	return file_exists(imgboard_pow_flag());
}

// Tell nginx the difficulty: one pow-level-N.flag in the web root, or none for 5, its default.
function imgboard_pow_level_write(int $level): void {
	$dir = dirname(imgboard_pow_flag());
	if ($level !== 5 && $level >= 1 && $level <= 6 && !@touch("$dir/pow-level-$level.flag")) {
		error_log('proof-of-work difficulty not saved: cannot write to the web root');
		return;
	}
	foreach (range(1, 6) as $n) {
		if ($n !== $level) @unlink("$dir/pow-level-$n.flag");
	}
}

// The flood guard (docker/nginx/guard.sh) makes flood.flag during a flood. While flood-off.flag
// exists it does nothing.
function imgboard_flood_on(): bool {
	return file_exists(dirname(imgboard_pow_flag()) . '/flood.flag');
}

function imgboard_flood_guard_off_flag(): string {
	return dirname(imgboard_pow_flag()) . '/flood-off.flag';
}

// Tell staff once per flood. Called wherever the alert count is shown.
function imgboard_flood_alert(): void {
	if (!imgboard_flood_on()) return;
	if (imgboard_fp_alert('flood', ['detail' => 'The site is being flooded, so every visitor now gets the proof-of-work check and the public search is closed. Both end by themselves ten minutes after it calms down.'], 3600)) {
		imgboard_push_send('Flood', 'The proof-of-work check turned itself on.', '/mod.php?/pow-check', $GLOBALS['config']['mod']['pow_check']);
	}
}

// Proof-of-work settings page (Turnstile-style on/off). The flag file is the source of truth
// (nginx reads it). Shown as its own dashboard link next to Cloudflare Turnstile.
function mod_pow_settings(Context $ctx) {
	global $mod, $config;
	if (!hasPermission($config['mod']['pow_check']))
		error($config['error']['noaccess']);

	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		$want = !empty($_POST['enabled']);
		$flag = imgboard_pow_flag();
		if ($want !== file_exists($flag)) {
			if ($want) {
				// Anubis only returns visitors to listed hosts; arming it on an unlisted host
				// would lock everyone (staff included) out behind an unsolvable challenge.
				$hosts = array_map('trim', explode(',', strtolower(getenv('VICHAN_ANUBIS_DOMAINS') ?: '')));
				if (!in_array(strtolower($_SERVER['HTTP_HOST'] ?? ''), $hosts, true)) {
					error('Add ' . utf8tohtml($_SERVER['HTTP_HOST'] ?? '') . ' to VICHAN_ANUBIS_DOMAINS in .env, run "docker compose up -d", then try again.');
				}
				if (!@touch($flag)) error('Could not turn the proof-of-work check on.');
			} elseif (!@unlink($flag)) {
				error('Could not turn the proof-of-work check off.');
			}
			modLog($want ? 'Turned the proof-of-work check on' : 'Turned the proof-of-work check off');
		}
		$guard = !empty($_POST['guard']);
		$off = imgboard_flood_guard_off_flag();
		if ($guard === file_exists($off)) {
			if (!($guard ? @unlink($off) : @touch($off))) error('Could not change the flood guard.');
			modLog($guard ? 'Turned the flood guard on' : 'Turned the flood guard off');
		}
		header('Location: ?/' . imgboard_mod_ext('pow-check'), true, $config['redirect_http']);
		return;
	}

	echo mod_page('Proof-of-work check', 'mod/pow_check.html', [
		'enabled' => imgboard_pow_on(),
		'flood'   => imgboard_flood_on(),
		'guard'   => !file_exists(imgboard_flood_guard_off_flag()),
		'level'   => (int)$config['pow_level'],
		'token'   => make_secure_link_token('pow-check'),
	], $mod);
}

// While this flag exists, nginx lets Tor / I2P exit connections through (lifts the edge block).
function imgboard_anon_allow_flag(): string {
	return dirname(imgboard_killswitch_flag()) . '/anon-allow.flag';
}

// Master switch for the darknet block: drives the PHP block (inc/instance-config.php reads it)
// and, with the flag above, the nginx edge block. Off by default, like the PoW; until staff use
// the switch, a site's own config decides.
function imgboard_anon_block_on(): bool {
	global $config;
	$stored = imgboard_setting_get('anon_block_enabled', '');
	return $stored !== '' ? $stored === '1' : !empty($config['imgboard_block_tor']) || !empty($config['imgboard_block_i2p']);
}

// Darknet block settings page (Turnstile-style on/off). Stored setting drives the PHP block;
// the anon-allow.flag drives the nginx edge. Shown as its own dashboard link.
function mod_anon_settings(Context $ctx) {
	global $mod, $config;
	if (!hasPermission($config['mod']['edit_protection']))
		error($config['error']['noaccess']);

	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		if (isset($_POST['update'])) {
			imgboard_darknet_update();
			modLog('Updated the darknet address lists');
			header('Location: ?/' . imgboard_mod_ext('tor-i2p'), true, $config['redirect_http']);
			return;
		}
		$want = !empty($_POST['enabled']);
		if ($want !== imgboard_anon_block_on()) {
			imgboard_setting_set('anon_block_enabled', $want ? '1' : '0');
			$allow = imgboard_anon_allow_flag();
			// Block ON -> remove the allow flag (nginx blocks); OFF -> create it (nginx lets in).
			if ($want) { @unlink($allow); } else { @touch($allow); }
			modLog($want ? 'Turned the darknet block on' : 'Turned the darknet block off');
			// The lists are kept fresh every night. The first time there is nothing yet.
			if ($want && !array_sum(array_column(imgboard_darknet_meta(), 'count'))) imgboard_darknet_update();
			else imgboard_darknet_flags();
		}
		header('Location: ?/' . imgboard_mod_ext('tor-i2p'), true, $config['redirect_http']);
		return;
	}

	echo mod_page('Darknet block', 'mod/tor_i2p.html', [
		'enabled' => imgboard_anon_block_on(),
		'lists'   => imgboard_darknet_meta(),
		'links'   => !empty($config['imgboard_block_darknet_links']),
		'token'   => make_secure_link_token('tor-i2p'),
	], $mod);
}

function imgboard_killswitch_mode(): string {
	$m = imgboard_setting_get('killswitch', 'none');
	return in_array($m, [ 'jsid', 'temp' ], true) ? $m : 'none';
}

function imgboard_killswitch_since(): int {
	return (int) imgboard_setting_get('killswitch_since', '0');
}

// Write or remove the flag file to match the stored mode.
function imgboard_killswitch_sync(): void {
	$flag = imgboard_killswitch_flag();
	$mode = imgboard_killswitch_mode();
	if ($mode !== 'none') {
		@file_put_contents($flag, $mode);
	} else {
		@unlink($flag);
	}
}

function imgboard_killswitch_set(string $mode, ?string $by): void {
	if (!in_array($mode, [ 'none', 'jsid', 'temp' ], true)) {
		$mode = 'none';
	}
	imgboard_setting_set('killswitch', $mode);
	if ($mode !== 'none') {
		imgboard_setting_set('killswitch_since', (string) time());
		imgboard_setting_set('killswitch_by', (string) $by);
	}
	imgboard_killswitch_sync();
}

// Render the control screen for a killswitch kind ('jsid' or 'temp').
function imgboard_killswitch_page(string $kind, $token) {
	global $mod, $config;
	echo mod_page($kind === 'jsid' ? 'JSID' : 'Maintenance', 'mod/killswitch.html', [
		'kind'  => $kind,
		'mode'  => imgboard_killswitch_mode(),
		'since' => imgboard_killswitch_since(),
		'by'    => imgboard_setting_get('killswitch_by', ''),
		'token' => $token,
	], $mod);
}

function mod_jsid(Context $ctx) {
	global $mod, $config;
	// JSID is the owner's alone: only Admin (the single top role, 40).
	if (!$mod || (int)($mod['real_type'] ?? $mod['type'] ?? 0) !== 40) {
		error($config['error']['noaccess']);
	}
	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		$new = imgboard_killswitch_mode() === 'jsid' ? 'none' : 'jsid';
		imgboard_killswitch_set($new, $mod['username']);
		modLog($new === 'jsid' ? 'Activated JSID (site down)' : 'Deactivated JSID (site restored)');
		header('Location: ?/' . imgboard_mod_ext('jsid'), true, $config['redirect_http']);
		return;
	}
	imgboard_killswitch_page('jsid', make_secure_link_token('jsid'));
}

function mod_temp_jsid(Context $ctx) {
	global $mod, $config;
	if (!hasPermission($config['mod']['killswitch_temp'] ?? 30)) {
		error($config['error']['noaccess']);
	}
	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		$new = imgboard_killswitch_mode() === 'temp' ? 'none' : 'temp';
		imgboard_killswitch_set($new, $mod['username']);
		modLog($new === 'temp' ? 'Activated Maintenance (site down)' : 'Deactivated Maintenance (site restored)');
		header('Location: ?/' . imgboard_mod_ext('maintenance'), true, $config['redirect_http']);
		return;
	}
	imgboard_killswitch_page('temp', make_secure_link_token('maintenance'));
}

/* ----------------------------------------------------------------------- *
 *  Schizo - nuclear site reset
 *
 *  Deletes every board except /meta/ and fires all mods (deletes every mod
 *  account except admin). Owner's alone, exactly like JSID. GET shows a typed
 *  confirmation screen; POST (CSRF-checked, and gated again on the typed
 *  phrase) performs the reset. There is no undo.
 * ----------------------------------------------------------------------- */
// Imgboard: there is only one Admin (40), the owner. When an account gets the role, the one that
// had it becomes a Manager (30).
function imgboard_enforce_singleton_role(int $type, int $keep_id): void {
	if ($type !== 40) {
		return;
	}
	$q = prepare("UPDATE ``mods`` SET `type` = 30 WHERE `type` = :t AND `id` <> :keep");
	$q->bindValue(':t', $type, PDO::PARAM_INT);
	$q->bindValue(':keep', $keep_id, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
}

function imgboard_schizo_reset($cache): void {
	global $config, $board;

	// 1. Delete every board except /meta/, reusing mod_edit_board's recipe:
	//    drop its posts table, clear reports/cites/antispam, remove it from the
	//    boards table and from every mod's board list, and nuke its directory.
	foreach (listBoards() as $b) {
		$uri = $b['uri'];
		if ($uri === 'meta') {
			continue;
		}

		query(sprintf('DROP TABLE IF EXISTS ``posts_%s``', $uri)) or error(db_error());

		$q = prepare('DELETE FROM ``reports`` WHERE `board` = :u');
		$q->bindValue(':u', $uri);
		$q->execute() or error(db_error($q));

		$q = prepare('DELETE FROM ``cites`` WHERE `board` = :u OR `target_board` = :u');
		$q->bindValue(':u', $uri);
		$q->execute() or error(db_error($q));

		$q = prepare('DELETE FROM ``antispam`` WHERE `board` = :u');
		$q->bindValue(':u', $uri);
		$q->execute() or error(db_error($q));

		$q = prepare('DELETE FROM ``boards`` WHERE `uri` = :u');
		$q->bindValue(':u', $uri);
		$q->execute() or error(db_error($q));

		rrmdir($uri . '/');
		$cache->delete('board_' . $uri);
	}
	$cache->delete('all_boards');

	// 2. Fire all mods: delete every account except the site owner (Admin, 40) and
	//    whoever ran the reset. Any boards left in a kept account's list that
	//    point at a now-deleted board are harmless.
	$acting = (int)($GLOBALS['mod']['id'] ?? 0);
	$q = prepare('DELETE FROM ``mods`` WHERE `type` <> 40 AND `id` <> :acting');
	$q->bindValue(':acting', $acting, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));

	// 3. Wipe /meta/ (the only board left) down to only its stickied+locked
	//    threads. Everything else goes: every thread that isn't BOTH sticky and
	//    locked (OP + its replies), plus every reply in the surviving threads,
	//    leaving just those OPs. OPs are `thread IS NULL`; sticky/locked live on
	//    the OP row.
	if (openBoard('meta')) {
		// Threads that aren't both sticky and locked -> delete OP (takes replies).
		$q = query("SELECT `id` FROM ``posts_meta`` WHERE `thread` IS NULL AND NOT (`sticky` = 1 AND `locked` = 1)") or error(db_error());
		foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
			deletePost($id, false, false);
		}
		// Surviving sticky+locked threads: drop their replies, keep only the OP.
		$q = query("SELECT `id` FROM ``posts_meta`` WHERE `thread` IS NULL") or error(db_error());
		$survivors = $q->fetchAll(PDO::FETCH_COLUMN);
		$q = query("SELECT `id` FROM ``posts_meta`` WHERE `thread` IS NOT NULL") or error(db_error());
		foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
			deletePost($id, false, false);
		}
		foreach ($survivors as $id) {
			buildThread($id);
		}
		buildIndex();
	}

	// 4. Rebuild all themes against the reduced board set.
	Vichan\Functions\Theme\rebuild_themes('boards');

	modLog('SCHIZO: reset site to /meta/ (sticky+locked threads only) and fired all mods', false);
}

function mod_schizo(Context $ctx) {
	global $mod, $config;

	// Schizo is the Admin's (40) - see $config['mod']['schizo'].
	if (!$mod || !hasPermission($config['mod']['schizo'] ?? 40)) {
		error($config['error']['noaccess']);
	}

	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		// Second gate on top of the CSRF token: the typed phrase must match.
		if (($_POST['confirm'] ?? '') !== 'SCHIZO') {
			error('Reset not confirmed - type SCHIZO exactly to proceed.');
		}
		imgboard_schizo_reset($ctx->get(\Vichan\Data\Driver\CacheDriver::class));
		header('Location: ?/' . imgboard_mod_ext('dashboard'), true, $config['redirect_http']);
		return;
	}

	echo mod_page('Schizo', 'mod/schizo.html', [
		'token' => make_secure_link_token('schizo'),
	], $mod);
}

/* ----------------------------------------------------------------------- *
 *  CattyWipe - per-board wipe that keeps only stickied threads
 * ----------------------------------------------------------------------- */

function imgboard_cattywipe($board): void {
	if (!openBoard($board)) {
		error('Board not found.');
	}

	// Delete every non-stickied thread (OP + all its replies). OPs are
	// `thread IS NULL`; the sticky flag lives on the OP row, and deletePost on
	// an OP takes its replies with it. Rebuild once at the end rather than per
	// delete. Stickied threads (and their replies) are left untouched.
	$q = query(sprintf("SELECT `id` FROM ``posts_%s`` WHERE `thread` IS NULL AND `sticky` = 0", $board)) or error(db_error());
	foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
		deletePost($id, false, false);
	}

	buildIndex();
	Vichan\Functions\Theme\rebuild_themes('post-delete');

	modLog('CATTYWIPE: wiped /' . $board . '/ (kept stickied threads)', false);
}

function mod_cattywipe(Context $ctx, $board) {
	global $mod, $config;

	// Manager only (see $config['mod']['cattywipe'] in inc/config.php).
	if (!hasPermission($config['mod']['cattywipe'], $board)) {
		error($config['error']['noaccess']);
	}
	if (!openBoard($board)) {
		error('Board not found.');
	}

	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		// secure_POST has already verified the CSRF token.
		imgboard_cattywipe($board);
		header('Location: ?/' . $board . '/' . $config['file_index'], true, $config['redirect_http']);
		return;
	}

	echo mod_page('CattyWipe /' . $board . '/', 'mod/cattywipe.html', [
		'board' => $board,
		'token' => make_secure_link_token($board . '/cattywipe'),
	], $mod);
}

/* ----------------------------------------------------------------------- *
 *  Admin-editable moderation log
 * ----------------------------------------------------------------------- */

// Ensure modlogs has a surrogate id (so entries can be edited individually) and
// normalise the old verbose approve labels to the clean ones. Idempotent.
function imgboard_modlog_setup(): void {
	global $config;
	$db = $config['db']['database'];
	$q = prepare("SELECT 1 FROM information_schema.columns WHERE table_schema = :db AND table_name = 'modlogs' AND column_name = 'id'");
	$q->bindValue(':db', $db);
	$q->execute() or error(db_error($q));
	if (!$q->fetch()) {
		query("ALTER TABLE ``modlogs`` ADD COLUMN `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY FIRST") or error(db_error());
	}
	// Collapse the old verbose labels to the clean action names.
	query("UPDATE ``modlogs`` SET `text` = 'Approved file' WHERE `text` LIKE 'Approved pending file(s)%'");
	query("UPDATE ``modlogs`` SET `text` = 'Approved link' WHERE `text` LIKE 'Approved pending link(s)%'");
	query("UPDATE ``modlogs`` SET `text` = 'Rejected + Hashbanned file' WHERE `text` LIKE 'Hash-banned file(s) from rejected post%'");
	query("UPDATE ``modlogs`` SET `text` = 'Rejected + Banned link' WHERE `text` LIKE 'Blocked link(s) from rejected post%'");
	query("UPDATE ``modlogs`` SET `text` = 'Rejected file' WHERE `text` LIKE 'Rejected pending post%'");
}

function mod_modlog_edit(Context $ctx) {
	global $mod, $config;
	if (!hasPermission($config['mod']['edit_modlog']))
		error($config['error']['noaccess']);
	imgboard_modlog_setup();

	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		if (isset($_POST['wipe'])) {
			// Admin-only: clear the whole moderation log.
			query("DELETE FROM ``modlogs``") or error(db_error());
			// Curating the log is itself not logged, so wiping it leaves no trace.
		} elseif (isset($_POST['delete_id'])) {
			$q = prepare("DELETE FROM ``modlogs`` WHERE `id` = :id");
			$q->bindValue(':id', (int) $_POST['delete_id'], PDO::PARAM_INT);
			$q->execute() or error(db_error($q));
			// Editing the mod log is itself not logged, so curating it leaves no trace.
		} elseif (isset($_POST['edit_id'])) {
			$q = prepare("UPDATE ``modlogs`` SET `text` = :t WHERE `id` = :id");
			$q->bindValue(':t', imgboard_sanitize_html((string) ($_POST['text'] ?? '')));
			$q->bindValue(':id', (int) $_POST['edit_id'], PDO::PARAM_INT);
			$q->execute() or error(db_error($q));
		} elseif (isset($_POST['add'])) {
			$text = trim((string) ($_POST['new_text'] ?? ''));
			if ($text !== '') {
				$boardv = trim((string) ($_POST['new_board'] ?? ''));
				$when = !empty($_POST['new_time']) ? strtotime((string) $_POST['new_time']) : time();
				if ($when === false) {
					$when = time();
				}
				$q = prepare("INSERT INTO ``modlogs`` (`mod`, `ip`, `board`, `time`, `text`) VALUES (:mod, :ip, :board, :time, :text)");
				$q->bindValue(':mod', $mod['id'], PDO::PARAM_INT);
				$q->bindValue(':ip', $_SERVER['REMOTE_ADDR']);
				$q->bindValue(':board', $boardv !== '' ? $boardv : null);
				$q->bindValue(':time', $when, PDO::PARAM_INT);
				$q->bindValue(':text', imgboard_sanitize_html($text));
				$q->execute() or error(db_error($q));
			}
		}
		header('Location: ?/' . imgboard_mod_ext('log'), true, $config['redirect_http']);
		return;
	}

	// Editing now lives inline on the ?/log page; a bare GET here just sends you there.
	header('Location: ?/' . imgboard_mod_ext('log'), true, $config['redirect_http']);
}

// The staff role capcodes whose style is configurable at ?/capcode-styles.
const IMGBOARD_STYLEABLE_CAPCODES = ['Mod', 'Manager', 'Admin'];

// Site-wide capcode styles set at ?/capcode-styles (Manager+). Each stored CSS string
// overrides that role capcode's entry in $config['custom_capcode']; the colour in it
// also tints the poster's name (see capcode() in inc/display.php). Runs on every
// loadConfig, like imgboard_apply_board_overrides().
// Named capcode effects usable as "color:<name>" (or just "<name>") in a capcode style. Each
// expands to real CSS; animated ones reference @keyframes in templates/header.html. These are
// generated by us, not user input, so the CSS is trusted.
function imgboard_capcode_effects(): array {
	$grad = fn($stops, $anim = '') =>
		'background:linear-gradient(90deg,' . $stops . ');-webkit-background-clip:text;'
		. 'background-clip:text;color:transparent;font-weight:bold'
		. ($anim ? ';background-size:200% auto;animation:' . $anim : '');
	return [
		'rainbow' => $grad('#ff0000,#ff8800,#ffee00,#00cc44,#0099ff,#6633ff,#ff33cc,#ff0000', 'imgboard-rainbow 4s linear infinite'),
		'gold'    => $grad('#bf953f,#fcf6ba,#b38728,#fbf5b7,#aa771c,#fcf6ba,#bf953f', 'imgboard-rainbow 5s linear infinite'),
		'fire'    => $grad('#ffd500,#ff8800,#ff2200,#ff8800,#ffd500', 'imgboard-rainbow 3s linear infinite'),
		'ocean'   => $grad('#00f0ff,#0066ff,#003399,#0066ff,#00f0ff', 'imgboard-rainbow 5s linear infinite'),
		'glow'    => 'color:#fff;text-shadow:0 0 5px #0ff,0 0 10px #0ff;font-weight:bold',
		'matrix'  => 'color:#00ff41;text-shadow:0 0 6px #00ff41;font-family:monospace;font-weight:bold',
		'pulse'   => 'animation:imgboard-capglow 1.2s ease-in-out infinite;font-weight:bold',
	];
}

// Expand capcode effect keywords into real CSS. Returns [css, is_effect]: is_effect true when
// an effect (e.g. gradient text that zeroes the colour) was applied, so the name span should
// carry the same CSS rather than being tinted by capcode()'s "color:" sniffing.
function imgboard_capcode_expand_style(string $style): array {
	$fx = imgboard_capcode_effects();
	$s = trim($style);
	if ($s === '') return ['', false];
	if (isset($fx[strtolower($s)])) return [$fx[strtolower($s)], true];
	$used = false;
	$out = preg_replace_callback('/color\s*:\s*([a-z]+)/i', function ($m) use ($fx, &$used) {
		$k = strtolower($m[1]);
		if (isset($fx[$k])) { $used = true; return $fx[$k]; }
		return $m[0];
	}, $s);
	return [$out, $used];
}

// Build the custom_capcode value for one capcode: the array form (so the name also gets the
// effect) when an effect is used, otherwise the plain string form (name tinted by its colour).
// capcode() runs the span through sprintf() to drop in the capcode name, so any literal "%" in
// the CSS (e.g. "200%" in a gradient) must be doubled in the format; the name-style element is
// assigned directly, so it keeps the real "%".
function imgboard_capcode_value(string $style) {
	list($css, $fx) = imgboard_capcode_expand_style($style);
	// A style that paints text via a gradient/background, animates, or zeroes the colour must
	// carry in full to the name too; otherwise capcode()'s "color:" sniffing copies only
	// "color:transparent" to the name and makes it invisible. Simple "color:x" stays string-form
	// (name tinted with the colour, as before).
	if (!$fx && preg_match('/background|gradient|-clip|animation|color\s*:\s*transparent/i', $css))
		$fx = true;
	$span = '<span class="capcode" style="' . str_replace('%', '%%', $css) . '"> ## %s</span>';
	return $fx ? [$span, $css] : $span;
}

function imgboard_apply_capcode_styles(): void {
	global $config;
	try {
		foreach (IMGBOARD_STYLEABLE_CAPCODES as $name) {
			$style = imgboard_setting_get('capcode_style_' . $name, '');
			if ($style !== '') {
				$config['custom_capcode'][$name] = imgboard_capcode_value($style);
			}
		}
		// Manager-defined custom capcodes ("## <name>"), styled/expanded the same way.
		foreach (imgboard_capcode_custom_list() as $cc) {
			$config['custom_capcode'][$cc['name']] = imgboard_capcode_value($cc['style']);
		}
	} catch (\Throwable $e) {
		// DB not ready during an early config load - keep the config defaults.
	}
}

// Manager-defined custom capcodes, stored one "Name | css | min-role | members" per line in
// the capcode_custom setting. min-role (a role name) and members (comma-separated usernames)
// gate who may post the capcode; blank min-role means Manager+, blank members means anyone who
// meets the role. Parsed into [['name'=>,'style'=>,'minrole'=>,'members'=>], ...].
function imgboard_capcode_custom_list(): array {
	try {
		$raw = imgboard_setting_get('capcode_custom', '');
	} catch (\Throwable $e) {
		return [];
	}
	$out = [];
	foreach (preg_split('/[\r\n]+/', $raw) as $line) {
		$line = trim($line);
		if ($line === '' || strpos($line, '|') === false) continue;
		$parts = explode('|', $line);
		$name = trim($parts[0]);
		if ($name === '') continue;
		$out[] = [
			'name'    => $name,
			'style'   => isset($parts[1]) ? trim($parts[1]) : '',
			'minrole' => isset($parts[2]) ? trim($parts[2]) : '',
			'members' => isset($parts[3]) ? trim($parts[3]) : '',
		];
	}
	return $out;
}

// The custom-capcode definition whose name matches $name (case-insensitively), or null.
function imgboard_capcode_lookup(string $name): ?array {
	foreach (imgboard_capcode_custom_list() as $cc) {
		if (strcasecmp($cc['name'], $name) === 0) return $cc;
	}
	return null;
}

// Whether a username is on a comma-separated members list (blank list = anyone).
function imgboard_capcode_members_ok(string $members, array $mod): bool {
	$members = trim($members);
	if ($members === '') return true;
	$uname = (string) ($mod['username'] ?? '');
	foreach (array_filter(array_map('trim', explode(',', $members))) as $m) {
		if (strcasecmp($m, $uname) === 0) return true;
	}
	return false;
}

// Member lock for a built-in role capcode (Mod/Manager/Admin), set on ?/capcode-styles.
function imgboard_capcode_builtin_members(string $name): string {
	try {
		return imgboard_setting_get('capcode_members_' . $name, '');
	} catch (\Throwable $e) {
		return '';
	}
}

// Resolve a requested capcode name to ['name'=>string, 'minrank'=>int, 'members'=>string], or null if it is
// not a defined capcode. Covers admin-defined custom capcodes and the three built-in role
// capcodes; the restriction is then checked against the poster in post.php.
function imgboard_capcode_resolve(string $name): ?array {
	// A custom capcode (admins may deliberately shadow a built-in name).
	if (($cc = imgboard_capcode_lookup($name)) !== null) {
		$min = $cc['minrole'] ?? '';
		$minrank = ($min !== '' && isset(IMGBOARD_ROLE_RANKS[$min]))
			? IMGBOARD_ROLE_RANKS[$min] : IMGBOARD_ROLE_RANKS['Manager'];
		return ['name' => $cc['name'], 'minrank' => $minrank, 'members' => $cc['members'] ?? ''];
	}
	// A built-in role capcode: min rank is the role's own rank, plus any member lock.
	// Any spelling counts, or "## admin" would pass as free text. "Root" is what the Admin was called before.
	if (strcasecmp($name, 'Root') === 0) $name = 'Admin';
	foreach (IMGBOARD_ROLE_CAPCODES as $rank => $cap) {
		if (strcasecmp($cap, $name) === 0)
			return ['name' => $cap, 'minrank' => $rank, 'members' => imgboard_capcode_builtin_members($cap)];
	}
	return null;
}

function mod_capcode_styles(Context $ctx) {
	global $mod, $config;
	if (!hasPermission($config['mod']['edit_capcodes']))
		error($config['error']['noaccess']);

	// Clean a CSS value so it stays inside a style="" attribute; drop the attribute-breakers.
	$clean_css = fn($v) => mb_substr(trim(preg_replace('/[<>"\\\\]+/', '', (string) $v)), 0, 200);
	// Clean a members list (comma-separated usernames).
	$clean_members = fn($v) => mb_substr(trim(preg_replace('/[<>"\'|\\\\]+/', '', (string) $v)), 0, 200);
	// Normalise a role name to a known role, else '' (= Manager+ default for custom capcodes).
	$norm_role = function ($v) {
		foreach (array_keys(IMGBOARD_ROLE_RANKS) as $r) {
			if (strcasecmp($r, (string) $v) === 0) return $r;
		}
		return '';
	};

	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		// Built-in role capcodes: style + optional member lock.
		foreach (IMGBOARD_STYLEABLE_CAPCODES as $name) {
			imgboard_setting_set('capcode_style_' . $name, $clean_css($_POST['style_' . $name] ?? ''));
			imgboard_setting_set('capcode_members_' . $name, $clean_members($_POST['members_' . $name] ?? ''));
		}
		// Custom capcodes come as parallel rows; keep any with a non-empty name. The name must
		// survive htmlspecialchars unchanged so a posted "## Name" matches the config key.
		$names = (array) ($_POST['custom_name'] ?? []);
		$styles = (array) ($_POST['custom_style'] ?? []);
		$roles = (array) ($_POST['custom_minrole'] ?? []);
		$members = (array) ($_POST['custom_members'] ?? []);
		$lines = [];
		foreach ($names as $i => $rawName) {
			$nm = mb_substr(trim(preg_replace('/[<>"&\'|\\\\]+/', '', (string) $rawName)), 0, 30);
			if ($nm === '') continue;
			$lines[] = $nm . ' | ' . $clean_css($styles[$i] ?? '') . ' | '
				. $norm_role($roles[$i] ?? '') . ' | ' . $clean_members($members[$i] ?? '');
		}
		imgboard_setting_set('capcode_custom', implode("\n", array_slice($lines, 0, 100)));
		header('Location: ?/' . imgboard_mod_ext('capcode-styles'), true, $config['redirect_http']);
		return;
	}

	// Built-in capcodes: show the raw stored style (or the config default) in the input, and the
	// expanded CSS in the preview.
	$caps = [];
	foreach (IMGBOARD_STYLEABLE_CAPCODES as $name) {
		$raw = imgboard_setting_get('capcode_style_' . $name, '');
		if ($raw === '') {
			$def = $config['custom_capcode'][$name] ?? '';
			if (is_string($def) && preg_match('/style="([^"]*)"/', $def, $m)) $raw = $m[1];
		}
		list($prev, ) = imgboard_capcode_expand_style($raw);
		$caps[] = ['name' => $name, 'style' => $raw, 'preview' => $prev, 'members' => imgboard_capcode_builtin_members($name)];
	}
	$customs = imgboard_capcode_custom_list();
	foreach ($customs as &$c) {
		list($prev, ) = imgboard_capcode_expand_style($c['style']);
		$c['preview'] = $prev;
	}
	unset($c);
	echo mod_page('Capcode styles', 'mod/capcode_styles.html', [
		'caps'    => $caps,
		'customs' => $customs,
		'effects' => array_keys(imgboard_capcode_effects()),
		'roles'   => array_keys(IMGBOARD_ROLE_RANKS),
		'token'   => make_secure_link_token('capcode-styles'),
	], $mod);
}

/* ----------------------------------------------------------------------- *
 *  Dashboard IP blocker (?/ip-block, Manager+)
 *
 *  A list of IPs / CIDR ranges that get a bare 403 on every page except the
 *  mod panel (so a Manager who blocks their own IP can still undo it). Enforced
 *  in PHP from inc/instance-config.php on every request.
 * ----------------------------------------------------------------------- */

// Blocklist entries (IPs / CIDRs), one per line; blank lines and #comments dropped.
function imgboard_ip_blocklist(): array {
	try {
		return imgboard_ip_lines(imgboard_setting_get('ip_blocklist', ''));
	} catch (\Throwable $e) {
		return [];
	}
}

// The addresses and ranges in a list typed by staff, one per line, "# note" allowed.
function imgboard_ip_lines(string $raw): array {
	$out = [];
	foreach (preg_split('/[\r\n]+/', $raw) as $line) {
		$line = trim($line);
		if ($line === '' || $line[0] === '#') continue;
		// Allow a trailing "# label" annotation on an entry (e.g. "1.2.3.4 # vpn spam");
		// strip it for matching, but it stays in the stored text so staff see it.
		$hash = strpos($line, '#');
		if ($hash !== false) $line = rtrim(substr($line, 0, $hash));
		if ($line !== '') $out[] = $line;
	}
	return $out;
}

// True if $ip falls inside $cidr (IPv4 or IPv6, via inet_pton bitmask).
function imgboard_ip_in_cidr(string $ip, string $cidr): bool {
	if (strpos($cidr, '/') === false) return false;
	list($subnet, $bits) = explode('/', $cidr, 2);
	$bits = (int)$bits;
	$ipB = @inet_pton($ip);
	$subB = @inet_pton($subnet);
	if ($ipB === false || $subB === false || strlen($ipB) !== strlen($subB)) return false;
	if ($bits < 0 || $bits > strlen($ipB) * 8) return false;
	$bytes = intdiv($bits, 8);
	$rem = $bits % 8;
	if ($bytes > 0 && substr($ipB, 0, $bytes) !== substr($subB, 0, $bytes)) return false;
	if ($rem === 0) return true;
	$mask = chr((0xff << (8 - $rem)) & 0xff);
	return (ord($ipB[$bytes]) & ord($mask)) === (ord($subB[$bytes]) & ord($mask));
}

// True if $ip matches any blocklist entry (exact IP or CIDR range).
function imgboard_ip_blocked(string $ip, array $list): bool {
	if ($ip === '') return false;
	$ipB = @inet_pton($ip);
	foreach ($list as $entry) {
		if (strpos($entry, '/') !== false) {
			if (imgboard_ip_in_cidr($ip, $entry)) return true;
		} elseif ($ipB !== false && ($eB = @inet_pton($entry)) !== false && $eB === $ipB) {
			return true;
		}
	}
	return false;
}

// Directory of per-exact-IP flag files that nginx stat()s on every request (see
// docker/nginx/vichan.conf). Shared with nginx: PHP's /var/www == nginx /var/www/html.
function imgboard_ipblock_flag_dir(): string {
	global $config;
	$root = ($config['root_file'] ?? false) ?: (getcwd() ?: '/var/www');
	return rtrim($root, '/') . '/ipblock';
}

// Make the flag files match the blocklist, so nginx can 403 blocked visitors on every page (static
// included). /24, /48 and /64 networks have a flag of their own; any other size is enforced in PHP
// by imgboard_enforce_ip_block().
function imgboard_ipblock_sync_flags(): void {
	$dir = imgboard_ipblock_flag_dir();
	$ips = $nets = [];
	foreach (imgboard_ip_blocklist() as $e) {
		// the way nginx writes an address: 2001:DB8:0::1 is 2001:db8::1
		if (strpos($e, '/') === false) { if (($bin = @inet_pton($e)) !== false) $ips[] = inet_ntop($bin); }
		elseif (($net = imgboard_net_flag($e)) !== null) $nets[] = $net;
	}
	imgboard_flag_files($dir, $ips);
	imgboard_flag_files($dir . '/net', $nets);
	imgboard_fp_block_flags();
}

// Called from inc/instance-config.php on every request. Blocked IPs get a 403 and
// stop here; the mod panel and CLI are exempt so admins keep access. nginx already
// 403s blocked exact IPs at the edge; this also covers CIDR ranges and dynamic pages.
function imgboard_enforce_ip_block(): void {
	if (PHP_SAPI === 'cli' || empty($_SERVER['REMOTE_ADDR'])) return;
	if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'mod.php') return;
	$list = imgboard_ip_blocklist();
	if ($list && imgboard_ip_blocked((string)$_SERVER['REMOTE_ADDR'], $list)) {
		// Somebody in a blocked range: a flag of their own closes the static pages to them too, until
		// the list is next saved. IPv4 only, as an IPv6 network has endless addresses to make flags for.
		if (strpos((string)$_SERVER['REMOTE_ADDR'], ':') === false) @touch(imgboard_ipblock_flag_dir() . '/' . $_SERVER['REMOTE_ADDR']);
		http_response_code(403);
		header('Content-Type: text/plain; charset=utf-8');
		exit('403 Forbidden');
	}
}

/* ----------------------------------------------------------------------- *
 *  Darknet connection blocking (Tor, I2P, Nym and others: inc/darknet.php)
 *
 *  General mechanic, OFF by default (set $config['imgboard_block_tor'] /
 *  ['imgboard_block_i2p'] on in a live site). Enforced on every request from
 *  inc/instance-config.php, like imgboard_enforce_ip_block(). The mod panel is
 *  exempt so staff keep access. "Suspicious IP" blocking is the dashboard IP
 *  blocker above; nothing extra is needed here for it.
 * ----------------------------------------------------------------------- */

// Clearnet access via a Tor exit node: Cloudflare labels exit traffic country "T1"; an
// optional explicit exit-node list is also honoured. (The .onion front door, fdd0::/16,
// is the hidden-service mirror, not an exit, and is left to the mirror's own config.)
function imgboard_request_is_tor(): bool {
	global $config;
	if (strtoupper((string)($_SERVER['HTTP_CF_IPCOUNTRY'] ?? '')) === 'T1') return true;
	$exits = $config['imgboard_tor_exits'] ?? [];
	if (is_array($exits) && $exits) {
		$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
		if ($ip !== '' && in_array($ip, $exits, true)) return true;
	}
	return false;
}

// Access arriving over the I2P front door (fdd1::/16, see docker/nginx/onion.conf).
function imgboard_request_is_i2p(): bool {
	return strncmp((string)($_SERVER['REMOTE_ADDR'] ?? ''), 'fdd1:', 5) === 0;
}

function imgboard_enforce_access_block(): void {
	global $config;
	if (PHP_SAPI === 'cli' || empty($_SERVER['REMOTE_ADDR'])) return;
	if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'mod.php') return;
	$deny = (!empty($config['imgboard_block_tor']) && imgboard_request_is_tor())
		|| (!empty($config['imgboard_block_i2p']) && imgboard_request_is_i2p())
		|| imgboard_request_is_darknet();
	if ($deny) {
		http_response_code(403);
		header('Content-Type: text/plain; charset=utf-8');
		exit('403 Forbidden');
	}
}

// Links to darknets in a post (inc/darknet.php says which). Separate from imgboard_post_has_link
// so a site can hard-block these for non-staff while still routing ordinary links through LPA.
function imgboard_post_darknet_links(array $post): array {
	$parts = imgboard_post_text_parts($post);
	if (!empty($post['embed'])) $parts[] = (string)$post['embed'];
	$hits = [];
	foreach ($parts as $part) {
		foreach (imgboard_detect_links($part) as $url) {
			if (imgboard_darknet_host($url) !== null) $hits[] = $url;
		}
		$hits = array_merge($hits, imgboard_darknet_addresses(imgboard_deobfuscate($part)));
	}
	return array_values(array_unique($hits));
}

// Called from post.php: refuse darknet links from anyone below post_darknet_links rank
// (regular users and pass members included) when the block is on. Staff of rank are exempt.
function imgboard_enforce_darknet_link_block(array $post, $board_uri): void {
	global $config;
	if (empty($config['imgboard_block_darknet_links'])) return;
	if (hasPermission($config['mod']['post_darknet_links'] ?? 10, $board_uri)) return;
	if (imgboard_post_darknet_links($post)) {
		error($config['error']['darknet_link'] ?? 'Links to darknets are not allowed here.');
	}
}

/* ----------------------------------------------------------------------- *
 *  VPN / proxy blocking ("panic mode", on the ?/Blocks page, Manager+)
 *
 *  OFF by default. Two independent runtime switches, stored in imgboard_settings:
 *    vpn_block_posting - VPN/proxy IPs may read but cannot post (enforced in post.php)
 *    vpn_block_site    - VPN/proxy IPs get a bare 403 on every dynamic page, like the
 *                        Tor/I2P block (enforced here from inc/instance-config.php)
 *  The IP set is loaded by tools/update-vpn-lists.php: IPv4 as merged, non-overlapping
 *  ranges in imgboard_vpn_net (indexed predecessor lookup), IPv6 single IPs in the
 *  exact-match imgboard_vpn_ip. Sources: Joe12387/open-source-vpn-ip-lists (CC0 1.0)
 *  and X4BNet/lists_vpn (MIT). Staff (the mod panel) are never blocked.
 * ----------------------------------------------------------------------- */

function imgboard_vpn_table(): string {
	// IPv6 single hosts (exact match).
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_vpn_ip`` (
		`ip` varbinary(16) NOT NULL,
		`source` varchar(32) NOT NULL DEFAULT '',
		PRIMARY KEY (`ip`)
	) ENGINE=InnoDB DEFAULT CHARSET=ascii") or error(db_error());
	// IPv4 as a minimal set of non-overlapping ranges (single IPs are stored as
	// start==end). Lets one indexed predecessor seek cover both single IPs and CIDRs.
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_vpn_net`` (
		`start_ip` varbinary(4) NOT NULL,
		`end_ip` varbinary(4) NOT NULL,
		`source` varchar(32) NOT NULL DEFAULT '',
		KEY `idx_start` (`start_ip`)
	) ENGINE=InnoDB DEFAULT CHARSET=ascii") or error(db_error());
	return 'imgboard_vpn_ip';
}

// True if $ip falls in the loaded VPN/proxy/datacenter blocklist. Cached per request.
// IPv4 uses a single predecessor seek over merged, non-overlapping ranges; IPv6 uses an
// exact match. (Named distinctly from imgboard_ip_is_vpn(), the proxycheck.io display signal.)
function imgboard_vpn_ip_listed(string $ip): bool {
	static $cache = [];
	if ($ip === '') return false;
	if (isset($cache[$ip])) return $cache[$ip];
	$bin = @inet_pton($ip);
	if ($bin === false) return $cache[$ip] = false;
	try {
		imgboard_vpn_table();
		if (strlen($bin) === 4) {
			// Ranges are merged + non-overlapping, so the row with the greatest
			// start_ip <= ip is the only one that can contain ip.
			$q = prepare("SELECT `end_ip` FROM ``imgboard_vpn_net`` WHERE `start_ip` <= :ip ORDER BY `start_ip` DESC LIMIT 1");
			$q->bindValue(':ip', $bin);
			$q->execute();
			$end = $q->fetchColumn();
			// strcmp (not >=): packed IPv4 can look like a numeric string to PHP.
			return $cache[$ip] = ($end !== false && strcmp((string)$end, $bin) >= 0);
		}
		$q = prepare("SELECT 1 FROM ``imgboard_vpn_ip`` WHERE `ip` = :ip LIMIT 1");
		$q->bindValue(':ip', $bin);
		$q->execute();
		return $cache[$ip] = (bool)$q->fetchColumn();
	} catch (\Throwable $e) {
		return $cache[$ip] = false;
	}
}

function imgboard_vpn_block_posting_on(): bool {
	try { return imgboard_setting_get('vpn_block_posting', '') === '1'; }
	catch (\Throwable $e) { return false; }
}

function imgboard_vpn_block_site_on(): bool {
	try { return imgboard_setting_get('vpn_block_site', '') === '1'; }
	catch (\Throwable $e) { return false; }
}

// Full-site block: called on every request from inc/instance-config.php (like
// imgboard_enforce_ip_block). Off unless vpn_block_site is on; the mod panel is
// exempt so staff keep access. Fails open on any DB hiccup.
function imgboard_enforce_vpn_block(): void {
	if (PHP_SAPI === 'cli' || empty($_SERVER['REMOTE_ADDR'])) return;
	if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'mod.php') return;
	if (!imgboard_vpn_block_site_on()) return;
	if (imgboard_vpn_ip_listed((string)$_SERVER['REMOTE_ADDR'])) {
		http_response_code(403);
		header('Content-Type: text/plain; charset=utf-8');
		exit('403 Forbidden');
	}
}

// Number of loaded entries = merged IPv4 ranges + exact IPv6 IPs.
function imgboard_vpn_count(): int {
	try {
		imgboard_vpn_table();
		$n = query("SELECT COUNT(*) FROM ``imgboard_vpn_net``");
		$m = query("SELECT COUNT(*) FROM ``imgboard_vpn_ip``");
		return ($n ? (int)$n->fetchColumn() : 0) + ($m ? (int)$m->fetchColumn() : 0);
	} catch (\Throwable $e) { return 0; }
}

// Per-source counts + last-update unix time, written by tools/update-vpn-lists.php.
function imgboard_vpn_meta(): array {
	try {
		$raw = imgboard_setting_get('vpn_lists_meta', '');
		if ($raw === '') return [];
		$d = json_decode($raw, true);
		return is_array($d) ? $d : [];
	} catch (\Throwable $e) { return []; }
}

function imgboard_vpn_view_args(): array {
	$meta = imgboard_vpn_meta();
	return [
		'posting_on' => imgboard_vpn_block_posting_on(),
		'site_on'    => imgboard_vpn_block_site_on(),
		'count'      => imgboard_vpn_count(),
		'addresses'  => isset($meta['addresses']) ? (int)$meta['addresses'] : 0,
		'updated'    => isset($meta['updated']) ? (int)$meta['updated'] : 0,
		'sources'    => (isset($meta['sources']) && is_array($meta['sources'])) ? $meta['sources'] : [],
		'token'      => make_secure_link_token('vpn-block'),
	];
}

// Save the two toggles from the ?/Blocks VPN section (secure_POST vpn_block).
function mod_vpn_block(Context $ctx) {
	global $config;
	if (!hasPermission($config['mod']['edit_vpn_block']))
		error($config['error']['noaccess']);
	if (isset($_POST['save'])) {
		$posting = !empty($_POST['block_posting']) ? '1' : '0';
		$site    = !empty($_POST['block_site'])    ? '1' : '0';
		imgboard_setting_set('vpn_block_posting', $posting);
		imgboard_setting_set('vpn_block_site', $site);
		modLog('Set VPN/proxy blocking - posting: ' . ($posting === '1' ? 'on' : 'off')
			. ', whole-site: ' . ($site === '1' ? 'on' : 'off'));
	}
	header('Location: ?/Blocks#vpn', true, $config['redirect_http']);
}

// Args for the IP-blocker view (the manual 403 list + the live ban-derived registry).
// Shared by the legacy ?/ip-block page and the unified ?/Blocks page.
function imgboard_ipblock_view_args(): array {
	// Verbose registry: active bans that carry a real IP, labelled by type, newest first.
	// Derived live from the bans table, so they show here and drop off automatically on
	// unban/expiry; they are enforced by the ban system (ban page / Screamer / Blacklist),
	// not by the bare 403 the manual list gives.
	$ban_list = [];
	try {
		$q = query("SELECT `id`,`ipstart`,`ipend`,`expires`,`board` FROM ``bans`` ORDER BY `created` DESC LIMIT 1000");
		$now = time();
		while ($q && ($r = $q->fetch(PDO::FETCH_ASSOC))) {
			if ($r['expires'] !== null && (int)$r['expires'] < $now) continue; // active only
			$mask = Bans::range_to_string([$r['ipstart'], $r['ipend']]);
			if ($mask === '' || $mask === '0.0.0.0') continue; // skip fingerprint-only placeholder bans
			$type = function_exists('imgboard_ban_type') ? imgboard_ban_type((int)$r['id']) : 'normal';
			$ban_list[] = [
				'id'      => (int)$r['id'],
				'mask'    => $mask,
				'label'   => $type === 'screamer' ? 'screamer ban' : ($type === 'blacklist' ? 'blacklist ban' : 'reg. ban'),
				'board'   => $r['board'],
				'expires' => $r['expires'] !== null ? (int)$r['expires'] : null,
			];
		}
	} catch (\Throwable $e) { /* bans table edge cases */ }

	return [
		'blocklist' => imgboard_setting_get('ip_blocklist', ''),
		'count'     => count(imgboard_ip_blocklist()),
		'bans'      => $ban_list,
		'ban_count' => count($ban_list),
		'anon_on'   => function_exists('imgboard_anon_block_on') ? imgboard_anon_block_on() : false,
		'pow_on'    => function_exists('imgboard_pow_on') ? imgboard_pow_on() : false,
		'listed'    => imgboard_listed_rules() ? imgboard_listed_counts() : null,
		'token'     => make_secure_link_token('ip-block'),
	];
}

// Save the manual IP blocklist from a textarea (shared by ?/ip-block and ?/Blocks forms).
function imgboard_ipblock_save(string $raw): int {
	$lines = [];
	foreach (preg_split('/[\r\n]+/', $raw) as $line) {
		$line = trim($line);
		if ($line !== '') $lines[] = mb_substr($line, 0, 128); // room for a "# label"
	}
	imgboard_setting_set('ip_blocklist', implode("\n", array_slice($lines, 0, 5000)));
	imgboard_ipblock_sync_flags();
	return count($lines);
}

function mod_ip_block(Context $ctx) {
	global $config;
	if (!hasPermission($config['mod']['edit_ipblock']))
		error($config['error']['noaccess']);

	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		$n = imgboard_ipblock_save((string)($_POST['blocklist'] ?? ''));
		modLog('Edited the IP blocklist (' . $n . ' entr' . ($n === 1 ? 'y' : 'ies') . ')');
	}
	// The blocker now lives on the unified ?/Blocks page; this route still accepts the
	// POST (its forms post here) and otherwise sends the viewer there.
	header('Location: ?/Blocks#ip', true, $config['redirect_http']);
}

// Hash Blocker save (textarea of md5s, one per line, '#' comment allowed). Posts here
// from the ?/Blocks page; its values are the same ``banned_file_hashes`` the pending
// "Reject + hashban" and the ban form's "Hash-ban the file(s)" option feed.
function mod_blocklist_hashes(Context $ctx) {
	global $mod, $config;
	if (!hasPermission($config['mod']['edit_blocklists']))
		error($config['error']['noaccess']);
	if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['content'])) {
		$hashes = [];
		foreach (preg_split('/\r\n|\r|\n/', (string)$_POST['content']) as $line) {
			$h = ($p = strpos($line, '#')) !== false ? substr($line, 0, $p) : $line;
			$h = strtolower(trim($h));
			if ($h !== '') $hashes[] = $h;
		}
		imgboard_filehash_set($hashes, $mod['username']);
		modLog('Edited the banned file-hash list (' . count($hashes) . ' entries)');
	}
	header('Location: ?/Blocks#hashes', true, $config['redirect_http']);
}

/* ----------------------------------------------------------------------- *
 *  Unified blocks page (?/Blocks)
 *
 *  One page that binds together the IP blocker, the fingerprint-ban registry
 *  (loosely mixed with IPs), the blocked-words and blocked-links lists, and the
 *  new hash blocker. Each section is gated on its own existing permission and is
 *  shown only to staff who may use it; the forms still post to the proven
 *  per-section endpoints (?/ip-block, ?/blocked-words|links|hashes, ?/fp-bans).
 * ----------------------------------------------------------------------- */
function mod_blocks(Context $ctx) {
	global $mod, $config;

	$can_ip  = hasPermission($config['mod']['edit_ipblock']);
	$can_bl  = hasPermission($config['mod']['edit_blocklists']);
	$can_sug = hasPermission($config['mod']['suggest_blocklists']);
	$can_fp  = hasPermission($config['mod']['ban']) && hasPermission($config['mod']['show_ip']);
	$can_vpn = hasPermission($config['mod']['edit_vpn_block']);
	if (!$can_ip && !$can_bl && !$can_sug && !$can_fp && !$can_vpn)
		error($config['error']['noaccess']);

	$args = [
		'can_ip'     => $can_ip,
		'can_words'  => $can_bl || $can_sug,
		'can_links'  => $can_bl || $can_sug,
		'can_hashes' => $can_bl,
		'can_fp'     => $can_fp,
		'can_vpn'    => $can_vpn,
	];
	if ($can_vpn) {
		$args['vpn'] = imgboard_vpn_view_args();
	}
	if ($can_ip) {
		$args['ip'] = imgboard_ipblock_view_args();
		$args['fp_block'] = ['rows' => imgboard_fp_blocks(), 'token' => make_secure_link_token('fp-block')];
	}
	if ($can_bl || $can_sug) {
		$args['words'] = imgboard_blocklist_view_args('words');
		$args['links'] = imgboard_blocklist_view_args('links');
	}
	if ($can_bl) {
		$hrows = imgboard_filehash_all();
		$args['hashes'] = [
			'text'  => implode("\n", array_map(fn($r) => $r['hash'], $hrows)),
			'count' => count($hrows),
			'token' => make_secure_link_token('blocked-hashes'),
		];
	}
	if ($can_fp) {
		$args['fp_bans'] = imgboard_fp_bans_view();
		$args['fp_precise'] = [
			'can'       => hasPermission($config['mod']['ban'], '*') && hasPermission($config['mod']['show_ip'], '*'),
			'mode'      => imgboard_fp_precise_ban_mode(),
			'threshold' => (int)imgboard_setting_get('fp_precise_ban_threshold', '85'),
			'token'     => make_secure_link_token('fp-precise'),
		];
	}

	echo mod_page(_('Blocks'), 'mod/blocks.html', $args, $mod);
}

// The old Turnstile-only page. ?/apis has everything it had.
function mod_turnstile(Context $ctx) {
	global $config;
	header('Location: ?/' . imgboard_mod_ext('apis'), true, $config['redirect_http']);
}

/* -----------------------------------------------------------------------
 *  APIs & integrations (?/apis)  - Admin (config.mod.edit_apis)
 *
 *  One dashboard for every external service this board talks to: Cloudflare
 *  Turnstile (captcha), StopForumSpam and proxycheck.io (VPN/proxy). Toggles and
 *  keys are stored in imgboard_settings and override the env defaults at load
 *  (see inc/instance-config.php), so nothing here needs a code change or restart.
 *  Supersedes the Turnstile-only ?/turnstile page, which redirects here.
 * ----------------------------------------------------------------------- */
function mod_apis(Context $ctx) {
	global $mod, $config;
	if (!hasPermission($config['mod']['edit_apis']))
		error($config['error']['noaccess']);

	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		imgboard_confirm_password();
		$text = fn(string $field) => is_string($_POST[$field] ?? null) ? trim($_POST[$field]) : '';
		$cf_zone = strtolower($text('cf_zone'));
		if ($cf_zone !== '' && !preg_match('/\A[a-f0-9]{32}\z/', $cf_zone)) error('A Cloudflare zone ID is 32 letters and digits. Nothing was saved.');
		$secrets = ['abuse_key' => $text('abuse_key'), 'cf_token' => $text('cf_token')];
		foreach ($secrets as $secret) {
			if (!preg_match('/\A[\w.\-]{0,200}\z/', $secret)) error('A key has characters it should not have. Nothing was saved.');
		}

		$allow = str_replace("\r", '', $text('listed_allow'));
		if (strlen($allow) > 60000) error('The "never block" list is too long. Nothing was saved.');
		foreach (imgboard_ip_lines($allow) as $line) {
			if (@inet_pton($line) === false && !imgboard_ip_in_cidr(explode('/', $line)[0], $line)) {
				error('"' . utf8tohtml($line) . '" is not an IP address or range. Nothing was saved.');
			}
		}

		// Turnstile.
		imgboard_setting_set('turnstile_enabled', !empty($_POST['ts_enabled']) ? '1' : '0');
		imgboard_setting_set('turnstile_sitekey', mb_substr(trim((string)($_POST['ts_sitekey'] ?? '')), 0, 128));
		$ts_secret = trim((string)($_POST['ts_secret'] ?? ''));
		if ($ts_secret !== '')  // blank leaves the stored secret intact
			imgboard_setting_set('turnstile_secret', mb_substr($ts_secret, 0, 128));

		// Third-party captcha provider (reCAPTCHA / hCaptcha). Site keys are public; secrets
		// are write-only (blank leaves the stored one intact).
		$cap = (string)($_POST['captcha_provider'] ?? 'none');
		if (!in_array($cap, ['none', 'recaptcha', 'hcaptcha'], true)) $cap = 'none';
		imgboard_setting_set('captcha_provider', $cap);
		imgboard_setting_set('recaptcha_sitekey', mb_substr(trim((string)($_POST['recaptcha_sitekey'] ?? '')), 0, 128));
		$rc_secret = trim((string)($_POST['recaptcha_secret'] ?? ''));
		if ($rc_secret !== '')
			imgboard_setting_set('recaptcha_secret', mb_substr($rc_secret, 0, 128));
		imgboard_setting_set('hcaptcha_sitekey', mb_substr(trim((string)($_POST['hcaptcha_sitekey'] ?? '')), 0, 128));
		$hc_secret = trim((string)($_POST['hcaptcha_secret'] ?? ''));
		if ($hc_secret !== '')
			imgboard_setting_set('hcaptcha_secret', mb_substr($hc_secret, 0, 128));

		// Built-in no-JS dchan captcha style (puzzle vs classic text).
		imgboard_setting_set('imgboard_captcha_mode', ($_POST['captcha_mode'] ?? '') === 'text' ? 'text' : 'puzzle');

		// StopForumSpam.
		imgboard_setting_set('sfs_enabled', !empty($_POST['sfs_enabled']) ? '1' : '0');
		imgboard_setting_set('sfs_reject',  !empty($_POST['sfs_reject'])  ? '1' : '0');

		// What happens to listed addresses (inc/integrations.php).
		$before = imgboard_listed_rules();
		foreach (['sfs' => 0, 'abuseipdb' => 1] as $name => $lowest) {
			$action = (string)($_POST[$name . '_action'] ?? '');
			imgboard_setting_set($name . '_action', in_array($action, IMGBOARD_LISTED_ACTIONS, true) ? $action : '');
			imgboard_setting_set($name . '_action_from', (string)max($lowest, min(100, (int)($_POST[$name . '_action_from'] ?? 0))));
		}
		imgboard_setting_set('listed_allow', $allow);

		// proxycheck.io (VPN/proxy).
		imgboard_setting_set('vpn_enabled', !empty($_POST['vpn_enabled']) ? '1' : '0');
		$vpn_key = trim((string)($_POST['vpn_key'] ?? ''));
		if ($vpn_key !== '')    // blank leaves the stored key intact
			imgboard_setting_set('vpn_key', mb_substr($vpn_key, 0, 128));

		imgboard_setting_set('abuseipdb_enabled', !empty($_POST['abuse_enabled']) ? '1' : '0');
		$abuse_reject = (int)($_POST['abuse_reject'] ?? 0);
		imgboard_setting_set('abuseipdb_reject', (string)($abuse_reject < 1 ? 0 : max(25, min(100, $abuse_reject))));
		imgboard_setting_set('pwned_enabled', !empty($_POST['pwned_enabled']) ? '1' : '0');
		imgboard_setting_set('cf_auto', !empty($_POST['cf_auto']) ? '1' : '0');
		imgboard_setting_set('cf_zone', $cf_zone);
		foreach (['abuseipdb_key' => 'abuse_key', 'cf_token' => 'cf_token'] as $name => $field) {
			if ($secrets[$field] !== '') imgboard_setting_set($name, $secrets[$field]); // blank keeps the stored one
		}

		// Whoever saves this must not lock themselves out.
		imgboard_listed_staff();
		imgboard_listed_sync();
		if (imgboard_listed_rules() !== $before) {
			$said = [];
			foreach (imgboard_listed_rules() as $name => list($action, $from)) $said[] = ($name === 'sfs' ? 'StopForumSpam' : 'AbuseIPDB') . " from $from%: $action";
			modLog('Listed addresses: ' . ($said ? implode(', ', $said) : 'no longer blocked'));
		}

		modLog('Updated API / integration settings');
		header('Location: ?/' . imgboard_mod_ext('apis'), true, $config['redirect_http']);
		return;
	}

	// Checkbox state: the stored toggle when set, otherwise the effective (env) default.
	$toggle = function (string $name, bool $fallback): bool {
		$v = imgboard_setting_get($name, '');
		return $v === '' ? $fallback : ($v === '1');
	};

	echo mod_page('APIs & integrations', 'mod/apis.html', [
		'ts_enabled'    => $toggle('turnstile_enabled', false),
		'ts_sitekey'    => imgboard_setting_get('turnstile_sitekey', ''),
		'ts_has_secret' => imgboard_setting_get('turnstile_secret', '') !== '',
		'captcha_provider'  => imgboard_setting_get('captcha_provider', 'none') ?: 'none',
		'recaptcha_sitekey' => imgboard_setting_get('recaptcha_sitekey', ''),
		'recaptcha_secret'  => imgboard_setting_get('recaptcha_secret', '') !== '',
		'hcaptcha_sitekey'  => imgboard_setting_get('hcaptcha_sitekey', ''),
		'hcaptcha_secret'   => imgboard_setting_get('hcaptcha_secret', '') !== '',
		'captcha_mode'      => imgboard_setting_get('imgboard_captcha_mode', 'puzzle') === 'text' ? 'text' : 'puzzle',
		'builtin_captcha_on' => !empty($config['imgboard_captcha']),
		'sfs_enabled'   => $toggle('sfs_enabled', !empty($config['imgboard_sfs']['enabled'])),
		'sfs_reject'    => $toggle('sfs_reject',  !empty($config['imgboard_sfs']['reject'])),
		'vpn_enabled'   => $toggle('vpn_enabled', !empty($config['imgboard_vpn']['enabled'])),
		'vpn_has_key'   => imgboard_setting_get('vpn_key', '') !== '' || !empty($config['imgboard_vpn']['api_key']),
		'abuse_enabled' => imgboard_setting_get('abuseipdb_enabled', '') === '1',
		'abuse_has_key' => imgboard_setting_get('abuseipdb_key', '') !== '',
		'abuse_reject'  => (int)imgboard_setting_get('abuseipdb_reject', '0'),
		'listed'        => ['sfs' => [imgboard_setting_get('sfs_action', ''), (int)imgboard_setting_get('sfs_action_from', '0')],
			'abuseipdb' => [imgboard_setting_get('abuseipdb_action', ''), (int)imgboard_setting_get('abuseipdb_action_from', '25')]],
		'listed_allow'  => imgboard_setting_get('listed_allow', ''),
		'listed_counts' => imgboard_listed_counts(),
		'cf_zone'       => imgboard_setting_get('cf_zone', ''),
		'cf_has_token'  => imgboard_setting_get('cf_token', '') !== '',
		'cf_auto'       => imgboard_setting_get('cf_auto', '') === '1',
		'pwned_enabled' => imgboard_setting_get('pwned_enabled', '') === '1',
		'token'         => make_secure_link_token('apis'),
	], $mod);
}

/* -----------------------------------------------------------------------
 *  Reasons & messages (?/reasons)
 *
 *  Manager-editable predefined ban reasons (they prefill the ban form) and a
 *  curated set of visitor-facing rejection/notice messages. Both are stored in
 *  imgboard_settings (no migration) and applied onto $config at load, exactly
 *  like Turnstile keys and capcode styles. Replaces the config-only, disabled
 *  $config['premade_ban_reasons'].
 * ----------------------------------------------------------------------- */

// $config['error'] keys a Manager may reword here, in display order: key => label.
// Deliberately limited to TOKEN-FREE defaults (no %s / %d / %name% / HTML), so a
// stored override can never break a sprintf/printf consumer (the save rejects any
// '%'). The word/link-block rejection is intentionally absent: it rides the shared
// 'flood' message so the filter stays hidden (see dchan 2.3.1) - rewording 'flood'
// here changes both, which is the point of the note on the page.
const IMGBOARD_EDITABLE_MESSAGES = [
	'flood'            => 'Post discarded (flood). Also shown for a blocked word/link, on purpose - keep it generic.',
	'simple_spam'      => 'New-thread question not answered.',
	'spam'             => 'Request looks automated; post discarded.',
	'too_many_threads' => 'Hourly new-thread limit reached.',
	'locked'           => 'Reply to a locked thread.',
	'unoriginal'       => 'Duplicate / unoriginal content.',
	'toomanylinks'     => 'Too many links in a post.',
	'toomanycites'     => 'Too many cites (>>) in a post.',
	'toomanycross'     => 'Too many cross-board links.',
	'maxsize'          => 'Uploaded file too big.',
	'fileext'          => 'Unsupported image format.',
	'nonexistant'      => 'Thread does not exist.',
	'darknet_link'     => 'Link to a darknet posted.',
	'tor_blocked'      => 'Access over Tor refused.',
	'i2p_blocked'      => 'Access over I2P refused.',
];

// Decoded [['reason'=>,'length'=>], ...] ban-reason presets from the DB, or [].
function imgboard_ban_reasons_list(): array {
	try {
		$raw = imgboard_setting_get('ban_reasons', '');
	} catch (\Throwable $e) {
		return [];
	}
	if ($raw === '') return [];
	$data = json_decode($raw, true);
	if (!is_array($data)) return [];
	$out = [];
	foreach ($data as $it) {
		if (!is_array($it) || !isset($it['reason'])) continue;
		$reason = trim((string)$it['reason']);
		if ($reason === '') continue;
		$out[] = ['reason' => $reason, 'length' => trim((string)($it['length'] ?? ''))];
	}
	return $out;
}

// Render the presets as "length | reason" lines for the edit textarea.
function imgboard_ban_reasons_text(): string {
	$lines = [];
	foreach (imgboard_ban_reasons_list() as $it) {
		$len = ($it['length'] !== '') ? $it['length'] : '-';
		$lines[] = $len . ' | ' . $it['reason'];
	}
	return implode("\n", $lines);
}

// Parse the textarea back into [['reason'=>,'length'=>], ...]. Each non-empty line
// is "length | reason"; a leading "-" or blank length means a permanent ban; a line
// with no "|" is all reason (permanent).
function imgboard_ban_reasons_parse(string $text): array {
	$out = [];
	foreach (preg_split('/[\r\n]+/', $text) as $line) {
		$line = trim($line);
		if ($line === '') continue;
		if (strpos($line, '|') !== false) {
			[$len, $reason] = explode('|', $line, 2);
			$len = trim($len);
			$reason = trim($reason);
			if ($len === '-') $len = '';
		} else {
			$len = '';
			$reason = $line;
		}
		if ($reason === '') continue;
		$out[] = ['reason' => mb_substr($reason, 0, 300), 'length' => mb_substr($len, 0, 32)];
	}
	return $out;
}

// Decoded {key:value} message overrides from the DB, limited to allowed, safe keys.
function imgboard_error_overrides_list(): array {
	try {
		$raw = imgboard_setting_get('error_overrides', '');
	} catch (\Throwable $e) {
		return [];
	}
	if ($raw === '') return [];
	$data = json_decode($raw, true);
	if (!is_array($data)) return [];
	$out = [];
	foreach ($data as $k => $v) {
		if (!isset(IMGBOARD_EDITABLE_MESSAGES[$k])) continue;
		$v = trim((string)$v);
		if ($v === '' || strpos($v, '%') !== false) continue; // safety: never a format token
		$out[$k] = $v;
	}
	return $out;
}

// Apply DB presets onto $config['premade_ban_reasons'] (from instance-config).
function imgboard_apply_ban_reasons(): void {
	global $config;
	try {
		$list = imgboard_ban_reasons_list();
		if ($list) $config['premade_ban_reasons'] = $list;
	} catch (\Throwable $e) {
		// DB not ready during an early config load - keep the config default.
	}
}

// Apply DB message overrides onto $config['error'] (from instance-config).
function imgboard_apply_error_overrides(): void {
	global $config;
	try {
		foreach (imgboard_error_overrides_list() as $k => $v) {
			$config['error'][$k] = imgboard_sanitize_html($v); // printed as HTML on every error page
		}
	} catch (\Throwable $e) {
		// DB not ready during an early config load - keep the config defaults.
	}
}

// ?/reasons - edit the predefined ban reasons and the curated visitor messages.
function mod_reasons(Context $ctx) {
	global $mod, $config;
	if (!hasPermission($config['mod']['edit_pages_content']))
		error($config['error']['noaccess']);

	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		$reasons = imgboard_ban_reasons_parse((string)($_POST['reasons'] ?? ''));
		imgboard_setting_set('ban_reasons', $reasons ? json_encode($reasons) : '');

		$overrides = [];
		$msgs = (array)($_POST['msg'] ?? []);
		foreach (IMGBOARD_EDITABLE_MESSAGES as $k => $_label) {
			$v = is_string($msgs[$k] ?? null) ? trim($msgs[$k]) : '';
			if ($v === '') continue;                   // blank = fall back to the config default
			if (strpos($v, '%') !== false) continue;   // reject format tokens, keep it safe
			$overrides[$k] = mb_substr($v, 0, 500);
		}
		imgboard_setting_set('error_overrides', $overrides ? json_encode($overrides) : '');

		modLog('Updated predefined ban reasons / visitor messages');
		header('Location: ?/' . imgboard_mod_ext('reasons'), true, $config['redirect_http']);
		return;
	}

	$overrides = imgboard_error_overrides_list();
	$messages = [];
	foreach (IMGBOARD_EDITABLE_MESSAGES as $k => $label) {
		$messages[] = [
			'key'      => $k,
			'label'    => $label,
			'default'  => $config['error'][$k] ?? '',
			'override' => $overrides[$k] ?? '',
		];
	}

	echo mod_page(_('Reasons & messages'), 'mod/reasons.html', [
		'reasons_text'  => imgboard_ban_reasons_text(),
		'reasons_count' => count(imgboard_ban_reasons_list()),
		'messages'      => $messages,
		'token'         => make_secure_link_token('reasons'),
	], $mod);
}

// ?/role-guide - a staffer re-sends their own role guide on demand, or turns the
// automatic (on-update) delivery on/off for themselves. Anyone whose real rank has a
// guide may use it; the guide is about and addressed to the viewer only.
function mod_roleguide(Context $ctx) {
	global $mod, $config;
	$id   = (int)($mod['id'] ?? 0);
	$type = (int)($mod['real_type'] ?? $mod['type'] ?? 0);
	if (!$id || !in_array($type, IMGBOARD_ROLE_RANKS, true))
		error($config['error']['noaccess']);

	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		if (isset($_POST['send_now'])) {
			imgboard_send_role_guide_pm($id, $type);
			// Mark the current guide as delivered so the next mod.php load doesn't send a
			// duplicate automatically right after.
			imgboard_setting_set('role_guide_' . $id, $type . ':' . IMGBOARD_ROLE_GUIDE_VERSION);
		} else {
			imgboard_setting_set('roleguide_optout_' . $id, !empty($_POST['optout']) ? '1' : '');
		}
		header('Location: ?/' . imgboard_mod_ext('role-guide'), true, $config['redirect_http']);
		return;
	}

	echo mod_page(_('Role guide'), 'mod/roleguide.html', [
		'role'    => array_search($type, IMGBOARD_ROLE_RANKS, true),
		'version' => IMGBOARD_ROLE_GUIDE_VERSION,
		'optout'  => imgboard_roleguide_optout($id),
		'token'   => make_secure_link_token('role-guide'),
	], $mod);
}

// The options the new/edit board forms read. Display options are set on ?/boards only.
function imgboard_board_options_get(string $uri): array {
	return [
		'ppa'       => imgboard_ppa_enabled($uri),
		'pass_only' => function_exists('imgboard_is_pass_board') && imgboard_is_pass_board($uri),
	];
}

// Is this a country-flag board? Cached per request: it is asked once per post while pages render.
function imgboard_flag_board($uri): bool {
	static $cache = [];
	$uri = (string)$uri;
	if ($uri === '') return false;
	if (!isset($cache[$uri])) {
		$cache[$uri] = imgboard_setting_get('board_' . $uri . '_country_flags', '0') === '1';
	}
	return $cache[$uri];
}

// Save them from a submitted board form. Only for staff who may edit board names.
function imgboard_board_options_save(string $uri, array $post): void {
	global $config;
	if (!hasPermission($config['mod']['edit_board_names'])) return;

	// Post Pending approval is a separate (ppa_toggle) permission and lives in the
	// shared ppa_boards list, so handle it here only when the saver may toggle it.
	if (isset($post['opt_ppa_present']) && hasPermission($config['mod']['ppa_toggle'] ?? 30)) {
		$all  = array_column(listBoards(), 'uri');
		$list = imgboard_setting_get('ppa', '0') === '1' ? $all : imgboard_ppa_boards();
		if (imgboard_setting_get('ppa', '0') === '1') { imgboard_setting_set('ppa', '0'); } // retire the sitewide switch
		$want = isset($post['opt_ppa']);
		$had  = in_array($uri, $list, true);
		$list = $want ? array_merge($list, [$uri]) : array_values(array_diff($list, [$uri]));
		imgboard_setting_set('ppa_boards', implode(',', array_values(array_unique($list))));
		if ($want !== $had) {
			modLog('Turned Post Pending approval ' . ($want ? 'ON' : 'OFF') . ' for /' . $uri . '/', $uri);
		}
	}

	// Pass-only posting (admin_passes, Manager+).
	if (isset($post['opt_pass_only_present']) && function_exists('imgboard_pass_board_set')
			&& hasPermission($config['mod']['admin_passes'] ?? 30)) {
		$want = isset($post['opt_pass_only']);
		if (imgboard_pass_board_set($uri, $want)) {
			modLog('Turned pass-only posting ' . ($want ? 'ON' : 'OFF') . ' for /' . $uri . '/', $uri);
		}
	}
}

// Rebuild a board's static pages so the post/reply forms reflect the new
// name-field setting immediately.
function imgboard_rebuild_board(string $uri): void {
	global $config, $board;
	$board = null; // openBoard() would otherwise keep the settings loaded before the save
	if (!openBoard($uri)) {
		return;
	}
	$config['try_smarter'] = false;
	// buildIndex() skips pages whose threads did not change, but the form above them did.
	for ($page = 1; $page <= $config['max_pages']; $page++) cache::delete('_index_hashed_' . $uri . '_' . $page);
	buildIndex();
	Vichan\Functions\Theme\rebuild_themes('post-thread', $uri); // the catalog has the form too
	$q = query(sprintf("SELECT `id` FROM ``posts_%s`` WHERE `thread` IS NULL", $uri));
	if ($q) {
		while ($t = $q->fetch(PDO::FETCH_ASSOC)) {
			openBoard($uri);
			buildThread($t['id']);
		}
	}
}

function mod_boards(Context $ctx) {
	global $mod, $config;
	if (!hasPermission($config['mod']['edit_board_names']))
		error($config['error']['noaccess']);

	$saved = false;
	if (isset($_POST['save'])) {
		foreach (listBoards() as $b) {
			$uri = $b['uri'];
			$nf  = isset($_POST['name_field_' . $uri]) ? '1' : '0';
			$an  = isset($_POST['anon_name_' . $uri]) ? trim($_POST['anon_name_' . $uri]) : '';
			$cf  = isset($_POST['country_flags_' . $uri]) ? '1' : '0';
			$pid = isset($_POST['poster_ids_' . $uri]) ? '1' : '0';
			imgboard_setting_set('board_' . $uri . '_name_field', $nf);
			imgboard_setting_set('board_' . $uri . '_anon_name', $an);
			imgboard_setting_set('board_' . $uri . '_country_flags', $cf);
			imgboard_setting_set('board_' . $uri . '_poster_ids', $pid);
			$opts = array_filter(array_keys(imgboard_thread_opt_choices()), fn($o) => isset($_POST['opt_' . $o . '_' . $uri]));
			imgboard_setting_set('board_' . $uri . '_thread_opts', implode(',', $opts));
			imgboard_rebuild_board($uri);
		}
		modLog('Updated board settings');
		$saved = true;
	}

	$boards = [];
	foreach (listBoards() as $b) {
		$boards[] = [
			'uri'           => $b['uri'],
			'title'         => $b['title'],
			'name_field'    => imgboard_setting_get('board_' . $b['uri'] . '_name_field', '0') === '1',
			'anon_name'     => imgboard_setting_get('board_' . $b['uri'] . '_anon_name', ''),
			'country_flags' => imgboard_setting_get('board_' . $b['uri'] . '_country_flags', '0') === '1',
			'poster_ids'    => imgboard_setting_get('board_' . $b['uri'] . '_poster_ids', '0') === '1',
			'thread_opts'   => explode(',', imgboard_setting_get('board_' . $b['uri'] . '_thread_opts', '')),
		];
	}

	echo mod_page('Boards', 'mod/boards.html', [
		'choices'      => imgboard_thread_opt_choices(),
		'boards'       => $boards,
		'default_anon' => is_array($config['anonymous']) ? implode(', ', $config['anonymous']) : $config['anonymous'],
		'saved'        => $saved,
		'token'        => make_secure_link_token('boards'),
	], $mod);
}

/* ----------------------------------------------------------------------- *
 *  Nameroll (?/nameroll)
 *
 *  A list of names (one per line, imgboard_settings 'nameroll'). Each anonymous post on a
 *  public board WITHOUT a name field gets a random name from it, unless the post contains
 *  a ">" anywhere. Staff posts and staff boards are never rolled. Empty list = off.
 * ----------------------------------------------------------------------- */

const IMGBOARD_NAMEROLL_MAX_LEN     = 35;   // vichan's own name length limit
const IMGBOARD_NAMEROLL_MAX_ENTRIES = 500;

// Text -> clean list of names: one per line, blanks and repeats dropped, control characters
// and '#' (tripcode marker) removed, each cut to the name limit.
function imgboard_nameroll_parse(string $text): array {
	$names = [];
	foreach (preg_split('/\R/u', $text) as $line) {
		$n = preg_replace('/[\x00-\x1f\x7f#]+/u', '', $line);
		$n = trim(preg_replace('/\s+/u', ' ', (string)$n));
		$n = mb_substr($n, 0, IMGBOARD_NAMEROLL_MAX_LEN);
		if ($n !== '' && !in_array($n, $names, true)) $names[] = $n;
		if (count($names) >= IMGBOARD_NAMEROLL_MAX_ENTRIES) break;
	}
	return $names;
}

// The name to give this post, or null to leave the normal name alone.
function imgboard_nameroll_pick(string $body, string $board_uri): ?string {
	if (strpos($body, '>') !== false) return null;            // ">" anywhere opts out
	if (function_exists('imgboard_is_staff_board') && imgboard_is_staff_board($board_uri)) return null;
	$names = imgboard_nameroll_parse((string)imgboard_setting_get('nameroll', ''));
	return $names ? $names[random_int(0, count($names) - 1)] : null;
}

function mod_nameroll(Context $ctx) {
	global $mod, $config;
	if (!hasPermission($config['mod']['edit_board_names']))
		error($config['error']['noaccess']);

	$saved = false;
	if (isset($_POST['save'])) {
		$list = imgboard_nameroll_parse((string)($_POST['names'] ?? ''));
		imgboard_setting_set('nameroll', implode("\n", $list));
		modLog('Updated the nameroll (' . count($list) . ' names)');
		$saved = true;
	}

	$current = imgboard_nameroll_parse((string)imgboard_setting_get('nameroll', ''));
	echo mod_page('Nameroll', 'mod/nameroll.html', [
		'names'       => implode("\n", $current),
		'count'       => count($current),
		'saved'       => $saved,
		'max_len'     => IMGBOARD_NAMEROLL_MAX_LEN,
		'max_entries' => IMGBOARD_NAMEROLL_MAX_ENTRIES,
		'token'       => make_secure_link_token('nameroll'),
	], $mod);
}

/* ----------------------------------------------------------------------- *
 *  Enforcement (called from post.php)
 * ----------------------------------------------------------------------- */

/* ----------------------------------------------------------------------- *
 *  Cloudflare Turnstile (new-thread captcha)
 *
 *  Keys come from the environment (set in inc/instance-config.php). When both
 *  are present the widget is shown on the new-thread form and verified in
 *  post.php for OPs only.
 * ----------------------------------------------------------------------- */

// True for requests that arrived through the Tor/I2P front door (docker/nginx/onion.conf).
// nginx sets IMGBOARD_HS itself and only trusts the marker from 127.0.0.1, so a clearnet
// client cannot fake it. Those pages run with no JavaScript, so they use the image
// captcha instead of Turnstile.
function imgboard_is_hs(): bool {
	return ($_SERVER['IMGBOARD_HS'] ?? '0') === '1';
}

// Label for a stored poster IP that is a hidden-service pseudo-address (set by
// docker/nginx/onion.conf): Tor uses fdd0::/16, I2P uses fdd1::/16.
function imgboard_hs_label($ip): string {
	$ip = strtolower((string)$ip);
	if (strncmp($ip, 'fdd0:', 5) === 0) return 'Tor';
	if (strncmp($ip, 'fdd1:', 5) === 0) return 'I2P';
	return '';
}

function imgboard_turnstile_enabled(): bool {
	global $config;
	if (imgboard_is_hs()) return false;
	return !empty($config['imgboard_turnstile']['sitekey'])
		&& !empty($config['imgboard_turnstile']['secret']);
}

function imgboard_turnstile_verify(string $token, ?string $ip): bool {
	global $config;
	$secret = $config['imgboard_turnstile']['secret'] ?? '';
	if ($secret === '' || $token === '') {
		return false;
	}
	$post = http_build_query([
		'secret'   => $secret,
		'response' => $token,
		'remoteip' => $ip ?? '',
	]);
	$ctx = stream_context_create(['http' => [
		'method'        => 'POST',
		'header'        => "Content-Type: application/x-www-form-urlencoded\r\n",
		'content'       => $post,
		'timeout'       => 5,
		'ignore_errors' => true,
	]]);
	$raw = @file_get_contents('https://challenges.cloudflare.com/turnstile/v0/siteverify', false, $ctx);
	if ($raw === false) {
		return false; // network failure: fail closed for OPs
	}
	$data = json_decode($raw, true);
	return is_array($data) && !empty($data['success']);
}

/* ----------------------------------------------------------------------- *
 *  VPN / proxy detection (mod indicator next to the IP)
 *
 *  Uses proxycheck.io. Results are cached per IP in imgboard_vpn_cache so each
 *  address is looked up at most once per TTL. Toggle with $config['imgboard_vpn']
 *  (set in inc/instance-config.php); an optional API key raises the free quota.
 *  NOTE: this sends the poster's IP to proxycheck.io.
 * ----------------------------------------------------------------------- */

function imgboard_vpn_cache_table(): string {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_vpn_cache`` (
		`ip` varchar(45) CHARACTER SET ascii NOT NULL,
		`is_vpn` tinyint(1) NOT NULL DEFAULT 0,
		`time` int(11) NOT NULL,
		PRIMARY KEY (`ip`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());
	return 'imgboard_vpn_cache';
}

function imgboard_ip_is_vpn(string $ip): bool {
	global $config;
	if (empty($config['imgboard_vpn']['enabled']) || $ip === '') {
		return false;
	}
	// Never flag private / loopback addresses.
	if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
		return false;
	}

	$ttl = (int)($config['imgboard_vpn']['ttl'] ?? 604800); // 7 days
	imgboard_vpn_cache_table();
	$q = prepare("SELECT `is_vpn`, `time` FROM ``imgboard_vpn_cache`` WHERE `ip` = :ip");
	$q->bindValue(':ip', $ip);
	$q->execute() or error(db_error($q));
	if ($r = $q->fetch(PDO::FETCH_ASSOC)) {
		if ((time() - (int)$r['time']) < $ttl) {
			return (bool)$r['is_vpn'];
		}
	}

	$is_vpn = imgboard_vpn_lookup($ip);
	// No answer (the service is down, or today's lookups are used up) is not an answer: ask again in ten minutes.
	$time = $is_vpn === null ? time() - $ttl + 600 : time();
	$is_vpn = (int)($is_vpn ?? $r['is_vpn'] ?? 0);
	$ins = prepare("REPLACE INTO ``imgboard_vpn_cache`` (`ip`, `is_vpn`, `time`) VALUES (:ip, :v, :t)");
	$ins->bindValue(':ip', $ip);
	$ins->bindValue(':v', $is_vpn, PDO::PARAM_INT);
	$ins->bindValue(':t', $time, PDO::PARAM_INT);
	$ins->execute() or error(db_error($ins));
	return (bool)$is_vpn;
}

/* ----------------------------------------------------------------------- *
 *  StopForumSpam (stopforumspam.com): is this IP a known spammer/abuser?
 *  Free API, no key. Cached per IP (imgboard_sfs_cache). Shown on the mod IP
 *  page beside the address. Toggle with $config['imgboard_sfs'].
 * ----------------------------------------------------------------------- */

function imgboard_sfs_cache_table(): string {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_sfs_cache`` (
		`ip` varchar(45) CHARACTER SET ascii NOT NULL,
		`listed` tinyint(1) NOT NULL DEFAULT 0,
		`confidence` float DEFAULT NULL,
		`frequency` int(11) NOT NULL DEFAULT 0,
		`time` int(11) NOT NULL,
		PRIMARY KEY (`ip`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());
	return 'imgboard_sfs_cache';
}

// ['listed'=>bool, 'confidence'=>?float, 'frequency'=>int]. Cached; off unless enabled.
function imgboard_ip_sfs(string $ip): array {
	global $config;
	$out = ['listed' => false, 'confidence' => null, 'frequency' => 0];
	if (empty($config['imgboard_sfs']['enabled']) || $ip === '') return $out;
	if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return $out;

	$ttl = (int)($config['imgboard_sfs']['ttl'] ?? 86400);
	imgboard_sfs_cache_table();
	$q = prepare("SELECT `listed`,`confidence`,`frequency`,`time` FROM ``imgboard_sfs_cache`` WHERE `ip` = :ip");
	$q->bindValue(':ip', $ip);
	$q->execute() or error(db_error($q));
	if ($r = $q->fetch(PDO::FETCH_ASSOC)) {
		if ((time() - (int)$r['time']) < $ttl) {
			return ['listed' => (bool)$r['listed'], 'confidence' => $r['confidence'] !== null ? (float)$r['confidence'] : null, 'frequency' => (int)$r['frequency']];
		}
	}
	if (imgboard_service_paused('sfs')) return $out;
	$res = imgboard_sfs_lookup($ip);
	if ($res === null) { // no answer: nobody is blocked for it, and it is asked again soon
		imgboard_service_pause('sfs', 60);
		return $out;
	}
	$ins = prepare("REPLACE INTO ``imgboard_sfs_cache`` (`ip`,`listed`,`confidence`,`frequency`,`time`) VALUES (:ip,:l,:c,:f,:t)");
	$ins->bindValue(':ip', $ip);
	$ins->bindValue(':l', $res['listed'] ? 1 : 0, PDO::PARAM_INT);
	$ins->bindValue(':c', $res['confidence'], $res['confidence'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
	$ins->bindValue(':f', (int)$res['frequency'], PDO::PARAM_INT);
	$ins->bindValue(':t', time(), PDO::PARAM_INT);
	$ins->execute() or error(db_error($ins));
	return $res;
}

// Null when the service did not give a usable answer.
function imgboard_sfs_lookup(string $ip): ?array {
	global $config;
	$out = ['listed' => false, 'confidence' => null, 'frequency' => 0];
	$api = $config['imgboard_api_urls']['sfs'] ?? 'https://api.stopforumspam.org/api';
	list(, $raw) = imgboard_api_request('GET', $api . '?ip=' . rawurlencode($ip) . '&json');
	$data = json_decode($raw, true);
	if (!is_array($data) || !isset($data['ip']) || !is_array($data['ip'])) return null;
	$ipd = $data['ip'];
	$out['listed']     = !empty($ipd['appears']);
	$out['frequency']  = (int)($ipd['frequency'] ?? 0);
	$out['confidence'] = isset($ipd['confidence']) ? (float)$ipd['confidence'] : null;
	return $out;
}

// Cache-only StopForumSpam read for one IP: the stored row if there is one (stale or not),
// otherwise not-listed. Never fires a live lookup, so bulk callers (the whole-table export)
// never flood the API. Mirrors imgboard_fp_network's cache-only approach.
function imgboard_ip_sfs_cache(string $ip): array {
	$out = ['listed' => false, 'confidence' => null, 'frequency' => 0];
	if ($ip === '') return $out;
	try {
		imgboard_sfs_cache_table();
		$q = prepare("SELECT `listed`,`confidence`,`frequency` FROM ``imgboard_sfs_cache`` WHERE `ip` = :ip");
		$q->bindValue(':ip', $ip);
		if ($q->execute() && ($r = $q->fetch(PDO::FETCH_ASSOC))) {
			return ['listed' => (bool)$r['listed'], 'confidence' => $r['confidence'] !== null ? (float)$r['confidence'] : null, 'frequency' => (int)$r['frequency']];
		}
	} catch (\Throwable $e) { /* cache table may not exist yet */ }
	return $out;
}

// The worst StopForumSpam result across a set of IPs, for the fingerprint page (a device
// may have several addresses). Any listed address makes the set listed; `confidence` and
// `frequency` take the strongest hit and `ip` names the address that scored it. Leans on
// imgboard_ip_sfs's per-IP cache; live lookups are capped so a device with many addresses
// never floods the API or stalls the page. Pass $live=false (bulk exports) to read only the
// cache and never fire a live lookup. Returns listed=false when disabled.
function imgboard_sfs_for_ips(array $ips, bool $live = true): array {
	global $config;
	$out = ['listed' => false, 'confidence' => null, 'frequency' => 0, 'ip' => null, 'listed_count' => 0];
	if (empty($config['imgboard_sfs']['enabled'])) return $out;
	$checked = 0;
	foreach ($ips as $ip) {
		$ip = (string)$ip;
		if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) continue;
		if ($live && ++$checked > 12) break; // bound live lookups for devices with many addresses
		$r = $live ? imgboard_ip_sfs($ip) : imgboard_ip_sfs_cache($ip);
		if (empty($r['listed'])) continue;
		$out['listed'] = true;
		$out['listed_count']++;
		$out['frequency'] = max($out['frequency'], (int)$r['frequency']);
		$better = $out['ip'] === null
			|| ($r['confidence'] !== null && ($out['confidence'] === null || $r['confidence'] > $out['confidence']));
		if ($better) { $out['confidence'] = $r['confidence']; $out['ip'] = $ip; }
	}
	return $out;
}

// Trust penalty for a StopForumSpam hit: a listed address is a strong external abuse
// signal, so it drags the device's trust down. Scaled by confidence when known
// (0-100% -> 20-50 points), a flat 30 otherwise. Not listed -> no penalty.
function imgboard_sfs_trust_penalty(array $sfs): int {
	if (empty($sfs['listed'])) return 0;
	$c = $sfs['confidence'] ?? null;
	if ($c === null) return 30;
	return max(20, min(50, (int)round((float)$c * 0.5)));
}

// Live lookup against proxycheck.io: is the IP a proxy/VPN? null = no answer.
function imgboard_vpn_lookup(string $ip): ?bool {
	global $config;
	$key = $config['imgboard_vpn']['api_key'] ?? '';
	$url = 'https://proxycheck.io/v2/' . rawurlencode($ip) . '?vpn=1&risk=1'
		. ($key !== '' ? '&key=' . rawurlencode($key) : '');
	$ctx = stream_context_create(['http' => [
		'method'        => 'GET',
		'timeout'       => 4,
		'ignore_errors' => true,
	]]);
	$raw = @file_get_contents($url, false, $ctx);
	if ($raw === false) {
		return null;
	}
	$data = json_decode($raw, true);
	// "warning" comes with an answer too, for example when the daily limit is near.
	if (!is_array($data) || !in_array($data['status'] ?? '', ['ok', 'warning'], true) || !isset($data[$ip])) {
		return null;
	}
	return (($data[$ip]['proxy'] ?? 'no') === 'yes');
}

function cache_delete_blocklist(string $type): void {
	cache::delete('imgboard_blocklist_' . $type);
}

function imgboard_blocklist_cached(string $type): array {
	$key = 'imgboard_blocklist_' . $type;
	global $config;
	if ($config['cache']['enabled'] && ($v = cache::get($key)) !== false) {
		return $v;
	}
	$v = imgboard_blocklist_active($type);
	if ($config['cache']['enabled']) {
		cache::set($key, $v);
	}
	return $v;
}

// If the body contains an active blocked word or link, return the error
// message to show; otherwise null. (The caller cleans up any upload first.)
// Canonical form of a link, so one blocked link is caught however it is written: scheme,
// www., case, percent-encoding (incl. double), HTML entities, zero-width / direction-override
// characters, inserted spaces, "(dot)"-style obfuscation and a trailing slash are all removed.
// Full evasion is an arms race; this defeats the common dodges.
// shortcut: host+path canonicalisation only; does not resolve URL shorteners/redirectors.
function imgboard_link_canon(string $s): string {
	$s = mb_strtolower(trim(imgboard_deobfuscate($s)), 'UTF-8');
	$s = preg_replace('~^[a-z][a-z0-9+.\-]*:~', '', $s);   // strip scheme
	$s = preg_replace('~^/+~', '', $s);                    // strip leading //
	$s = preg_replace('~^www\.~', '', $s);                 // strip www.
	$s = str_replace(' ', '', $s);                         // links never contain real spaces
	return rtrim($s, "/.\t\r\n");
}

// Canonical forms of a word for bypass-resistant matching: [stripped, squeezed].
// `stripped` removes zero-width / direction / combining marks and lowercases;
// `squeezed` additionally drops every non-alphanumeric, so "b a d", "b.a.d",
// "b-a-d" and zero-width-split variants all reduce to "bad". Accepts over-blocking.
const IMGBOARD_LOOKALIKES = [
	'а' => 'a', 'в' => 'b', 'с' => 'c', 'ԁ' => 'd', 'е' => 'e', 'һ' => 'h', 'і' => 'i', 'ј' => 'j', 'к' => 'k', 'м' => 'm',
	'о' => 'o', 'р' => 'p', 'ԛ' => 'q', 'ѕ' => 's', 'т' => 't', 'ѵ' => 'v', 'ԝ' => 'w', 'х' => 'x', 'у' => 'y',
	'α' => 'a', 'ε' => 'e', 'ι' => 'i', 'κ' => 'k', 'ν' => 'v', 'ο' => 'o', 'ρ' => 'p', 'τ' => 't', 'υ' => 'u', 'χ' => 'x',
];
function imgboard_word_canon(string $s): array {
	$s = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}\x{FEFF}\x{00AD}\x{180E}]/u', '', $s);
	// Splits "é" into e + accent, and turns styled letters (bold, circled, full-width) into plain ones.
	if (class_exists('Normalizer') && ($n = Normalizer::normalize((string)$s, Normalizer::FORM_KD)) !== false) $s = $n;
	$s = preg_replace('/\p{M}+/u', '', (string)$s);
	$stripped = mb_strtolower((string)$s, 'UTF-8');
	// Cyrillic and Greek letters that look Latin, but only in words that also hold Latin letters:
	// real Russian or Greek text is left as it is.
	$stripped = (string)preg_replace_callback('/[\p{L}\p{N}]+/u', static fn($m) =>
		preg_match('/[a-z]/', $m[0]) && preg_match('/[\p{Cyrillic}\p{Greek}]/u', $m[0]) ? strtr($m[0], IMGBOARD_LOOKALIKES) : $m[0], $stripped);
	$squeezed = (string)preg_replace('/[^a-z0-9]+/u', '', $stripped);
	return [$stripped, $squeezed];
}

// Only the text a writer spelled out one character at a time ("b a d", "b.a.d"), each run
// joined; whole words are never glued together. Runs are separated by newlines.
function imgboard_spelled_out(string $s): string {
	$runs = [''];
	foreach (preg_split('/[^\p{L}\p{N}]+/u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
		if (mb_strlen($token) === 1) { $runs[count($runs) - 1] .= $token; }
		elseif (end($runs) !== '') { $runs[] = ''; }
	}
	return implode("\n", $runs);
}

// Pure core: does the body contain an active blocked word or link? Returns the error
// to show, else null. Takes the lists explicitly so it is unit-testable without the DB.
//   Default (what gets REJECTED, over-blocks on purpose): words match on the stripped body
//   or with all spacing/punctuation removed (imgboard_word_canon); links match anywhere in
//   a detected link or in the whole body canon (imgboard_link_canon).
//   $strict (what is clear enough to AUTO-BAN): words must appear as written or be spelled
//   out letter by letter; a blocked link must be a whole name inside a detected link, so
//   blocking "t.co" never bans someone for "reddit.com".
function imgboard_blocklist_match_core(string $body_nomarkup, array $words, array $links, bool $strict = false): ?string {
	list($body_stripped, $body_squeezed) = imgboard_word_canon($body_nomarkup);
	$joined = $strict ? imgboard_spelled_out($body_stripped) : $body_squeezed;
	foreach ($words as $w) {
		if ($w === '') continue;
		list($ws, $wsq) = imgboard_word_canon((string)$w);
		if ($ws !== '' && mb_stripos($body_stripped, $ws) !== false) {
			return 'Your post contains a blocked word.';
		}
		// a squeezed word under 2 characters would match everything
		if (strlen($wsq) >= 2 && strpos($joined, $wsq) !== false) {
			return 'Your post contains a blocked word.';
		}
	}
	if ($links) {
		$candidates = $strict ? [] : [imgboard_link_canon($body_nomarkup)];
		foreach (imgboard_detect_links($body_nomarkup) as $u) { $candidates[] = imgboard_link_canon($u); }
		foreach ($links as $l) {
			$lc = imgboard_link_canon((string)$l);
			if ($lc === '') continue;
			foreach ($candidates as $c) {
				$hit = $strict
					? preg_match('~(?:^|[./@])' . preg_quote($lc, '~') . '(?:$|[/?#:])~u', $c) === 1
					: ($c !== '' && mb_strpos($c, $lc) !== false);
				if ($hit) {
					return 'Your post contains a blocked link.';
				}
			}
		}
	}
	return null;
}

// The same check over everything a post shows: body, subject, name, email, embed, poll, filenames.
function imgboard_blocklist_match_post(array $post, bool $strict = false): ?string {
	$parts = array_merge([(string)($post['body_nomarkup'] ?? ''), (string)($post['embed'] ?? '')], imgboard_post_text_parts($post));
	foreach (array_filter($parts, 'strlen') as $part) {
		if (($error = imgboard_blocklist_match($part, $strict)) !== null) return $error;
	}
	return null;
}

// Return the error to show if the post body contains an active blocked word or link,
// else null. Thin wrapper over imgboard_blocklist_match_core with the cached lists.
function imgboard_blocklist_match(string $body_nomarkup, bool $strict = false): ?string {
	return imgboard_blocklist_match_core(
		$body_nomarkup,
		imgboard_blocklist_cached('words'),
		imgboard_blocklist_cached('links'),
		$strict
	);
}

// Does this post contain a blocked LINK (independent of any blocked word)? Lets the caller
// strip the link from the copy it archives for staff even when a word match fired first.
function imgboard_blocklist_post_has_link(array $post): bool {
	$links = imgboard_blocklist_cached('links');
	if (!$links) return false;
	$parts = array_merge([(string)($post['body_nomarkup'] ?? ''), (string)($post['embed'] ?? '')], imgboard_post_text_parts($post));
	foreach (array_filter($parts, 'strlen') as $part) {
		if (imgboard_blocklist_match_core($part, [], $links, false) !== null) return true;
	}
	return false;
}

// Return $post with every blocked link scrubbed from the text staff would see in the
// deleted-posts archive, replaced with a marker; words are left as written. If an obfuscated
// blocked link survives the per-link pass, the body is withheld rather than archived, since a
// blocked link may point at illegal content.
function imgboard_blocklist_redact_links(array $post): array {
	$links = imgboard_blocklist_cached('links');
	if (!$links) return $post;
	$canon = array_values(array_filter(array_map('imgboard_link_canon', $links), 'strlen'));
	if (!$canon) return $post;
	$marker = '[blocked link removed]';
	foreach (['body', 'body_nomarkup', 'subject', 'name', 'email', 'embed'] as $f) {
		if (!isset($post[$f]) || !is_string($post[$f]) || $post[$f] === '') continue;
		foreach (imgboard_detect_links($post[$f]) as $u) {
			$c = imgboard_link_canon($u);
			if ($c === '') continue;
			foreach ($canon as $lc) {
				if (mb_strpos($c, $lc) !== false) { $post[$f] = str_replace($u, $marker, $post[$f]); break; }
			}
		}
	}
	// Safety net: a blocked link still showing in either stored copy (obfuscated past the
	// per-link pass) means the body is withheld entirely rather than archived.
	$residual = (string)($post['body_nomarkup'] ?? '') . "\n" . (string)($post['body'] ?? '');
	if (trim($residual) !== '' && imgboard_blocklist_match_core($residual, [], $links, false) !== null) {
		$post['body'] = $marker;
		$post['body_nomarkup'] = $marker;
	}
	return $post;
}

/* ----------------------------------------------------------------------- *
 *  Fingerprint history
 *
 *  imgboard_fp keeps one summary row per (fingerprint, cookie, IP) and each visit
 *  overwrites it. imgboard_fp_log keeps everything as it arrived, append-only: the
 *  collector's whole payload and every request header, from page loads (fp.php) and
 *  from posts (post.php, which also covers visitors without JavaScript).
 * ----------------------------------------------------------------------- */
// shortcut: fixed caps on page-load records; only the newest are kept, which bounds the disk
// a stranger can fill to a few GB. Raise the KEEP numbers for a busy site with more disk.
const IMGBOARD_FP_LOG_IP_PER_HOUR   = 120;
const IMGBOARD_FP_LOG_SITE_PER_HOUR = 5000;
const IMGBOARD_FP_MAX_BYTES         = 524288; // largest page-visit report accepted (512 KiB)
const IMGBOARD_FP_LOG_KEEP          = 10000;  // page-visit history rows kept
const IMGBOARD_FP_KEEP              = 20000;  // per-visitor summary rows kept

// Delete the oldest page-visit data beyond the caps. History written by actual posts is
// never touched. Works in batches so one request never does a huge delete.
function imgboard_fp_prune(int $keep_log = IMGBOARD_FP_LOG_KEEP, int $keep_fp = IMGBOARD_FP_KEEP): void {
	try {
		imgboard_fp_log_table();
		foreach ([
			[ '``imgboard_fp_log``', "WHERE `source` = 'fp'", '`id`', $keep_log ],
			[ '``imgboard_fp``', '', '`last_seen`, `id`', $keep_fp ],
		] as list($table, $where, $order, $keep)) {
			$count = query("SELECT COUNT(*) FROM $table $where");
			if (!$count) continue;
			$excess = min(5000, (int)$count->fetchColumn() - $keep);
			if ($excess > 0) query("DELETE FROM $table $where ORDER BY $order LIMIT " . (int)$excess);
		}
		// signals of devices no longer on record; a banned device keeps its own
		imgboard_fp_sig_table();
		imgboard_fp_ban_ids_table();
		query("DELETE FROM ``imgboard_fp_sig`` WHERE `grp` = 'voices' AND `subhash` = '" . IMGBOARD_FP_NO_VOICES . "'");
		query("DELETE s FROM ``imgboard_fp_sig`` s
			LEFT JOIN ``imgboard_fp`` f ON f.`stable_hash` = s.`stable_hash`
			LEFT JOIN ``imgboard_fp_ban_ids`` b ON b.`device` = s.`stable_hash`
			WHERE f.`id` IS NULL AND b.`ban_id` IS NULL AND s.`last_seen` < " . (time() - 86400));
	} catch (\Throwable $e) {
		error_log('fingerprint pruning failed: ' . $e->getMessage());
	}
}

function imgboard_fp_log_table(): string {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_fp_log`` (
		`id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		`time` int(11) NOT NULL,
		`source` varchar(8) CHARACTER SET ascii NOT NULL,
		`ip` varchar(45) CHARACTER SET ascii NOT NULL DEFAULT '',
		`cookie_id` varchar(64) CHARACTER SET ascii NOT NULL DEFAULT '',
		`hwid` varchar(64) CHARACTER SET ascii NOT NULL DEFAULT '',
		`fp_hash` varchar(32) CHARACTER SET ascii NOT NULL DEFAULT '',
		`stable_hash` varchar(32) CHARACTER SET ascii NOT NULL DEFAULT '',
		`board` varchar(120) NOT NULL DEFAULT '',
		`headers` mediumtext,
		`payload` mediumtext,
		PRIMARY KEY (`id`),
		KEY `k_ip_time` (`ip`,`time`),
		KEY `k_stable` (`stable_hash`),
		KEY `k_fp` (`fp_hash`),
		KEY `k_cookie` (`cookie_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	return 'imgboard_fp_log';
}

/* ----------------------------------------------------------------------- *
 *  Fingerprint payload encryption at rest
 *
 *  The stored device/network signals (components, payload, headers) are
 *  sensitive -- they can include installed fonts/extensions, device
 *  identifiers, and full request headers. Encrypting them with authenticated
 *  AES-256-GCM means a leaked DB dump, a stolen backup, or an SQL-injection
 *  read yields ciphertext, not a visitor's device profile. The key is derived
 *  from an existing per-install secret, so nothing new needs configuring.
 *  Decryption is backward-compatible: legacy plaintext rows (no "FPE1:" tag)
 *  are returned unchanged, so the table may hold a mix during rollout.
 * ----------------------------------------------------------------------- */
function imgboard_fp_crypt_key(): string {
	global $config;
	static $key = null;
	if ($key !== null) return $key;
	$secret = (string)($config['secure_password_salt'] ?? '') . '|' . (string)($config['cookies']['salt'] ?? '');
	if (trim($secret, '|') === '') return $key = '';
	$key = function_exists('hash_hkdf')
		? hash_hkdf('sha256', $secret, 32, 'imgboard-fp-at-rest-v1')
		: hash('sha256', 'imgboard-fp-at-rest-v1|' . $secret, true);
	return $key;
}

// Encrypt a payload for storage. On any problem (no key, cipher unavailable) returns the
// plaintext unchanged so a write never fails -- storage keeps working, just unencrypted.
function imgboard_fp_encrypt(?string $plain): ?string {
	if ($plain === null || $plain === '') return $plain;
	$key = imgboard_fp_crypt_key();
	if ($key === '' || !function_exists('openssl_encrypt')) return $plain;
	try {
		if (!in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) return $plain;
		$iv = random_bytes(12); $tag = '';
		// Device reports are repetitive JSON: compressed they take about a sixth of the space.
		$small = strlen($plain) > 512 ? gzdeflate($plain, 6) : false;
		$ct = openssl_encrypt($small === false ? $plain : $small, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
		if ($ct === false || $tag === '') return $plain;
		return ($small === false ? 'FPE1:' : 'FPZ1:') . base64_encode($iv . $tag . $ct);
	} catch (\Throwable $e) { return $plain; }
}

// Inverse of imgboard_fp_encrypt. Non-"FPE1:" input is treated as legacy plaintext and
// returned as-is; a tampered/undecryptable token returns '' (never partial plaintext).
function imgboard_fp_decrypt(?string $stored): ?string {
	if ($stored === null || $stored === '') return $stored;
	$packed = strncmp($stored, 'FPZ1:', 5) === 0;
	if (!$packed && strncmp($stored, 'FPE1:', 5) !== 0) return $stored;
	$key = imgboard_fp_crypt_key();
	if ($key === '') return '';
	$blob = base64_decode(substr($stored, 5), true);
	if ($blob === false || strlen($blob) < 29) return '';
	$plain = openssl_decrypt(substr($blob, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($blob, 0, 12), substr($blob, 12, 16));
	if ($packed && $plain !== false) $plain = @gzinflate($plain, 8 * IMGBOARD_FP_MAX_BYTES);
	return $plain === false ? '' : $plain;
}

// Private messages reuse the same at-rest cipher as fingerprint payloads. New PMs are
// stored as an FPE1: token; a legacy plaintext PM passes through decrypt unchanged, so
// there is no backfill or migration -- the existing TEXT `message` column holds the
// ciphertext. Encryption only protects the message at rest (DB dumps, lower-rank DB
// access); who may VIEW a PM is still enforced by the per-PM/master_pm permission checks.
function imgboard_pm_encrypt(?string $s): ?string { return imgboard_fp_encrypt($s); }
function imgboard_pm_decrypt(?string $s): ?string { return imgboard_fp_decrypt($s); }

// Every request header, which together identify a browser. Credentials are never stored.
function imgboard_request_headers(): array {
	$out = [];
	foreach ($_SERVER as $key => $value) {
		if (strncmp($key, 'HTTP_', 5) !== 0 || !is_string($value)) continue;
		$name = str_replace('_', '-', strtolower(substr($key, 5)));
		if (in_array($name, ['cookie', 'authorization', 'proxy-authorization'], true)) continue;
		// staff mod.php addresses carry action tokens
		if ($name === 'referer') $value = preg_replace('~(mod\.php)\?.*~', '$1', $value);
		$out[$name] = mb_convert_encoding($value, 'UTF-8', 'UTF-8');
	}
	foreach (['SERVER_PROTOCOL', 'HTTPS'] as $key) {
		if (!empty($_SERVER[$key])) $out[strtolower($key)] = (string)$_SERVER[$key];
	}
	ksort($out);
	return $out;
}

// Append one record. Never throws: collecting must not break a page or a post.
function imgboard_fp_log(string $source, array $row): void {
	try {
		imgboard_fp_log_table();
		$ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
		$now = time();
		if ($source === 'fp') { // the public sink needs caps; posting has its own flood limits
			$q = prepare("SELECT COUNT(*) FROM ``imgboard_fp_log`` WHERE `ip` = :ip AND `time` > :since AND `source` = 'fp'");
			$q->bindValue(':ip', $ip);
			$q->bindValue(':since', $now - 3600, PDO::PARAM_INT);
			$q->execute();
			if ((int)$q->fetchColumn() >= IMGBOARD_FP_LOG_IP_PER_HOUR) return;
			$q = query("SELECT `time` FROM ``imgboard_fp_log`` WHERE `source` = 'fp' ORDER BY `id` DESC LIMIT 1 OFFSET " . (IMGBOARD_FP_LOG_SITE_PER_HOUR - 1));
			if ($q && (int)$q->fetchColumn() > $now - 3600) return;
		}
		$q = prepare("INSERT INTO ``imgboard_fp_log``
			(`time`, `source`, `ip`, `cookie_id`, `hwid`, `fp_hash`, `stable_hash`, `board`, `headers`, `payload`)
			VALUES (:time, :source, :ip, :cookie_id, :hwid, :fp_hash, :stable_hash, :board, :headers, :payload)");
		$q->bindValue(':time', $now, PDO::PARAM_INT);
		$q->bindValue(':source', $source);
		$q->bindValue(':ip', $ip);
		foreach (['cookie_id', 'hwid', 'fp_hash', 'stable_hash', 'board'] as $field) {
			$q->bindValue(':' . $field, (string)($row[$field] ?? ''));
		}
		$q->bindValue(':headers', imgboard_fp_encrypt(json_encode(imgboard_request_headers(), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)));
		$q->bindValue(':payload', imgboard_fp_encrypt(isset($row['payload']) ? mb_convert_encoding((string)$row['payload'], 'UTF-8', 'UTF-8') : null));
		$q->execute();
	} catch (\Throwable $e) {
		error_log('fingerprint log failed: ' . $e->getMessage());
	}
}

// History rows for a fingerprint hash or cookie id (including the cookies seen with that hash).
function imgboard_fp_history(string $hash, int $limit): array {
	imgboard_fp_log_table();
	$cookies = [$hash => true];
	$q = prepare("SELECT DISTINCT `cookie_id` FROM ``imgboard_fp`` WHERE (`stable_hash` = :h OR `fp_hash` = :h) AND `cookie_id` <> ''");
	$q->bindValue(':h', $hash);
	if ($q->execute()) {
		foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $c) $cookies[$c] = true;
	}
	$in = implode(',', array_map(fn($i) => ":c$i", range(0, count($cookies) - 1)));
	$q = prepare("SELECT * FROM ``imgboard_fp_log`` WHERE `stable_hash` = :h OR `fp_hash` = :h OR `cookie_id` IN ($in) ORDER BY `id` DESC LIMIT :lim");
	$q->bindValue(':h', $hash);
	foreach (array_keys($cookies) as $i => $c) $q->bindValue(":c$i", (string)$c);
	$q->bindValue(':lim', $limit, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	return $q->fetchAll(PDO::FETCH_ASSOC);
}

/* ----------------------------------------------------------------------- *
 *  Fingerprint bans
 *
 *  Identifiers attached to an ordinary ban, so it follows the person to a new
 *  address. A link holds no reason or expiry of its own: it only points at a row in
 *  `bans`, so unbanning, appeals, edits and expiry apply to it automatically.
 *
 *  Three kinds of link:
 *    cookie  the random per-browser id (imgboard_uid). Matches from anywhere.
 *    device  the browser fingerprint (imgboard_fp, DTEG's "stable" hash). Staff bans
 *            store it with net '*' and match anywhere; automatic bans store the
 *            /24 or /64 it was seen on and match only there.
 *    address an exact public IP the fingerprint used (staff bans only).
 *  A staff ban takes every identifier on record for the offender's fingerprint,
 *  staff cookies and addresses excluded. Identical devices share a fingerprint,
 *  so a wide ban can catch them too; lift it at ?/fp-bans. HWID (a header hash)
 *  is never linked. (The old `imgboard_fp_bans` table is no longer read.)
 * ----------------------------------------------------------------------- */
const IMGBOARD_FP_BAN_DEVICE_MAX = 20; // device links one ban can learn
const IMGBOARD_FP_IDENTITY_MAX = 20;   // identifiers of each kind one ban takes

function imgboard_fp_ban_ids_table(): string {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_fp_ban_ids`` (
		`ban_id` int(10) unsigned NOT NULL,
		`cookie_id` varchar(32) CHARACTER SET ascii NOT NULL DEFAULT '',
		`device` varchar(32) CHARACTER SET ascii NOT NULL DEFAULT '',
		`net` varchar(49) CHARACTER SET ascii NOT NULL DEFAULT '',
		`time` int(11) NOT NULL,
		PRIMARY KEY (`ban_id`,`cookie_id`,`device`,`net`),
		KEY `k_cookie` (`cookie_id`),
		KEY `k_device` (`device`,`net`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	return 'imgboard_fp_ban_ids';
}

// The network a device fingerprint is confined to, or '' for addresses that must never
// take part in device matching (private, shared by a mirror or carrier, or not an IP).
function imgboard_net_key(string $ip): string {
	$bin = @inet_pton($ip);
	if ($bin === false) return '';
	if (strlen($bin) === 16 && substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
		$bin = substr($bin, 12); // IPv4-mapped
	}
	if (!filter_var(inet_ntop($bin), FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return '';
	if (strlen($bin) === 4) {
		if (ord($bin[0]) === 100 && (ord($bin[1]) & 0xC0) === 64) return ''; // carrier NAT 100.64/10
		return inet_ntop(substr($bin, 0, 3) . "\0") . '/24';
	}
	if ((ord($bin[0]) & 0xE0) !== 0x20) return ''; // public IPv6 is 2000::/3
	return inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
}

// [cookie id, device fingerprint] from a cookie array; '' for anything malformed.
function imgboard_visitor_ids(array $cookies): array {
	$get = fn(string $name, string $pattern) => (isset($cookies[$name]) && is_string($cookies[$name])
		&& preg_match($pattern, $cookies[$name])) ? $cookies[$name] : '';
	return [ $get('imgboard_uid', '/\A[a-f0-9]{32}\z/'), $get('imgboard_fp', '/\A[a-f0-9]{8,32}\z/') ];
}

// Give this browser its id cookie if it has none. Call before anything that may ban it.
function imgboard_issue_visitor_id(): string {
	list($cookie_id) = imgboard_visitor_ids($_COOKIE);
	if ($cookie_id === '') {
		$cookie_id = bin2hex(random_bytes(16));
		setcookie('imgboard_uid', $cookie_id, [
			'expires'  => time() + 60 * 60 * 24 * 730,
			'path'     => '/',
			'secure'   => \Vichan\Functions\Net\is_connection_secure(true),
			'httponly' => true,
			'samesite' => 'Lax',
		]);
		$_COOKIE['imgboard_uid'] = $cookie_id;
	}
	return $cookie_id;
}

function imgboard_fp_ban_add_link(int $ban_id, string $cookie_id, string $device, string $net): void {
	imgboard_fp_ban_ids_table();
	$q = prepare("INSERT IGNORE INTO ``imgboard_fp_ban_ids`` (`ban_id`,`cookie_id`,`device`,`net`,`time`) VALUES (:b,:c,:d,:n,:t)");
	$q->bindValue(':b', $ban_id, PDO::PARAM_INT);
	$q->bindValue(':c', $cookie_id);
	$q->bindValue(':d', $device);
	$q->bindValue(':n', $net);
	$q->bindValue(':t', time(), PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
}

// Cookie ids and addresses that belong to staff and must never be linked to a ban.
function imgboard_fp_staff_ids(): array {
	$out = [ 'cookies' => [], 'ips' => [] ];
	foreach ([ 'SELECT `cookie_id`, `ip` FROM ``imgboard_staff_fp``', "SELECT `cookie_id`, '' AS `ip` FROM ``imgboard_staff_devices``" ] as $sql) {
		try {
			$q = query($sql);
			foreach ($q ? $q->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
				if ($r['cookie_id'] !== '') $out['cookies'][$r['cookie_id']] = true;
				if ($r['ip'] !== '') $out['ips'][$r['ip']] = true;
			}
		} catch (\Throwable $e) { /* table may not exist yet */ }
	}
	return $out;
}

// Rows (cookie_id, stable_hash, ip) matching a condition on each store, newest first.
// $where uses {hash} for the store's device fingerprint column.
function imgboard_fp_rows(string $where): array {
	$sources = [
		[ '``imgboard_fp``', 'stable_hash', '`last_seen`' ],
		[ '``imgboard_fp_log``', 'stable_hash', '`id`' ],
	];
	foreach (listBoards() as $b) {
		$sources[] = [ sprintf('``posts_%s``', $b['uri']), 'fp_hash', '`time`' ];
	}
	$rows = [];
	foreach ($sources as list($table, $hash, $order)) {
		try {
			$q = query("SELECT `cookie_id`, `$hash` AS `stable_hash`, `ip` FROM $table WHERE "
				. str_replace('{hash}', "`$hash`", $where) . " ORDER BY $order DESC LIMIT 200");
			if ($q) array_push($rows, ...$q->fetchAll(PDO::FETCH_ASSOC));
		} catch (\Throwable $e) { /* table may not exist yet */ }
	}
	return $rows;
}

// Every identifier on record for a fingerprint key (a device hash or a cookie id).
function imgboard_fp_identity(string $key): array {
	global $pdo;
	$cookies = imgboard_fp_cookies($key);
	$staff = imgboard_fp_staff_ids();
	$rows = imgboard_fp_rows('{hash} = ' . $pdo->quote($key) . ' OR `cookie_id` IN (' . implode(',', array_map([$pdo, 'quote'], $cookies)) . ')');
	array_unshift($rows, [ 'cookie_id' => '', 'stable_hash' => $key, 'ip' => '' ]);

	$found = [ 'cookies' => [], 'devices' => [], 'ips' => [] ];
	foreach ($cookies as $c) $rows[] = [ 'cookie_id' => $c, 'stable_hash' => '', 'ip' => '' ];
	foreach ($rows as $r) {
		list($cookie, $device) = imgboard_visitor_ids([ 'imgboard_uid' => $r['cookie_id'], 'imgboard_fp' => $r['stable_hash'] ]);
		if (isset($staff['cookies'][$cookie])) continue;
		if ($cookie !== '') $found['cookies'][$cookie] = true;
		// a 32-character key is a cookie id, not a device hash
		if ($device !== '' && strlen($device) < 32) $found['devices'][$device] = true;
		$ip = (string)$r['ip'];
		if (imgboard_net_key($ip) !== '' && !isset($staff['ips'][$ip])) $found['ips'][$ip] = true;
	}
	return array_map(fn($set) => array_slice(array_map('strval', array_keys($set)), 0, IMGBOARD_FP_IDENTITY_MAX), $found);
}

// Non-staff fingerprints seen at an address, newest first.
function imgboard_fp_keys_at(string $ip): array {
	global $pdo;
	$staff = imgboard_fp_staff_ids();
	$keys = [];
	foreach (imgboard_fp_rows('`ip` = ' . $pdo->quote($ip)) as $r) {
		if ($r['stable_hash'] && !isset($staff['cookies'][$r['cookie_id']])) $keys[$r['stable_hash']] = true;
	}
	return array_slice(array_map('strval', array_keys($keys)), 0, IMGBOARD_FP_IDENTITY_MAX);
}

// The same for reading, not banning: key => whether staff used it. Unlike the list above this also has
// visitors known only by their cookie (no script ran), and staff.
function imgboard_fp_seen_at(string $ip): array {
	global $pdo;
	$staff = imgboard_fp_staff_ids();
	$keys = [];
	foreach (imgboard_fp_rows('`ip` = ' . $pdo->quote($ip)) as $r) {
		$key = imgboard_fp_key($r['stable_hash'], $r['cookie_id']);
		if ($key !== '') $keys[$key] = ($keys[$key] ?? false) || isset($staff['cookies'][$r['cookie_id']]);
	}
	return array_slice($keys, 0, IMGBOARD_FP_IDENTITY_MAX, true);
}

// Attach the offender's identifiers to a ban. $who has the shape of a post row:
// cookie_id, fp_hash, ip. $wide (staff bans) takes everything on record for them.
function imgboard_fp_ban_capture(int $ban_id, array $who, bool $wide = false): void {
	list($cookie_id, $device) = imgboard_visitor_ids([
		'imgboard_uid' => $who['cookie_id'] ?? null,
		'imgboard_fp'  => $who['fp_hash'] ?? null,
	]);
	$ip = (string)($who['ip'] ?? '');
	$net = imgboard_net_key($ip);

	if (!$wide) {
		if ($cookie_id !== '') imgboard_fp_ban_add_link($ban_id, $cookie_id, '', '');
		if ($device !== '' && $net !== '') imgboard_fp_ban_add_link($ban_id, '', $device, $net);
		return;
	}

	$key = imgboard_fp_key($device, $cookie_id);
	// Identical phones and privacy browsers share one device hash, and a browser can claim any hash in its
	// cookie. What else is known by such a hash belongs to other people, so then only the cookie leads on,
	// and the device counts on this network alone.
	$sure = $device !== '' && !imgboard_fp_is_shared($device)
		&& ($cookie_id === '' || imgboard_fp_reporters($device, $cookie_id)[0] > 0);
	if ($device !== '' && !$sure) $key = $cookie_id;
	$found = $key !== '' ? imgboard_fp_identity($key) : [ 'cookies' => [], 'devices' => [], 'ips' => [] ];
	if ($cookie_id !== '') $found['cookies'][] = $cookie_id;
	if ($device !== '') $found['devices'][] = $device;
	if (($key !== '' || $device !== '') && $net !== '') $found['ips'][] = $ip;
	foreach ($found['cookies'] as $c) imgboard_fp_ban_add_link($ban_id, $c, '', '');
	foreach (array_unique($found['devices']) as $d) {
		if ($d === $device ? $sure : !imgboard_fp_is_shared($d)) imgboard_fp_ban_add_link($ban_id, '', $d, '*');
		elseif ($net !== '') imgboard_fp_ban_add_link($ban_id, '', $d, $net);
	}
	foreach ($found['ips'] as $a) imgboard_fp_ban_add_link($ban_id, '', '', $a);
}

// The active ban these identifiers are linked to, or null. $board: false = any ban,
// '' = site-wide bans only, a board = site-wide or that board's. A match by cookie also
// remembers the current device; a device or address match never adds anything.
function imgboard_fp_ban_match(string $cookie_id, string $device, string $ip, $board = false, ?int $ban_id = null): ?array {
	global $config;
	$net = imgboard_net_key($ip);
	$address = $net !== '' ? $ip : '';
	if (!($config['imgboard_fp_ban_device'] ?? true)) $device = '';
	if ($cookie_id === '' && $device === '' && $address === '') return null;
	imgboard_fp_ban_ids_table();
	$q = prepare("SELECT b.`id`, b.`reason`, b.`board`, b.`created`, b.`expires`, b.`creator`, (f.`cookie_id` <> '') AS `by_cookie`
		FROM ``imgboard_fp_ban_ids`` f INNER JOIN ``bans`` b ON b.`id` = f.`ban_id`
		WHERE ((:c1 <> '' AND f.`cookie_id` = :c2) OR (:d1 <> '' AND f.`device` = :d2 AND (f.`net` = '*' OR f.`net` = :n))
			OR (:a1 <> '' AND f.`cookie_id` = '' AND f.`device` = '' AND f.`net` = :a2))
			AND (b.`expires` IS NULL OR b.`expires` > :now)"
		. ($board !== false ? " AND (b.`board` IS NULL OR b.`board` = :board)" : '')
		. ($ban_id !== null ? " AND b.`id` = :id" : '')
		. " ORDER BY `by_cookie` DESC, b.`expires` IS NULL DESC, b.`expires` DESC LIMIT 1");
	$q->bindValue(':c1', $cookie_id);
	$q->bindValue(':c2', $cookie_id);
	$q->bindValue(':d1', $device);
	$q->bindValue(':d2', $device);
	$q->bindValue(':n', $net);
	$q->bindValue(':a1', $address);
	$q->bindValue(':a2', $address);
	$q->bindValue(':now', time(), PDO::PARAM_INT);
	if ($board !== false) $q->bindValue(':board', (string)$board);
	if ($ban_id !== null) $q->bindValue(':id', $ban_id, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	if (!$ban = $q->fetch(PDO::FETCH_ASSOC)) {
		// No exact fingerprint ban, but does this device's identity vector
		// near-match a BANNED device's? (enforce mode only.)
		if ($device !== '' && imgboard_fp_precise_ban_mode() === 'enforce') {
			$pm = imgboard_fp_precise_ban_match($device);
			if ($pm !== null && !$pm['precise']['common'] && ($board === false || empty($pm['board']) || (string)$pm['board'] === (string)$board)) {
				return $pm;
			}
		}
		return null;
	}
	// The device is only what the browser says it is. Believe it everywhere if nobody else has ever had it;
	// a made-up one could be a stranger's. -1 = automatic ban.
	list($theirs, $others) = $ban['by_cookie'] && $device !== '' ? imgboard_fp_reporters($device, $cookie_id) : [0, 0];
	$learn = (int)$ban['creator'] !== -1 && $theirs && !$others ? '*' : $net;
	if ($ban['by_cookie'] && $device !== '' && $learn !== '') {
		$c = prepare("SELECT COUNT(*) FROM ``imgboard_fp_ban_ids`` WHERE `ban_id` = :b AND `device` <> ''");
		$c->bindValue(':b', (int)$ban['id'], PDO::PARAM_INT);
		$c->execute() or error(db_error($c));
		if ((int)$c->fetchColumn() < IMGBOARD_FP_BAN_DEVICE_MAX) {
			imgboard_fp_ban_add_link((int)$ban['id'], '', $device, $learn);
		}
	}
	return $ban;
}

// How many reports of this device came from this cookie, and how many from others.
function imgboard_fp_reporters(string $device, string $cookie_id): array {
	$q = prepare("SELECT SUM(`cookie_id` = :c1), SUM(`cookie_id` <> :c2) FROM ``imgboard_fp`` WHERE `stable_hash` = :d");
	$q->bindValue(':c1', $cookie_id);
	$q->bindValue(':c2', $cookie_id);
	$q->bindValue(':d', $device);
	$q->execute() or error(db_error($q));
	return array_map('intval', $q->fetch(PDO::FETCH_NUM));
}

// The current visitor's fingerprint ban, ready for displayBan(). It carries nothing
// about the original address or post, in case the person seeing it is not the offender.
function imgboard_visitor_ban($board = false, ?int $ban_id = null): ?array {
	list($cookie_id, $device) = imgboard_visitor_ids($_COOKIE);
	$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
	$ban = imgboard_fp_ban_match($cookie_id, $device, $ip, $board, $ban_id);
	if ($ban === null) return null;
	return [
		'id'      => (int)$ban['id'],
		'reason'  => $ban['reason'],
		'board'   => $ban['board'],
		'created' => (int)$ban['created'],
		'expires' => $ban['expires'] !== null ? (int)$ban['expires'] : null,
		'seen'    => 1,
		'post'    => false,
		'message' => false,
		'mask'    => $ip,
	];
}

function imgboard_fp_ban_delete(int $ban_id): void {
	imgboard_fp_ban_ids_table();
	$q = prepare("DELETE FROM ``imgboard_fp_ban_ids`` WHERE `ban_id` = :b");
	$q->bindValue(':b', $ban_id, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
}

/* ---- Staff notes on bans ------------------------------------------------ *
 *  Never shown to the banned person or in the public ban list.
 * ----------------------------------------------------------------------- */
function imgboard_ban_notes_table(): string {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_ban_notes`` (
		`ban_id` INT NOT NULL,
		`note` VARCHAR(500) NOT NULL,
		PRIMARY KEY (`ban_id`)
	) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci") or error(db_error());
	return 'imgboard_ban_notes';
}

function imgboard_ban_note_set(int $ban_id, $note): void {
	$note = is_string($note) ? mb_substr(trim($note), 0, 500) : '';
	if ($note === '') return;
	imgboard_ban_notes_table();
	query("DELETE n FROM ``imgboard_ban_notes`` n LEFT JOIN ``bans`` b ON b.`id` = n.`ban_id` WHERE b.`id` IS NULL") or error(db_error());
	if ($note === '-') {
		query('DELETE FROM ``imgboard_ban_notes`` WHERE `ban_id` = ' . $ban_id) or error(db_error());
		return;
	}
	$q = prepare("REPLACE INTO ``imgboard_ban_notes`` (`ban_id`, `note`) VALUES (:b, :n)");
	$q->bindValue(':b', $ban_id, PDO::PARAM_INT);
	$q->bindValue(':n', $note);
	$q->execute() or error(db_error($q));
}

// ban_id => note, plain text: escape it when printing.
function imgboard_ban_notes(): array {
	static $all = null;
	if ($all === null) {
		imgboard_ban_notes_table();
		$q = query("SELECT `ban_id`, `note` FROM ``imgboard_ban_notes``") or error(db_error());
		$all = $q->fetchAll(PDO::FETCH_KEY_PAIR);
	}
	return $all;
}

function imgboard_ban_note($ban_id): string {
	return (string)(imgboard_ban_notes()[(int)$ban_id] ?? '');
}

/* ----------------------------------------------------------------------- *
 *  Ban "type" (normal / screamer / blacklist)
 *
 *  Stored in its own auto-created table (never ALTER the core `bans` table).
 *  'normal' is the default and stores no row. 'screamer' shows an external
 *  strobing clip with our own audio layered on top; 'blacklist' serves a bare
 *  403 announcement everywhere. Enforced in displayBan().
 * ----------------------------------------------------------------------- */
const IMGBOARD_BAN_TYPES = ['normal', 'screamer', 'blacklist'];

function imgboard_ban_meta_table(): string {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_ban_meta`` (
		`ban_id` INT NOT NULL,
		`type` VARCHAR(16) NOT NULL DEFAULT 'normal',
		PRIMARY KEY (`ban_id`)
	) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
	return 'imgboard_ban_meta';
}

function imgboard_ban_set_type(int $ban_id, string $type): void {
	$type = in_array($type, IMGBOARD_BAN_TYPES, true) ? $type : 'normal';
	imgboard_ban_meta_table();
	if ($type === 'normal') {
		$q = prepare("DELETE FROM ``imgboard_ban_meta`` WHERE `ban_id` = :b");
		$q->bindValue(':b', $ban_id, PDO::PARAM_INT);
		$q->execute() or error(db_error($q));
		return;
	}
	$q = prepare("INSERT INTO ``imgboard_ban_meta`` (`ban_id`, `type`) VALUES (:b, :t)
		ON DUPLICATE KEY UPDATE `type` = :t2");
	$q->bindValue(':b', $ban_id, PDO::PARAM_INT);
	$q->bindValue(':t', $type);
	$q->bindValue(':t2', $type);
	$q->execute() or error(db_error($q));
}

function imgboard_ban_type(int $ban_id): string {
	static $cache = [];
	if ($ban_id <= 0) return 'normal';
	if (array_key_exists($ban_id, $cache)) return $cache[$ban_id];
	imgboard_ban_meta_table();
	$q = prepare("SELECT `type` FROM ``imgboard_ban_meta`` WHERE `ban_id` = :b LIMIT 1");
	$q->bindValue(':b', $ban_id, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	$t = $q->fetchColumn();
	return $cache[$ban_id] = ($t !== false && in_array($t, IMGBOARD_BAN_TYPES, true)) ? $t : 'normal';
}

function imgboard_ban_meta_delete(int $ban_id): void {
	imgboard_ban_meta_table();
	$q = prepare("DELETE FROM ``imgboard_ban_meta`` WHERE `ban_id` = :b");
	$q->bindValue(':b', $ban_id, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
}

// ban_id => type, for every non-normal ban (used to annotate the main ban list).
function imgboard_ban_type_map(): array {
	imgboard_ban_meta_table();
	$q = query("SELECT `ban_id`, `type` FROM ``imgboard_ban_meta``") or error(db_error());
	$out = [];
	while ($r = $q->fetch(PDO::FETCH_ASSOC)) { $out[(int)$r['ban_id']] = $r['type']; }
	return $out;
}

/* ----------------------------------------------------------------------- *
 *  Ban-list post snapshot thumbnail
 *
 *  When staff choose "show this post in the ban list" and "keep the file", the
 *  banned post's thumbnail is copied aside into static/banthumbs/ at ban time
 *  (before any B&D shreds the original), and its name is recorded in the ban's
 *  stored post JSON as `snap_thumb`. The in-mod ban list renders it; the public
 *  bans.json never does. The copy is removed when the ban is lifted.
 * ----------------------------------------------------------------------- */
function imgboard_banthumb_dir(): string {
	global $config;
	$root = ($config['root_file'] ?? false) ?: (getcwd() ?: '.');
	return rtrim($root, '/') . '/static/banthumbs';
}

// Copy the first file's thumbnail of $post into static/banthumbs/$name. Returns the
// saved name on success, '' otherwise (no file, spoiler/placeholder thumb, or I/O fail).
function imgboard_ban_snapshot_thumb(string $board, array $post, string $name): string {
	global $config;
	$files = @json_decode($post['files'] ?? '', true);
	if (!is_array($files) || !$files) return '';
	$f = $files[0];
	$thumb = is_array($f) ? (string)($f['thumb'] ?? '') : '';
	if ($thumb === '' || in_array($thumb, ['spoiler', 'deleted', 'file', 'no-thumb'], true)) return '';
	$src = $board . '/' . $config['dir']['thumb'] . $thumb;
	if (!is_file($src)) return '';
	$dir = imgboard_banthumb_dir();
	if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return '';
	return @copy($src, $dir . '/' . $name) ? $name : '';
}

// Remove a ban's snapshot thumbnail (called when the ban is deleted). Reads the name
// from the ban's stored post JSON; tolerant of a missing table/row/file.
function imgboard_ban_snapshot_thumb_delete(int $ban_id): void {
	try {
		$q = prepare("SELECT `post` FROM ``bans`` WHERE `id` = :id");
		$q->bindValue(':id', $ban_id, PDO::PARAM_INT);
		$q->execute() or error(db_error($q));
		$row = $q->fetch(PDO::FETCH_ASSOC);
	} catch (\Throwable $e) { return; }
	if (!$row || empty($row['post'])) return;
	$post = @json_decode($row['post'], true);
	$name = is_array($post) ? (string)($post['snap_thumb'] ?? '') : '';
	$name = preg_replace('/[^a-zA-Z0-9._-]/', '', $name);
	if ($name === '') return;
	@unlink(imgboard_banthumb_dir() . '/' . $name);
}

// ban_id => count of linked fingerprint identifiers (devices + cookies + nets).
function imgboard_fp_ban_counts(): array {
	imgboard_fp_ban_ids_table();
	$q = query("SELECT `ban_id`, COUNT(*) AS `n` FROM ``imgboard_fp_ban_ids`` GROUP BY `ban_id`") or error(db_error());
	$out = [];
	while ($r = $q->fetch(PDO::FETCH_ASSOC)) { $out[(int)$r['ban_id']] = (int)$r['n']; }
	return $out;
}

// Bans that have identifiers linked, newest first.
function imgboard_fp_ban_list(): array {
	imgboard_fp_ban_ids_table();
	// links left behind by bans that were purged
	query("DELETE f FROM ``imgboard_fp_ban_ids`` f LEFT JOIN ``bans`` b ON b.`id` = f.`ban_id` WHERE b.`id` IS NULL") or error(db_error());
	$q = query("SELECT f.`ban_id`, f.`cookie_id`, f.`device`, f.`net`, b.`reason`, b.`board`, b.`expires`
		FROM ``imgboard_fp_ban_ids`` f INNER JOIN ``bans`` b ON b.`id` = f.`ban_id`
		ORDER BY f.`ban_id` DESC LIMIT 5000") or error(db_error());
	$bans = [];
	while ($r = $q->fetch(PDO::FETCH_ASSOC)) {
		$id = (int)$r['ban_id'];
		if (!isset($bans[$id])) {
			$bans[$id] = [ 'id' => $id, 'reason' => $r['reason'], 'board' => $r['board'], 'expires' => $r['expires'], 'links' => [] ];
		}
		$bans[$id]['links'][] = [ 'cookie_id' => $r['cookie_id'], 'device' => $r['device'], 'net' => $r['net'] ];
	}
	return array_values($bans);
}

// Fingerprint bans: shows cookie ids and networks, so it needs the same rank as IPs.
// Folded into the unified ?/Blocks page; this route redirects there.
function mod_fp_bans(Context $ctx) {
	global $config;
	if (!hasPermission($config['mod']['ban']) || !hasPermission($config['mod']['show_ip'])) error($config['error']['noaccess']);
	header('Location: ?/Blocks#fp', true, $config['redirect_http']);
}

// FP-ban rows with delete tokens, for the ?/Blocks fingerprint section.
function imgboard_fp_bans_view(): array {
	$bans = imgboard_fp_ban_list();
	foreach ($bans as &$b) {
		$b['del_token'] = make_secure_link_token('fp-bans/delete/' . $b['id']);
	}
	unset($b);
	return $bans;
}

// Precise-match ban mode + threshold. Cross-board matcher, so it needs an all-boards account.
function mod_fp_precise(Context $ctx) {
	global $config;
	if (!hasPermission($config['mod']['ban'], '*') || !hasPermission($config['mod']['show_ip'], '*')) error($config['error']['noaccess']);
	$mode = (string)($_POST['precise_mode'] ?? 'warn');
	if (!in_array($mode, ['off', 'warn', 'enforce'], true)) $mode = 'warn';
	$thr = max(55, min(100, (int)($_POST['precise_threshold'] ?? 85)));
	imgboard_setting_set('fp_precise_ban', $mode);
	imgboard_setting_set('fp_precise_ban_threshold', (string)$thr);
	modLog('Set precise-match ban mode to ' . $mode . ' (threshold ' . $thr . '%)');
	header('Location: ?/Blocks#fp', true, $config['redirect_http']);
}

// Lifting reaches across boards, so it needs an all-boards account.
function mod_fp_ban_delete(Context $ctx, $id) {
	global $config;
	if (!hasPermission($config['mod']['ban'], '*') || !hasPermission($config['mod']['show_ip'], '*')) error($config['error']['noaccess']);
	imgboard_fp_ban_delete((int)$id);
	modLog('Removed the fingerprint links of ban #' . (int)$id);
	header('Location: ?/Blocks#fp', true, $config['redirect_http']);
}

/* ----------------------------------------------------------------------- *
 *  Staff account hardening
 *
 *  1. Login brute-force throttle: every attempt is counted BEFORE the password is
 *     checked, in one database statement, so simultaneous guesses cannot slip past.
 *     Counted per address and per username; a successful login clears the counts.
 *  2. Minimum password strength: enforced wherever a mod sets or changes a
 *     password, but NOT on the login auto-rehash path, so an existing short
 *     password keeps working until its owner changes it.
 * ----------------------------------------------------------------------- */

const IMGBOARD_LOGIN_MAX_FAILS = 5;    // attempts per address within the window
const IMGBOARD_LOGIN_WINDOW    = 900;  // 15 min: span over which attempts accumulate
const IMGBOARD_LOGIN_LOCKOUT   = 900;  // 15 min: lockout once the limit is passed
const IMGBOARD_MIN_PASSWORD_LEN = 10;  // minimum staff password length

function imgboard_login_attempts_table(): string {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_login_attempts`` (
		`ip` varchar(45) CHARACTER SET ascii NOT NULL,
		`fails` int(11) NOT NULL DEFAULT 0,
		`first_fail` int(11) NOT NULL DEFAULT 0,
		`locked_until` int(11) NOT NULL DEFAULT 0,
		PRIMARY KEY (`ip`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());
	return 'imgboard_login_attempts';
}

const IMGBOARD_LOGIN_USER_MAX_FAILS = 15; // attempts per username (any address) before that username is locked for a while

// Throttle key for a client: IPv6 clients share one key per /64 so rotating addresses in a
// range does not reset the count.
function imgboard_login_ip_key(string $ip): string {
	return function_exists('imgboard_ip_lock_key') ? imgboard_ip_lock_key($ip) : $ip;
}

// Throttle key for a username. Hashed so it fits the ip column and never stores the name.
function imgboard_login_user_key(string $username, string $prefix = 'u:'): string {
	return $prefix . substr(sha1(strtolower($username)), 0, 16);
}

// The counters one attempt must pass, as [key => limit]. A known browser (one that has
// logged in as this user before) skips the shared per-username lock. Tor/I2P addresses
// are chosen by the visitor and share one network, so they are limited by username only:
// otherwise one mirror visitor could lock every other one out.
function imgboard_login_keys(string $ip, string $username, bool $known_device): array {
	if (imgboard_hs_label($ip) !== '') {
		return [ imgboard_login_user_key($username, $known_device ? 'k:' : 'u:') => IMGBOARD_LOGIN_USER_MAX_FAILS ];
	}
	$keys = [ imgboard_login_ip_key($ip) => IMGBOARD_LOGIN_MAX_FAILS ];
	if (!$known_device) $keys[imgboard_login_user_key($username)] = IMGBOARD_LOGIN_USER_MAX_FAILS;
	return $keys;
}

// Count one attempt against $key and say whether it may go ahead.
function imgboard_login_attempt(string $key, int $max): bool {
	imgboard_login_attempts_table();
	$now = time();
	// assignments run left to right: `fails` is already the new value in the lines below it
	$q = prepare("INSERT INTO ``imgboard_login_attempts`` (`ip`, `fails`, `first_fail`, `locked_until`) VALUES (:ip, 1, :t1, 0)
		ON DUPLICATE KEY UPDATE
			`fails` = IF(`first_fail` <= :cut AND `locked_until` <= :t2, 1, `fails` + 1),
			`first_fail` = IF(`fails` = 1, :t3, `first_fail`),
			`locked_until` = IF(`locked_until` > :t4, `locked_until`, IF(`fails` > :max, :until, 0))");
	$q->bindValue(':ip', $key);
	foreach ([':t1', ':t2', ':t3', ':t4'] as $name) $q->bindValue($name, $now, PDO::PARAM_INT);
	$q->bindValue(':cut', $now - IMGBOARD_LOGIN_WINDOW, PDO::PARAM_INT);
	$q->bindValue(':max', $max, PDO::PARAM_INT);
	$q->bindValue(':until', $now + IMGBOARD_LOGIN_LOCKOUT, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	$q = prepare("SELECT `fails`, `locked_until` FROM ``imgboard_login_attempts`` WHERE `ip` = :ip");
	$q->bindValue(':ip', $key);
	$q->execute() or error(db_error($q));
	$r = $q->fetch(PDO::FETCH_ASSOC);
	return $r && (int)$r['locked_until'] <= $now && (int)$r['fails'] <= $max;
}

// Clear the counter after a successful login.
function imgboard_login_clear(string $ip): void {
	if ($ip === '') return;
	imgboard_login_attempts_table();
	$q = prepare("DELETE FROM ``imgboard_login_attempts`` WHERE `ip` = :ip");
	$q->bindValue(':ip', $ip);
	$q->execute();
}

// Reject a too-weak staff password. Call before hashing a mod-supplied password.
function imgboard_require_strong_password(string $pw): void {
	if (strpos($pw, "\0") !== false) {
		error('That password contains a character that can\'t be used.');
	}
	if (mb_strlen($pw) < IMGBOARD_MIN_PASSWORD_LEN) {
		error('Password must be at least ' . IMGBOARD_MIN_PASSWORD_LEN . ' characters long.');
	}
	if (imgboard_password_leaked($pw)) {
		error('That password is in a public list of leaked passwords, so attackers will try it. Choose another one.');
	}
}

/* ----------------------------------------------------------------------- *
 *  Browser-fingerprint detail (?/fp/<hash>)
 *  Shows the full un-hashed signal breakdown, trust score, detected spoof
 *  tells and every sighting for a fingerprint. Gated on show_ip, so only
 *  staff who may already see IPs can read it.
 * ----------------------------------------------------------------------- */

// Turn a decoded component value into a readable one-line string for staff.
// Human-readable title for a raw signal group (the component keys DTEG sends), so the
// breakdown reads in plain language. The raw code name is shown alongside for cross-ref.
function imgboard_fp_group_label(string $name): string {
	static $map = [
		'nav' => 'Navigator / browser', 'uaData' => 'Client hints (low-entropy)',
		'clientHints' => 'Client hints (high-entropy)', 'screen' => 'Screen & window',
		'locale' => 'Language & locale', 'math' => 'Math engine quirks',
		'errors' => 'Error / engine formatting', 'canvas' => 'Canvas 2D',
		'webgl' => 'Graphics (WebGL)', 'webgl2' => 'Graphics (WebGL 2)', 'webgpu' => 'Graphics (WebGPU)',
		'fonts' => 'Installed fonts', 'cssMedia' => 'CSS media features',
		'cssFeatures' => 'CSS feature support', 'domRect' => 'Layout geometry',
		'misc' => 'Misc capabilities', 'integrity' => 'Anti-tamper checks',
		'integrityMs' => 'Anti-tamper timing (ms)', 'audio' => 'Audio stack',
		'voices' => 'Speech voices', 'incognito' => 'Private-browsing check',
		'behavior' => 'Input behaviour (bot check)', 'collectMs' => 'Collection time (ms)',
		'coherence' => 'Cross-signal coherence (spoof check)',
			'serverHeaders' => 'Server-side signals (request headers)',
		'headless' => 'Headless / automation', 'permissions' => 'Permission coherence',
		'cpu' => 'CPU benchmark', 'props' => 'Window / navigator properties',
		'webrtc' => 'WebRTC / IP discovery', 'privacy' => 'Privacy protection', 'extensions' => 'Detected extensions',
		'battery' => 'Battery', 'mediaDevices' => 'Media devices',
		'keyboard' => 'Keyboard layout', 'network' => 'Network connection',
		'storage' => 'Storage estimate', 'discord' => 'Discord (local RPC)',
		'media' => 'Media codec support', 'navigatorAll' => 'Navigator (every value)', 'screenAll' => 'Screen (every value)',
		'permissionStates' => 'Permission states', 'webglParams' => 'WebGL parameters',
		// Detegrity extra signal groups (dteg-extra.js)
		'cssEnv' => 'CSS environment (gamut / prefs)', 'mediaCaps' => 'Media Capabilities (decode)',
		'intlDeep' => 'Intl deep (formatters)', 'clock' => 'Clock resolution & jitter',
		'jsEngine' => 'JS engine quirks', 'engine' => 'Browser engine and version check', 'storageApis' => 'Storage APIs present',
		'inputEnv' => 'Pointer / input environment', 'textMetrics' => 'Text metrics',
		'emojiRender' => 'Emoji / glyph rendering', 'cssHoudini' => 'Houdini / modern CSS',
		'layoutMetrics' => 'Scrollbar / layout metrics', 'dateDeep' => 'Date / timezone transitions',
		'webglPrecision' => 'WebGL shader precision', 'permsMatrix' => 'Permissions matrix',
		'speechDetail' => 'Speech voices (detail)', 'systemLook' => 'System fonts, controls and colours',
		'glyphs' => 'Text sizes on the page', 'addedFonts' => 'Fonts added by other software',
	];
	return $map[$name] ?? $name;
}

function imgboard_fp_flatten($value): string {
	if (is_bool($value)) return $value ? 'true' : 'false';
	if (is_null($value)) return '(null)';
	if (is_scalar($value)) return (string)$value;
	// arrays / objects: compact JSON, trimmed so one freak signal can't flood the page
	$s = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	return mb_strlen($s) > 2000 ? mb_substr($s, 0, 2000) . '...' : $s;
}

// "View as a lower role": set or clear the imgboard_viewas cookie. The cookie is
// only ever honoured when it names a rank strictly below the viewer's real one
// (see check_login), so this can never escalate - only preview downward.
function mod_imgboard_viewas(Context $ctx, $to) {
	global $mod, $config;
	if (!$mod) error($config['error']['noaccess']);
	$real = isset($mod['real_type']) ? $mod['real_type'] : $mod['type'];
	$secure = imgboard_https();
	if ($to === 'off') {
		setcookie('imgboard_viewas', '', time() - 3600, '/', '', $secure, false);
	} elseif ($to === 'user') {
		// Regular-user preview: any signed-in staff member may (it only removes access).
		setcookie('imgboard_viewas', 'user', 0, '/', '', $secure, false);
		header('Location: /', true, $config['redirect_http']);
		return;
	} else {
		$as = (int)$to;
		// Only a real group strictly below the viewer's true rank (never 99).
		if (isset($config['mod']['groups'][$as]) && $as < $real && $as != 99) {
			setcookie('imgboard_viewas', (string)$as, 0, '/', '', $secure, false);
		}
	}
	header('Location: ?/' . imgboard_mod_ext('dashboard'), true, $config['redirect_http']);
}

// Mediator-tier super-hashed IP: a double, heavily salted hash of the IP, so a
// mediator can recognise the same source across posts without seeing the
// address. Deliberately distinct from every other identifier token.
function imgboard_fp_superip($ip): string {
	global $config;
	$ip = (string)$ip;
	if ($ip === '') return '------------';
	$salt = $config['cookies']['salt'] ?? '';
	return substr(hash('sha256', $salt . '|superip|' . hash('sha256', $salt . $ip)), 0, 12);
}

// Alt / ban-evasion signal: how many distinct cookie ids and IPs share a
// fingerprint. One device posting under several cookies (cleared cookies /
// multiple "identities") or from several IPs is the classic evasion tell.
// Result is cached per request so a page full of the same fp hits the DB once.
function imgboard_fp_alt($hash) {
	static $cache = [];
	$hash = preg_replace('/[^a-f0-9]/', '', (string)$hash);
	if ($hash === '') return ['alt' => false, 'cookies' => 0, 'ips' => 0];
	if (isset($cache[$hash])) return $cache[$hash];

	$res = ['alt' => false, 'cookies' => 0, 'ips' => 0];
	try {
		$q = prepare("SELECT DISTINCT `cookie_id`, `ip` FROM ``imgboard_fp`` WHERE `stable_hash` = :h OR `fp_hash` = :h LIMIT 1000");
		$q->bindValue(':h', $hash);
		$q->execute();
		$rows = $q->fetchAll(PDO::FETCH_ASSOC);
		$res['cookies'] = count(array_unique(array_filter(array_column($rows, 'cookie_id'), 'strlen')));
		// A home IPv6 connection changes address daily; that is still one network.
		$res['ips']     = count(array_unique(array_map(fn($r) => imgboard_client_key((string)$r['ip']), $rows)));
		$res['alt']     = ($res['cookies'] > 1 || $res['ips'] > 1);
	} catch (Exception $e) { /* table may not exist yet; treat as no data */ }
	return $cache[$hash] = $res;
}

// The one identifier staff see for a poster: the device fingerprint, else the one this
// cookie has been seen with, else the cookie. HWID is a header hash shared by every
// identical browser, so it never links anyone.
function imgboard_fp_key($fp_hash, $cookie_id = null): string {
	static $cache = [];
	list($cookie, $device) = imgboard_visitor_ids(['imgboard_uid' => $cookie_id, 'imgboard_fp' => $fp_hash]);
	if ($device !== '' || $cookie === '') return $device;
	if (isset($cache[$cookie])) return $cache[$cookie];

	foreach (['SELECT `stable_hash` FROM ``imgboard_fp`` WHERE `cookie_id` = :c ORDER BY `last_seen` DESC LIMIT 1',
		"SELECT `stable_hash` FROM ``imgboard_fp_log`` WHERE `cookie_id` = :c AND `stable_hash` <> '' ORDER BY `id` DESC LIMIT 1"] as $sql) {
		try {
			$q = prepare($sql);
			$q->bindValue(':c', $cookie);
			if ($q->execute() && ($hash = (string)$q->fetchColumn()) !== '') return $cache[$cookie] = $hash;
		} catch (\Throwable $e) { /* table may not exist yet */ }
	}
	return $cache[$cookie] = $cookie;
}

// The fingerprint staff see: SHA-256 of the key, salted. Links and bans keep using the raw key.
function imgboard_fp_sha256($key): string {
	global $config;
	return hash('sha256', ($config['cookies']['salt'] ?? '') . '|fp|' . $key);
}

// Its first 16 characters, for posts and lists. Staff without fp_raw get the cloak instead.
function imgboard_fp_tag($key): string {
	return substr(imgboard_fp_can_raw() ? imgboard_fp_sha256($key) : imgboard_fp_cloak($key), 0, 16);
}

function imgboard_fp_can_raw(): bool {
	global $config;
	return hasPermission($config['mod']['fp_raw']);
}

// The cloak: a hash of the hash, for staff who may not have the real fingerprint, cookie or device id.
// 40 characters, so it can never be mistaken for a real one (those have 32 at most).
function imgboard_fp_cloak($key): string {
	global $config;
	return substr(hash('sha256', ($config['cookies']['salt'] ?? '') . '|fpcloak|' . imgboard_fp_sha256($key)), 0, 40);
}

// What goes in a link: the key, or its cloak. Cloaks handed out are remembered, so that ?/fp/ can find the key.
function imgboard_fp_ref($key): string {
	static $handed = null;
	$key = (string)$key;
	if ($key === '' || imgboard_fp_can_raw()) return $key;
	if ($handed === null) {
		$handed = [];
		register_shutdown_function(function () use (&$handed) {
			global $pdo;
			try {
				imgboard_fp_cloak_table();
				$rows = [];
				foreach ($handed as $cloak => $k) $rows[] = "('$cloak', " . $pdo->quote($k) . ')';
				query('INSERT IGNORE INTO ``imgboard_fp_cloak`` (`cloak`, `fp_key`) VALUES ' . implode(',', $rows));
			} catch (\Throwable $e) {
				error_log('fingerprint cloaks not saved: ' . $e->getMessage());
			}
		});
	}
	$cloak = imgboard_fp_cloak($key);
	$handed[$cloak] = $key;
	return $cloak;
}

function imgboard_fp_cloak_table(): void {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_fp_cloak`` (
		`cloak` char(40) CHARACTER SET ascii NOT NULL,
		`fp_key` varchar(64) CHARACTER SET ascii NOT NULL,
		PRIMARY KEY (`cloak`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// The key behind a cloak, or behind the first 16 characters of one. Anything else is returned as it is.
function imgboard_fp_uncloak(string $ref): string {
	if (!preg_match('/\A(?:[a-f0-9]{16}|[a-f0-9]{40})\z/', $ref)) return $ref;
	imgboard_fp_cloak_table();
	$q = prepare('SELECT `fp_key` FROM ``imgboard_fp_cloak`` WHERE `cloak` LIKE :c LIMIT 1');
	$q->bindValue(':c', $ref . '%');
	$q->execute() or error(db_error($q));
	return (string)($q->fetchColumn() ?: $ref);
}

const IMGBOARD_CLOAK_MARK = '<small class="cloak" title="Hidden for your rank: a second hash, not the real value">cloak</small>';

// The same as HTML, marked when it is a cloak.
function imgboard_fp_show($key): string {
	return (imgboard_fp_can_raw() ? '' : IMGBOARD_CLOAK_MARK) . imgboard_fp_tag($key);
}

// A cookie or device id as HTML: whole for fp_raw, else its cloak.
function imgboard_fp_id_show($id, int $length = 64): string {
	return imgboard_fp_can_raw() ? htmlspecialchars(substr((string)$id, 0, $length)) : imgboard_fp_show($id);
}

function imgboard_cloaked_ip($ip): string {
	return IMGBOARD_CLOAK_MARK . imgboard_fp_superip($ip);
}

// For the staff log, which only Managers and up can read.
function imgboard_fp_log_link(string $key): string {
	return '<a href="?/fp/' . $key . '">' . substr(imgboard_fp_sha256($key), 0, 16) . '</a>';
}

// Cookie ids that belong to a key (the key itself covers visitors with no fingerprint).
function imgboard_fp_cookies(string $key): array {
	$cookies = [$key => true];
	foreach (['``imgboard_fp``', '``imgboard_fp_log``'] as $table) {
		try {
			$q = prepare("SELECT DISTINCT `cookie_id` FROM $table WHERE (`stable_hash` = :h OR `fp_hash` = :h) AND `cookie_id` <> '' LIMIT 50");
			$q->bindValue(':h', $key);
			if ($q->execute()) {
				foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $c) $cookies[$c] = true;
			}
		} catch (\Throwable $e) { /* table may not exist yet */ }
	}
	return array_map('strval', array_keys($cookies));
}

// Everything on record for a key that the current staff member may see, newest first.
function imgboard_fp_activity(string $key): array {
	global $config, $pdo;

	$quoted = fn(array $values) => implode(',', array_map([$pdo, 'quote'], $values));
	$cookies = imgboard_fp_cookies($key);
	$mine = '(`fp_hash` = ' . $pdo->quote($key) . ' OR `cookie_id` IN (' . $quoted($cookies) . '))';
	$mine_log = '(`stable_hash` = ' . $pdo->quote($key) . ' OR ' . substr($mine, 1);
	$rows = function (string $sql): array {
		try {
			$q = query($sql);
			return $q ? $q->fetchAll(PDO::FETCH_ASSOC) : [];
		} catch (\Throwable $e) {
			return [];
		}
	};

	$events = []; $ips = []; $unclaimed = []; $oldest = [];
	$counts = ['posts' => 0, 'removed' => 0, 'held' => 0, 'reports' => 0, 'bans' => 0, 'active_bans' => 0];
	$add = function (string $type, $time, string $board, $ip, string $text, string $url = '') use (&$events, $config) {
		$show = $ip && hasPermission($config['mod']['show_ip'], $board !== '' ? $board : null);
		$events[] = ['type' => $type, 'time' => (int)$time, 'board' => $board, 'ip' => $show ? $ip : '',
			'text' => mb_strimwidth(trim($text), 0, 200, '...'), 'url' => $url];
	};

	$boards = [];
	foreach (listBoards() as $b) {
		$uri = $b['uri'];
		if (!hasPermission($config['mod']['fp_hashed'], $uri)) continue;
		$boards[$uri] = true;
		$posts = $rows(sprintf("SELECT `id`, `thread`, `subject`, `body_nomarkup`, `time`, `ip`, `num_files` FROM ``posts_%s`` WHERE %s ORDER BY `time` DESC LIMIT 200", $uri, $mine));
		foreach ($posts as $p) {
			$counts['posts']++;
			if ($p['ip']) $ips[$p['ip']] = true;
			$unclaimed[$uri][] = (int)$p['time'];
			$text = trim($p['subject'] . ' ' . $p['body_nomarkup']);
			if ($p['num_files']) $text = '[' . $p['num_files'] . ' file(s)] ' . $text;
			$add($p['thread'] ? 'Reply' : 'Thread', $p['time'], $uri, $p['ip'], $text,
				'?/' . sprintf($config['board_path'], $uri) . $config['dir']['res']
				. sprintf($config['file_page'], $p['thread'] ?: $p['id']) . '#' . $p['id']);
		}
		if (count($posts) === 200) $oldest[$uri] = (int)end($posts)['time'];
	}

	foreach ($rows("SELECT `board`, `subject`, `body_preview`, `time`, `ip` FROM ``imgboard_pending_posts`` WHERE $mine ORDER BY `time` DESC LIMIT 100") as $p) {
		$unclaimed[$p['board']][] = (int)$p['time'];
		if (!hasPermission($config['mod']['ppa_approve'] ?? 10, $p['board'])) continue;
		$counts['held']++;
		if ($p['ip']) $ips[$p['ip']] = true;
		$add('Held', $p['time'], $p['board'], $p['ip'], $p['subject'] . ' ' . $p['body_preview'], '?/pending#pending-posts');
	}

	// The history keeps every submission, so one with no post left was deleted, pruned or refused.
	foreach ($rows("SELECT `time`, `ip`, `board` FROM ``imgboard_fp_log`` WHERE `source` = 'post' AND $mine_log ORDER BY `id` DESC LIMIT 500") as $l) {
		$uri = $l['board']; $time = (int)$l['time'];
		if (!isset($boards[$uri])) continue;
		if ($l['ip']) $ips[$l['ip']] = true;
		foreach ($unclaimed[$uri] ?? [] as $i => $posted) {
			// the history row is written after file processing, so it can trail the post time
			if ($time - $posted >= -2 && $time - $posted <= 120) {
				unset($unclaimed[$uri][$i]);
				continue 2;
			}
		}
		if (isset($oldest[$uri]) && $time < $oldest[$uri]) continue;
		$counts['removed']++;
		$add('Gone', $time, $uri, $l['ip'], 'Submitted, but not on the board (deleted, pruned or refused).');
	}

	$visits = $rows("SELECT COUNT(*) AS `n`, MIN(`time`) AS `first`, MAX(`time`) AS `last` FROM ``imgboard_fp_log`` WHERE `source` = 'fp' AND $mine_log")[0] ?? ['n' => 0, 'first' => null, 'last' => null];

	foreach ($rows("SELECT DISTINCT `ip` FROM ``imgboard_fp`` WHERE `stable_hash` = " . $pdo->quote($key) . " LIMIT 100") as $r) {
		if ($r['ip']) $ips[$r['ip']] = true;
	}
	$ips = array_slice(array_map('strval', array_keys($ips)), 0, 100);

	// Archived (deleted / banned-from) posts from any address tied to this fingerprint, for
	// staff who may view deleted posts on that board. The archive keeps the IP, so match on
	// it; bodies carry the reason so the deletion is self-explanatory in the activity feed.
	if ($ips && function_exists('imgboard_deleted_posts_table')) {
		$del_boards = array_values(array_filter(array_keys($boards), fn($uri) => hasPermission($config['mod']['view_deleted'], $uri)));
		if ($del_boards) {
			imgboard_deleted_posts_table();
			foreach ($rows('SELECT `board`, `post_id`, `thread`, `subject`, `body_nomarkup`, `time`, `ip`, `num_files`, `reason`, `was_banned` FROM ``deleted_posts`` WHERE `ip` IN (' . $quoted($ips) . ') AND `board` IN (' . $quoted($del_boards) . ') ORDER BY `time` DESC LIMIT 200') as $d) {
				$text = trim(($d['subject'] ?? '') . ' ' . ($d['body_nomarkup'] ?? ''));
				if ($d['num_files']) $text = '[' . $d['num_files'] . ' file(s)] ' . $text;
				if ($d['reason']) $text = '(' . ($d['was_banned'] ? 'banned' : 'deleted') . ': ' . $d['reason'] . ') ' . $text;
				$add($d['was_banned'] ? 'Banned+deleted' : 'Deleted', $d['time'], (string)$d['board'], $d['ip'], $text);
			}
		}
	}

	if ($ips && hasPermission($config['mod']['show_ip'])) {
		foreach ($rows('SELECT `time`, `ip`, `board`, `post`, `reason` FROM ``reports`` WHERE `ip` IN (' . $quoted($ips) . ') ORDER BY `time` DESC LIMIT 100') as $r) {
			if (!hasPermission($config['mod']['show_ip'], $r['board'])) continue;
			$counts['reports']++;
			$add('Report', $r['time'], (string)$r['board'], $r['ip'], 'Reported post No.' . $r['post'] . ': ' . $r['reason']);
		}
	}

	if (hasPermission($config['mod']['view_banlist'])) {
		// bound, not quoted: query() drops SQL holding raw address bytes
		$where = ['`id` IN (SELECT `ban_id` FROM ``imgboard_fp_ban_ids`` WHERE `cookie_id` IN (' . $quoted($cookies) . ') OR `device` = ' . $pdo->quote($key) . ')'];
		$bins = array_values(array_filter(array_map(fn($ip) => @inet_pton($ip), $ips)));
		foreach ($bins as $i => $bin) {
			$where[] = "`ipstart` = :a$i OR (`ipstart` <= :b$i AND `ipend` >= :c$i)";
		}
		$q = prepare('SELECT `created`, `expires`, `board`, `reason` FROM ``bans`` WHERE ' . implode(' OR ', $where) . ' ORDER BY `created` DESC LIMIT 100');
		foreach ($bins as $i => $bin) {
			foreach (['a', 'b', 'c'] as $name) $q->bindValue(":$name$i", $bin, PDO::PARAM_LOB);
		}
		$q->execute() or error(db_error($q));
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $b) {
			$active = $b['expires'] === null || $b['expires'] > time();
			$counts['bans']++;
			if ($active) $counts['active_bans']++;
			$until = $b['expires'] === null ? 'permanent' : ($active ? 'until ' : 'expired ') . date('Y-m-d H:i', (int)$b['expires']);
			$add('Ban', $b['created'], (string)$b['board'], '', '(' . $until . ') ' . $b['reason']);
		}
	}

	usort($events, fn($a, $b) => $b['time'] <=> $a['time']);
	$times = array_filter(array_merge(array_column($events, 'time'), [(int)$visits['first'], (int)$visits['last']]));

	return [
		'events'  => array_slice($events, 0, 300),
		'total'   => count($events),
		'counts'  => $counts,
		'visits'  => (int)$visits['n'],
		'ips'     => $ips,
		'cookies' => array_values(array_diff($cookies, [$key])),
		'first'   => $times ? min($times) : 0,
		'last'    => $times ? max($times) : 0,
	];
}

// Staff accounts seen per device. Name and rank are stored so they outlive the account.
function imgboard_staff_devices_table(): void {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_staff_devices`` (
		`mod_id` int(11) NOT NULL,
		`stable_hash` varchar(32) CHARACTER SET ascii NOT NULL DEFAULT '',
		`cookie_id` varchar(64) CHARACTER SET ascii NOT NULL DEFAULT '',
		`username` varchar(30) NOT NULL,
		`type` smallint(2) NOT NULL,
		`time` int(11) NOT NULL,
		PRIMARY KEY (`mod_id`,`stable_hash`,`cookie_id`),
		KEY `k_stable` (`stable_hash`), KEY `k_cookie` (`cookie_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// Current and former staff tied to a fingerprint, by staff page visits and capcode-capable logins.
function imgboard_fp_staff(string $key): array {
	global $pdo;

	$cookies = implode(',', array_map([$pdo, 'quote'], imgboard_fp_cookies($key)));
	$hash = $pdo->quote($key);
	$rows = function (string $sql): array {
		try {
			$q = query($sql);
			return $q ? $q->fetchAll(PDO::FETCH_ASSOC) : [];
		} catch (\Throwable $e) {
			return [];
		}
	};

	$found = [];
	$note = function (array $r) use (&$found) {
		$id = (int)$r['mod_id'];
		$found[$id] ??= ['username' => '', 'type' => 0, 'browser' => false];
		if (!empty($r['username'])) { $found[$id]['username'] = $r['username']; $found[$id]['type'] = (int)$r['type']; }
		if (!empty($r['browser'])) $found[$id]['browser'] = true;
	};
	foreach ($rows("SELECT `mod_id`, `username`, `type`, `cookie_id` IN ($cookies) AS `browser` FROM ``imgboard_staff_devices`` WHERE `stable_hash` = $hash OR `cookie_id` IN ($cookies) ORDER BY `time`") as $r) {
		$note($r);
	}
	// staff posts cover accounts from before visits recorded who it was
	foreach (listBoards() as $b) {
		foreach ($rows(sprintf("SELECT `mod_id`, MAX(`cookie_id` IN ($cookies)) AS `browser` FROM ``posts_%s`` WHERE `mod_id` IS NOT NULL AND (`fp_hash` = $hash OR `cookie_id` IN ($cookies)) GROUP BY `mod_id`", $b['uri'])) as $r) {
			$note($r);
		}
	}

	if (!$found) {
		$old = $rows("SELECT MAX(`cookie_id` IN ($cookies)) AS `browser` FROM ``imgboard_staff_fp`` WHERE `stable_hash` = $hash OR `cookie_id` IN ($cookies) HAVING COUNT(*) > 0");
		return $old ? [['current' => null, 'name' => '', 'role' => '', 'browser' => !empty($old[0]['browser'])]] : [];
	}

	$accounts = [];
	foreach ($rows('SELECT `id`, `username`, `type` FROM ``mods`` WHERE `id` IN (' . implode(',', array_keys($found)) . ')') as $a) {
		$accounts[(int)$a['id']] = $a;
	}
	$staff = [];
	foreach ($found as $id => $f) {
		$a = $accounts[$id] ?? null;
		// a deleted or disabled account is former staff
		$current = $a !== null && in_array((int)$a['type'], IMGBOARD_ROLE_RANKS, true);
		$type = $current ? (int)$a['type'] : $f['type'];
		$staff[] = [
			'current' => $current,
			'name'    => $a['username'] ?? ($f['username'] !== '' ? $f['username'] : 'account #' . $id),
			'role'    => (string)array_search($type, IMGBOARD_ROLE_RANKS, true),
			'browser' => $f['browser'],
		];
	}
	usort($staff, fn($x, $y) => $y['current'] <=> $x['current']);
	return $staff;
}

/* ----------------------------------------------------------------------- *
 *  Near-pinpoint matcher (DTEG "precise" identity vectors)
 *
 *  Given the viewed device's precise identity vector (components.precise.v, built
 *  client-side by js/dteg/dteg-precision.js as one sub-hash per signal group),
 *  score how closely OTHER recorded devices match it group-by-group. This is what
 *  lets staff near-pinpoint the SAME user across different cookies / IPs / even a
 *  spoofed single signal (ban evasion), when no hard identifier is shared.
 *
 *  Works entirely over the existing encrypted `components` column -> no schema
 *  change, no ALTER. Bounded for cost: one (latest) row per device, over a recent
 *  window; Manager-gated by the caller (needs raw signal access anyway).
 * ----------------------------------------------------------------------- */

// Relative weight of each precise group. Strong, physically-rooted signals
// (GPU raster, audio stack, font set, display) dominate; soft/OS-shared ones
// count less so a coincidental match on them alone never reads as "same device".
const IMGBOARD_FP_PRECISE_WEIGHTS = [
	'canvas' => 20, 'webgl' => 18, 'audio' => 16, 'fonts' => 14, 'screen' => 10,
	'media' => 8, 'codecs' => 8, 'hw' => 8, 'text' => 8, 'emoji' => 8, 'voices' => 8,
	'intl' => 6, 'intlx' => 7, 'css' => 6, 'math' => 6,
	'look' => 8, 'glyphs' => 10, 'added' => 10,
];

// Signals that a browser update changed in recordings of Chrome 152 to 160 and Firefox 153 to 162
// on one computer (2027-01). Fonts, glyphs, text, screen, canvas and the rest stayed the same.
const IMGBOARD_FP_UPDATE_GROUPS = ['webgl', 'audio', 'codecs', 'css', 'look'];

// The high-entropy, hardware-rooted groups used to SELECT match candidates from the
// signal index (two devices that share one of these are worth scoring in full). Soft,
// OS-shared groups (css/intl/math/hw/screen) are great for scoring but too common to
// seed a candidate search on their own.
const IMGBOARD_FP_STRONG_GROUPS = ['canvas', 'webgl', 'audio', 'fonts', 'voices', 'text', 'emoji', 'media', 'codecs', 'glyphs', 'added'];

/* ----------------------------------------------------------------------- *
 *  Signal index (imgboard_fp_sig)
 *
 *  A queryable projection of each device's precise identity vector: one row per
 *  (stable_hash, group) holding that group's sub-hash. This is what makes rarity
 *  (k-anonymity) scoring, whole-table near-matching, alt clustering and
 *  precise-match ban checks FAST and scalable -- instead of decrypting hundreds of
 *  `components` blobs per view. It is a NEW table (runtime CREATE TABLE IF NOT
 *  EXISTS, the established pattern) -- no ALTER on imgboard_fp. It holds only
 *  opaque sub-hashes, never raw signals, so it carries no readable device data.
 * ----------------------------------------------------------------------- */

// What pages cached from before 2.5.3 send for "no speech voices", which is not an identity.
const IMGBOARD_FP_NO_VOICES = '524c68fe';

function imgboard_fp_sig_table(): void {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_fp_sig`` (
		`stable_hash` varchar(32) CHARACTER SET ascii NOT NULL,
		`grp` varchar(16) CHARACTER SET ascii NOT NULL,
		`subhash` varchar(16) CHARACTER SET ascii NOT NULL,
		`last_seen` int(11) NOT NULL,
		PRIMARY KEY (`stable_hash`, `grp`),
		KEY `k_match` (`grp`, `subhash`),
		KEY `k_sub` (`subhash`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// Project a device's vector from imgboard_fp_vector() ([grp => subhash], '' = forget it) into the index. Called from
// fp.php on each report (hot path, cheap: a handful of upserts) and lazily from the
// mod view to backfill devices recorded before the index existed.
function imgboard_fp_sig_index(string $stable_hash, $vector, ?int $now = null): void {
	$stable_hash = preg_replace('/[^a-f0-9]/', '', (string)$stable_hash);
	if ($stable_hash === '' || !is_array($vector) || !$vector) { return; }
	imgboard_fp_sig_table();
	$now ??= time();
	try {
		$q = prepare("INSERT INTO ``imgboard_fp_sig`` (`stable_hash`, `grp`, `subhash`, `last_seen`)
			VALUES (:s, :g, :h, :t) ON DUPLICATE KEY UPDATE `subhash` = :h2, `last_seen` = :t2");
		$gone = prepare("DELETE FROM ``imgboard_fp_sig`` WHERE `stable_hash` = :s AND `grp` = :g");
		foreach ($vector as $g => $h) {
			$g = substr(preg_replace('/[^a-z0-9]/i', '', (string)$g), 0, 16);
			$h = substr(preg_replace('/[^a-f0-9]/i', '', (string)$h), 0, 16);
			if ($g === '' || ($g === 'voices' && $h === IMGBOARD_FP_NO_VOICES)) { continue; }
			if ($h === '') {
				$gone->execute([':s' => $stable_hash, ':g' => $g]);
				continue;
			}
			$q->bindValue(':s', $stable_hash);
			$q->bindValue(':g', $g);
			$q->bindValue(':h', $h);
			$q->bindValue(':t', $now, PDO::PARAM_INT);
			$q->bindValue(':h2', $h);
			$q->bindValue(':t2', $now, PDO::PARAM_INT);
			$q->execute();
		}
	} catch (\Throwable $e) { /* index is best-effort; never break a report or a view */ }
}

// Total distinct devices in the index -- the population rarity is measured against.
function imgboard_fp_sig_population(): int {
	try {
		$q = query("SELECT COUNT(*) FROM (SELECT 1 FROM ``imgboard_fp_sig`` GROUP BY `stable_hash`) x");
		return $q ? (int)$q->fetchColumn() : 0;
	} catch (\Throwable $e) { return 0; }
}

// Rarity (k-anonymity) of each group's sub-hash: how many visitors share it.
// A count of 1 means nobody else on record has it.
function imgboard_fp_sig_rarity($vector): array {
	if (!is_array($vector) || !$vector) { return []; }
	imgboard_fp_sig_table();
	$out = [];
	try {
		foreach (array_intersect_key($vector, IMGBOARD_FP_PRECISE_WEIGHTS) as $g => $h) {
			$h = substr(preg_replace('/[^a-f0-9]/i', '', (string)$h), 0, 16);
			if ($h !== '') { $out[$g] = imgboard_fp_sig_holders($g, $h); }
		}
	} catch (\Throwable $e) { return []; }
	return $out;
}

// How many visitors have this sub-hash. One browser can leave many fingerprints (Firefox makes a
// new one at every start), so this takes the lowest of fingerprints, cookies and addresses.
function imgboard_fp_sig_holders(string $group, string $subhash): int {
	$q = prepare("SELECT COUNT(DISTINCT `stable_hash`) FROM ``imgboard_fp_sig`` WHERE `grp` = :g AND `subhash` = :h");
	$q->execute([':g' => $group, ':h' => $subhash]);
	$devices = (int)$q->fetchColumn();
	if ($devices < 2) { return $devices; }
	$q = prepare("SELECT DISTINCT s.`stable_hash`, f.`cookie_id`, f.`ip` FROM ``imgboard_fp_sig`` s
		INNER JOIN ``imgboard_fp`` f ON f.`stable_hash` = s.`stable_hash`
		WHERE s.`grp` = :g AND s.`subhash` = :h LIMIT " . IMGBOARD_FP_HOLDER_ROWS);
	$q->execute([':g' => $group, ':h' => $subhash]);
	$rows = $q->fetchAll(PDO::FETCH_ASSOC);
	return $rows && count($rows) < IMGBOARD_FP_HOLDER_ROWS ? min($devices, imgboard_fp_count_people($rows)) : $devices;
}
const IMGBOARD_FP_HOLDER_ROWS = 2000; // with more sightings than this it is common anyway

// The most people these sightings (stable_hash, cookie_id, ip) can reasonably stand for.
function imgboard_fp_count_people(array $rows): int {
	$cookies = []; $addresses = [];
	foreach ($rows as $r) {
		$cookie = (string)$r['cookie_id'] !== '' ? 'c' . $r['cookie_id'] : 's' . $r['stable_hash'];
		$cookies[$cookie] = true;
		// the address itself, not its network: phones of one carrier share a network
		$addresses[imgboard_net_key((string)$r['ip']) !== '' ? imgboard_client_key((string)$r['ip']) : $cookie] = true;
	}
	return min(count($cookies), count($addresses));
}

// Overall uniqueness verdict for a device from its per-signal rarity + population.
// Weighted by the same group weights, scored 0-100 (higher = more identifying).
function imgboard_fp_uniqueness($vector, array $rarity, int $population): array {
	$W = IMGBOARD_FP_PRECISE_WEIGHTS;
	$score = 0; $maxw = 0; $rarest = null; $uniqueStrong = 0;
	foreach ($rarity as $g => $cnt) {
		$w = $W[$g] ?? 4;
		$maxw += $w;
		// rarity contribution: 1 device -> full weight, scaling down as more share it
		$share = $cnt > 0 ? (1 / $cnt) : 0;
		$score += $w * $share;
		if ($rarest === null || $cnt < $rarest) { $rarest = $cnt; }
		if ($cnt <= 1 && in_array($g, IMGBOARD_FP_STRONG_GROUPS, true)) { $uniqueStrong++; }
	}
	$pct = $maxw > 0 ? (int)round(100 * $score / $maxw) : 0;
	$verdict = $uniqueStrong >= 1 ? 'unique' : ($pct >= 60 ? 'rare' : ($pct >= 30 ? 'uncommon' : 'common'));
	return [
		'score'         => $pct,
		'verdict'       => $verdict,
		'rarest'        => $rarest,          // smallest device-count among this device's signals
		'unique_strong' => $uniqueStrong,    // # of strong signals unique to this device
		'population'    => $population,
	];
}

// Quick "possibly linked" counts for list / IP views: how many OTHER devices share at
// least one RARE strong signal with each given device (one that thousands of identical
// phones or every Chrome on Linux has says nothing about the person). Fingerprints with the same
// cookie are the same browser and do not count. An index self-join, one query for the whole batch -- a cheap indicator; the ?/fp near-match panel does the full weighted
// scoring. Returns [stable_hash => count].
function imgboard_fp_signal_alt_counts(array $stables): array {
	global $pdo;
	$stables = array_values(array_filter(array_map(fn($s) => preg_replace('/[^a-f0-9]/', '', (string)$s), $stables)));
	if (!$stables) { return []; }
	imgboard_fp_sig_table();
	$out = array_fill_keys($stables, 0);
	try {
		$in = implode(',', array_map([$pdo, 'quote'], $stables));
		$groups = "'" . implode("','", IMGBOARD_FP_STRONG_GROUPS) . "'";
		$q = query("SELECT a.`stable_hash` AS s, COUNT(DISTINCT b.`stable_hash`) AS n
			FROM ``imgboard_fp_sig`` a
			JOIN ``imgboard_fp_sig`` b
				ON a.`grp` = b.`grp` AND a.`subhash` = b.`subhash` AND b.`stable_hash` <> a.`stable_hash`
			JOIN (SELECT p.`grp`, p.`subhash` FROM
					(SELECT DISTINCT `grp`, `subhash` FROM ``imgboard_fp_sig`` WHERE `stable_hash` IN ($in) AND `grp` IN ($groups)) p
					JOIN ``imgboard_fp_sig`` c ON c.`grp` = p.`grp` AND c.`subhash` = p.`subhash`
					GROUP BY p.`grp`, p.`subhash` HAVING COUNT(*) <= " . IMGBOARD_FP_COMMON_DEVICES . ") r
				ON r.`grp` = a.`grp` AND r.`subhash` = a.`subhash`
			WHERE a.`stable_hash` IN ($in) AND a.`grp` IN ($groups)
				AND NOT EXISTS (SELECT 1 FROM ``imgboard_fp`` x JOIN ``imgboard_fp`` y ON y.`cookie_id` = x.`cookie_id`
					WHERE x.`stable_hash` = a.`stable_hash` AND y.`stable_hash` = b.`stable_hash` AND x.`cookie_id` <> '')
			GROUP BY a.`stable_hash`");
		foreach (($q ? $q->fetchAll(PDO::FETCH_ASSOC) : []) as $r) { $out[$r['s']] = (int)$r['n']; }
	} catch (\Throwable $e) { /* best-effort indicator */ }
	return $out;
}

function imgboard_fp_signal_alt_count(string $stable): int {
	$k = preg_replace('/[^a-f0-9]/', '', $stable);
	return imgboard_fp_signal_alt_counts([$k])[$k] ?? 0;
}

// A device's precise vector [grp => subhash] straight from the index (no decrypt).
function imgboard_fp_sig_vector(string $stable_hash): array {
	$stable_hash = preg_replace('/[^a-f0-9]/', '', $stable_hash);
	if ($stable_hash === '') { return []; }
	imgboard_fp_sig_table();
	$out = [];
	try {
		$q = prepare("SELECT `grp`, `subhash` FROM ``imgboard_fp_sig`` WHERE `stable_hash` = :s");
		$q->bindValue(':s', $stable_hash);
		if ($q->execute()) { foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $out[$r['grp']] = $r['subhash']; } }
	} catch (\Throwable $e) { /* index may be cold */ }
	return $out;
}

/* ----------------------------------------------------------------------- *
 *  Precise-match-aware bans  (tunable)
 *
 *  Catches an evader who rotated cookies/IP and even changed a stable signal but
 *  kept the same hardware profile: their identity vector still near-matches a
 *  BANNED device's. Modes (imgboard_setting 'fp_precise_ban'):
 *    off     - nothing.
 *    warn    - staff get an alert and a flag on ?/fp; the post still goes through (default).
 *    enforce - imgboard_fp_ban_match() also returns a ban on a close vector match.
 *  Threshold (imgboard_setting 'fp_precise_ban_threshold', default 85) tunes how
 *  close the match must be. A match on a common device (two identical phones) is marked
 *  'common' and is never enforced.
 * ----------------------------------------------------------------------- */

// A match whose rarest signal is on more devices than this proves nothing about the person.
const IMGBOARD_FP_COMMON_DEVICES = 5;

function imgboard_fp_precise_ban_mode(): string {
	$m = imgboard_setting_get('fp_precise_ban', 'warn');
	return in_array($m, ['off', 'warn', 'enforce'], true) ? $m : 'warn';
}

function imgboard_fp_precise_ban_match(string $device, ?array $vector = null, ?int $threshold = null): ?array {
	global $pdo;
	$device = preg_replace('/[^a-f0-9]/', '', $device);
	if ($device === '') { return null; }
	$threshold ??= (int)imgboard_setting_get('fp_precise_ban_threshold', '85');
	$threshold = max(55, min(100, $threshold));
	if (!is_array($vector) || !$vector) { $vector = imgboard_fp_sig_vector($device); }
	if (!$vector) { return null; }

	imgboard_fp_ban_ids_table();
	imgboard_fp_sig_table();
	$banned = []; $vectors = [];
	try {
		$q = query("SELECT f.`device`, MAX(f.`ban_id`) AS `ban_id`, s.`grp`, s.`subhash` FROM ``imgboard_fp_ban_ids`` f
			INNER JOIN ``bans`` b ON b.`id` = f.`ban_id`
			INNER JOIN ``imgboard_fp_sig`` s ON s.`stable_hash` = f.`device`
			WHERE f.`device` <> '' AND (b.`expires` IS NULL OR b.`expires` > " . time() . ")
			GROUP BY f.`device`, s.`grp`, s.`subhash` LIMIT 30000");
		foreach ($q ? $q->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
			$banned[$r['device']] = (int)$r['ban_id'];
			$vectors[$r['device']][$r['grp']] = $r['subhash'];
		}
	} catch (\Throwable $e) { return null; }

	$best = null;
	foreach ($vectors as $bd => $bv) {
		$bd = (string)$bd; // an all-digit hash becomes an integer key
		if ($bd === $device) { continue; } // exact match is handled by the normal path
		$sc = imgboard_fp_score_vector($vector, $bv, $threshold);
		if ($sc === null) { continue; }
		if ($best === null || $sc['score'] > $best['score']) {
			$best = $sc + ['device' => $bd, 'ban_id' => $banned[$bd]];
		}
	}
	if ($best === null) { return null; }

	try {
		$b = prepare("SELECT `id`, `reason`, `board`, `created`, `expires`, `creator` FROM ``bans`` WHERE `id` = :i");
		$b->bindValue(':i', $best['ban_id'], PDO::PARAM_INT);
		$b->execute();
		$ban = $b->fetch(PDO::FETCH_ASSOC);
	} catch (\Throwable $e) { return null; }
	if (!$ban) { return null; }
	$ban['precise'] = ['score' => $best['score'], 'device' => $best['device'], 'tag' => imgboard_fp_tag($best['device']), 'diff' => $best['diff'], 'updated' => $best['updated'],
		'common' => ($held = imgboard_fp_sig_rarity(array_intersect_key($vector, array_flip($best['same'])))) && min($held) > IMGBOARD_FP_COMMON_DEVICES];
	return $ban;
}

// How much to amplify a signal's weight by how RARE it is (device-count from the
// index). Matching a one-of-a-kind canvas is near-proof of identity; matching a
// signal half the population shares means little. 0/unknown -> neutral 1x.
function imgboard_fp_rarity_boost(int $count): float {
	if ($count <= 1) { return 3.0; }
	if ($count === 2) { return 2.2; }
	if ($count <= 5) { return 1.6; }
	if ($count <= 20) { return 1.2; }
	return 1.0;
}

// Score another device's precise vector against the viewed device's. Returns the
// match row, or null if there is too little overlap / the score is below $min.
// `score` is the plain weighted overlap %. When $self_rarity (group => device-count)
// is supplied, `confidence` re-weights each shared group by rarity, so a match that
// agrees on the RARE signals reads as high-confidence even if a common one differs.
// When only the version of the browser differs, signals that updates are known to change
// (IMGBOARD_FP_UPDATE_GROUPS) hardly count against the match; they are listed in `updated`.
function imgboard_fp_score_vector(array $self, array $other, int $min = 55, array $self_rarity = []): ?array {
	$W = IMGBOARD_FP_PRECISE_WEIGHTS;
	$matchedW = 0; $sharedW = 0; $shared = 0; $diff = []; $same = [];
	$matchedC = 0.0; $sharedC = 0.0; $rareHit = 0;
	$update = imgboard_fp_other_version((string)($self['build'] ?? ''), (string)($other['build'] ?? '')); $updated = [];
	foreach ($W as $g => $w) {
		$a = $self[$g] ?? ''; $b = $other[$g] ?? '';
		if ($a === '' || $b === '') { continue; }
		$expected = $update && $a !== $b && in_array($g, IMGBOARD_FP_UPDATE_GROUPS, true);
		if ($expected) { $w /= 4; }
		$boost = $self_rarity ? imgboard_fp_rarity_boost((int)($self_rarity[$g] ?? 0)) : 1.0;
		$cw = $w * $boost;
		$sharedW += $w; $sharedC += $cw; $shared++;
		if ($a === $b) {
			$matchedW += $w; $matchedC += $cw; $same[] = $g;
			if ($boost >= 2.2) { $rareHit++; } // matched a signal <=2 devices share
		} elseif ($expected) { $updated[] = $g; } else { $diff[] = $g; }
	}
	if ($sharedW < 24 || $shared < 3) { return null; }
	$score = (int)round(100 * $matchedW / $sharedW);
	if ($score < $min) { return null; }
	$confidence = $sharedC > 0 ? (int)round(100 * $matchedC / $sharedC) : $score;
	return [
		'score'      => $score,
		'confidence' => $confidence,
		'shared'     => $shared,
		'diff'       => $diff,
		'updated'    => $updated,
		'same'       => $same,
		'rare_hit'   => $rareHit,
		'exact'      => $matchedW === $sharedW,
	];
}

// Devices in the index whose vector near-matches the viewed device's. Uses the
// signal index to SELECT candidates (any device sharing a strong signal) across the
// WHOLE table, then scores each from its indexed vector -- no `components` decrypt.
// Falls back to a recent-window decrypt scan when the index is still empty.
// Fingerprints in $skip (the same browser, by its cookie) are left out.
function imgboard_fp_precise_match(string $hash, array $self, array $self_ips = [], array $self_cookies = [], array $skip = [], int $limit = 25, int $min = 55): array {
	global $pdo;
	if (!$self) { return []; }

	$self_ips     = array_fill_keys(array_map(fn($a) => imgboard_client_key((string)$a), $self_ips), true);
	$self_cookies = array_fill_keys(array_filter($self_cookies), true);

	// Rarity of this device's own signals (one pass), so matches can be ranked by how
	// IDENTIFYING the agreement is, not just how much overlaps.
	$self_rarity = imgboard_fp_sig_rarity($self);

	// Staff devices are left out of the user-linkage view, as elsewhere.
	$staff_stable = array_fill_keys($skip, true);
	try {
		if ($q = query("SELECT DISTINCT `stable_hash` FROM ``imgboard_staff_fp``")) {
			foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $s) { $staff_stable[$s] = true; }
		}
	} catch (\Throwable $e) { /* table may not exist yet */ }

	// Candidate vectors, keyed by stable_hash, built from the index.
	$vectors = [];
	imgboard_fp_sig_table();
	try {
		// Seed the search on the strong signals this device actually has.
		$pairs = [];
		foreach (IMGBOARD_FP_STRONG_GROUPS as $g) {
			$h = $self[$g] ?? '';
			$h = substr(preg_replace('/[^a-f0-9]/i', '', (string)$h), 0, 16);
			if ($h !== '') { $pairs[] = '(' . $pdo->quote($g) . ',' . $pdo->quote($h) . ')'; }
		}
		if ($pairs) {
			$cand = query("SELECT DISTINCT `stable_hash` FROM ``imgboard_fp_sig``
				WHERE (`grp`, `subhash`) IN (" . implode(',', $pairs) . ") LIMIT 2000");
			$ids = $cand ? $cand->fetchAll(PDO::FETCH_COLUMN) : [];
			$ids = array_values(array_filter($ids, fn($s) => $s !== $hash && !isset($staff_stable[$s])));
			if ($ids) {
				$in = implode(',', array_map([$pdo, 'quote'], array_slice($ids, 0, 2000)));
				$vq = query("SELECT `stable_hash`, `grp`, `subhash` FROM ``imgboard_fp_sig`` WHERE `stable_hash` IN ($in)");
				foreach (($vq ? $vq->fetchAll(PDO::FETCH_ASSOC) : []) as $row) {
					$vectors[$row['stable_hash']][$row['grp']] = $row['subhash'];
				}
			}
		}
	} catch (\Throwable $e) { /* fall through to the fallback */ }

	$out = [];
	if ($vectors) {
		// Metadata (latest sighting) for the candidate devices, in one query.
		$meta = [];
		try {
			$in = implode(',', array_map([$pdo, 'quote'], array_keys($vectors)));
			$mq = query("SELECT t.`stable_hash`, t.`cookie_id`, t.`ip`, t.`last_seen`, t.`trust`
				FROM ``imgboard_fp`` t
				JOIN (SELECT MAX(`id`) AS mid FROM ``imgboard_fp`` WHERE `stable_hash` IN ($in) GROUP BY `stable_hash`) m
				ON m.mid = t.`id`");
			foreach (($mq ? $mq->fetchAll(PDO::FETCH_ASSOC) : []) as $r) { $meta[$r['stable_hash']] = $r; }
		} catch (\Throwable $e) { /* metadata is best-effort */ }

		foreach ($vectors as $st => $other) {
			$sc = imgboard_fp_score_vector($self, $other, $min, $self_rarity);
			if ($sc === null) { continue; }
			$r = $meta[$st] ?? [];
			$hard = (!empty($r['ip']) && isset($self_ips[imgboard_client_key((string)$r['ip'])]))
				|| (!empty($r['cookie_id']) && isset($self_cookies[$r['cookie_id']]));
			$held = array_filter(array_intersect_key($self_rarity, array_flip($sc['same'])));
			$out[] = $sc + [
				'common' => $held && min($held) > IMGBOARD_FP_COMMON_DEVICES,
				'hash'  => $st,
				'tag'   => imgboard_fp_tag($st),
				'cookie' => $r['cookie_id'] ?? '',
				'ip'    => $r['ip'] ?? null,
				'last'  => (int)($r['last_seen'] ?? 0),
				'trust' => isset($r['trust']) && $r['trust'] !== null ? (int)$r['trust'] : null,
				'hard'  => $hard,
			];
		}
	} else {
		// Fallback for a cold index: decrypt a recent window and score directly.
		try {
			$q = query("SELECT t.`stable_hash`, t.`cookie_id`, t.`ip`, t.`components`, t.`last_seen`, t.`trust`
				FROM ``imgboard_fp`` t
				JOIN (SELECT MAX(`id`) AS mid FROM ``imgboard_fp`` GROUP BY `stable_hash`
					ORDER BY MAX(`last_seen`) DESC LIMIT 300) m ON m.mid = t.`id`");
			foreach (($q ? $q->fetchAll(PDO::FETCH_ASSOC) : []) as $r) {
				$st = (string)$r['stable_hash'];
				if ($st === $hash || isset($staff_stable[$st])) { continue; }
				$comp  = json_decode((string)imgboard_fp_decrypt($r['components'] ?? ''), true);
				$other = is_array($comp) ? imgboard_fp_vector($comp) : [];
				if (!$other) { continue; }
				$sc = imgboard_fp_score_vector($self, $other, $min);
				if ($sc === null) { continue; }
				$hard = (!empty($r['ip']) && isset($self_ips[imgboard_client_key((string)$r['ip'])]))
					|| (!empty($r['cookie_id']) && isset($self_cookies[$r['cookie_id']]));
				$out[] = $sc + [
					'hash'  => $st,
					'tag'   => imgboard_fp_tag($st),
					'cookie' => $r['cookie_id'],
					'ip'    => $r['ip'],
					'last'  => (int)$r['last_seen'],
					'trust' => $r['trust'] === null ? null : (int)$r['trust'],
					'hard'  => $hard,
				];
			}
		} catch (\Throwable $e) { return []; }
	}

	// Rank by confidence (rarity-weighted) first, then raw overlap, then breadth.
	usort($out, fn($x, $y) => [$y['confidence'] ?? $y['score'], $y['score'], $y['shared'], $y['last']]
		<=> [$x['confidence'] ?? $x['score'], $x['score'], $x['shared'], $x['last']]);
	return array_slice(imgboard_fp_one_per_browser($out), 0, $limit);
}

function imgboard_fp_notes_table(): void {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_fp_notes`` (
		`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
		`fp_key` varchar(32) CHARACTER SET ascii NOT NULL,
		`mod` int(11) NOT NULL,
		`time` int(11) NOT NULL,
		`body` text NOT NULL,
		PRIMARY KEY (`id`),
		KEY `k_key` (`fp_key`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function mod_imgboard_fp_note_remove(Context $ctx, $hash, $id) {
	global $config;
	$hash = imgboard_fp_uncloak((string)$hash);
	if (!hasPermission($config['mod']['fp_hashed']) || !hasPermission($config['mod']['remove_notes']))
		error($config['error']['noaccess']);
	imgboard_fp_notes_table();
	$keys = implode(',', array_map([$GLOBALS['pdo'], 'quote'], imgboard_fp_cookies($hash)));
	$q = prepare("DELETE FROM ``imgboard_fp_notes`` WHERE `id` = :id AND `fp_key` IN ($keys)");
	$q->bindValue(':id', (int)$id, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	if (!$q->rowCount()) error($config['error']['404']);
	modLog('Removed a note on fingerprint ' . imgboard_fp_log_link($hash));
	header('Location: ?/fp/' . imgboard_fp_ref($hash) . '#notes', true, $config['redirect_http']);
}

/* ----------------------------------------------------------------------- *
 *  Staff trust contributions
 *
 *  The DTEG trust score is client-reported ("fewer spoof tells = higher"). Staff
 *  (Janitor+) can nudge it with a signed delta + a reason - e.g. dock a device
 *  that is clearly a known spammer the signals didn't catch, or vouch for a
 *  false-positive. Adjustments are stored separately and SUMMED into the trust
 *  SHOWN on the FP + IP pages; the client-reported `trust` column and the stable
 *  hash are never touched (same display-only discipline as the SFS penalty).
 * ----------------------------------------------------------------------- */

function imgboard_fp_trust_table(): void {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_fp_trust`` (
		`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
		`fp_key` varchar(32) CHARACTER SET ascii NOT NULL,
		`mod` int(11) NOT NULL,
		`time` int(11) NOT NULL,
		`delta` smallint(6) NOT NULL,
		`reason` varchar(255) NOT NULL DEFAULT '',
		PRIMARY KEY (`id`),
		KEY `k_key` (`fp_key`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// All staff adjustments tied to a fingerprint (across its cookies, like notes),
// newest first, with the staffer's name joined.
function imgboard_fp_trust_adjustments(string $key): array {
	global $pdo;
	imgboard_fp_trust_table();
	try {
		$keys = implode(',', array_map([$pdo, 'quote'], imgboard_fp_cookies($key)));
		$q = query("SELECT ``imgboard_fp_trust``.*, `username` FROM ``imgboard_fp_trust``
			LEFT JOIN ``mods`` ON `mod` = ``mods``.`id` WHERE `fp_key` IN ($keys) ORDER BY `time` DESC");
		return $q ? $q->fetchAll(PDO::FETCH_ASSOC) : [];
	} catch (\Throwable $e) { return []; }
}

// Net staff delta for a fingerprint (sum of every adjustment on its cookies).
function imgboard_fp_trust_sum(string $key): int {
	$sum = 0;
	foreach (imgboard_fp_trust_adjustments($key) as $a) { $sum += (int)$a['delta']; }
	return $sum;
}

function mod_imgboard_fp_trust_remove(Context $ctx, $hash, $id) {
	global $config;
	$hash = imgboard_fp_uncloak((string)$hash);
	if (!hasPermission($config['mod']['fp_trust']))
		error($config['error']['noaccess']);
	imgboard_fp_trust_table();
	$keys = implode(',', array_map([$GLOBALS['pdo'], 'quote'], imgboard_fp_cookies($hash)));
	$q = prepare("DELETE FROM ``imgboard_fp_trust`` WHERE `id` = :id AND `fp_key` IN ($keys)");
	$q->bindValue(':id', (int)$id, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	if (!$q->rowCount()) error($config['error']['404']);
	modLog('Removed a trust adjustment on fingerprint ' . imgboard_fp_log_link($hash));
	header('Location: ?/fp/' . imgboard_fp_ref($hash) . '#trust', true, $config['redirect_http']);
}

// What a device reported about itself, newest first.
function imgboard_fp_reports(string $hash): array {
	try {
		$q = prepare("SELECT * FROM ``imgboard_fp`` WHERE `stable_hash` = :h OR `fp_hash` = :h ORDER BY `last_seen` DESC");
		$q->bindValue(':h', $hash);
		if ($q->execute()) return $q->fetchAll(PDO::FETCH_ASSOC);
	} catch (\Throwable $e) { /* table not created yet */ }
	return [];
}

function mod_imgboard_fp_view(Context $ctx, $hash) {
	global $mod, $pdo;
	$config = $ctx->get('config');
	if (!hasPermission($config['mod']['fp_hashed']))
		error($config['error']['noaccess']);

	$asked = preg_replace('/[^a-f0-9]/', '', (string)$hash);
	if ($asked === '') error('Invalid fingerprint.');
	$hash = imgboard_fp_uncloak($asked);
	if (strlen($hash) > 32) error($config['error']['404']); // a cloak nobody was given
	$ref = imgboard_fp_ref($hash);
	if ($ref !== $asked && $_SERVER['REQUEST_METHOD'] !== 'POST') {
		$format = in_array($_GET['format'] ?? '', ['txt', 'json'], true) ? '&format=' . $_GET['format'] : '';
		header('Location: ?/fp/' . $ref . $format, true, $config['redirect_http']);
		return;
	}
	$link = imgboard_fp_log_link($hash);

	if (isset($_POST['note'])) {
		if (!hasPermission($config['mod']['create_notes']))
			error($config['error']['noaccess']);
		$note = escape_markup_modifiers((string)$_POST['note']);
		markup($note);
		imgboard_fp_notes_table();
		$q = prepare('INSERT INTO ``imgboard_fp_notes`` (`fp_key`, `mod`, `time`, `body`) VALUES (:k, :m, :t, :b)');
		$q->bindValue(':k', $hash);
		$q->bindValue(':m', $mod['id'], PDO::PARAM_INT);
		$q->bindValue(':t', time(), PDO::PARAM_INT);
		$q->bindValue(':b', $note);
		$q->execute() or error(db_error($q));
		modLog('Added a note on fingerprint ' . $link);
		header('Location: ?/fp/' . imgboard_fp_ref($hash) . '#notes', true, $config['redirect_http']);
		return;
	}

	if (isset($_POST['trust_delta'])) {
		if (!hasPermission($config['mod']['fp_trust']))
			error($config['error']['noaccess']);
		$delta = (int)$_POST['trust_delta'];
		if ($delta < -100 || $delta > 100) error('Adjustment out of range.');
		if ($delta === 0) error('Adjustment must be non-zero.');
		$reason = mb_substr(trim((string)($_POST['trust_reason'] ?? '')), 0, 255);
		imgboard_fp_trust_table();
		$q = prepare('INSERT INTO ``imgboard_fp_trust`` (`fp_key`, `mod`, `time`, `delta`, `reason`) VALUES (:k, :m, :t, :d, :r)');
		$q->bindValue(':k', $hash);
		$q->bindValue(':m', $mod['id'], PDO::PARAM_INT);
		$q->bindValue(':t', time(), PDO::PARAM_INT);
		$q->bindValue(':d', $delta, PDO::PARAM_INT);
		$q->bindValue(':r', $reason);
		$q->execute() or error(db_error($q));
		modLog('Adjusted trust (' . ($delta > 0 ? '+' : '') . $delta . ') on fingerprint ' . $link);
		header('Location: ?/fp/' . imgboard_fp_ref($hash) . '#trust', true, $config['redirect_http']);
		return;
	}

	if (isset($_POST['new_ban'], $_POST['reason'], $_POST['length'], $_POST['board'])) {
		$scope = $_POST['board'] == '*' ? false : $_POST['board'];
		imgboard_require_ban_scope($scope);
		if (strlen($hash) < 32 && imgboard_fp_is_shared($hash))
			error('Many different visitors have this fingerprint (identical phones, or a privacy browser), so a ban on it would hit people who did nothing. Ban from one of the posts instead: that follows only the poster.');
		$identity = imgboard_fp_identity($hash);
		if (!array_filter($identity))
			error('Nothing on record to ban.');
		// with no public address, the ban row holds an unroutable one and only the identifiers apply
		$ip = $identity['ips'][0] ?? '0.0.0.0';
		$ban_id = Bans::new_ban($ip, $_POST['reason'], $_POST['length'], $scope, false, false,
			[ strlen($hash) === 32 ? 'cookie_id' : 'fp_hash' => $hash, 'ip' => $ip ]);
		imgboard_ban_note_set($ban_id, $_POST['note'] ?? '');
		if (isset($_POST['ban_type']) && hasPermission($config['mod']['ban_special']))
			imgboard_ban_set_type((int)$ban_id, (string)$_POST['ban_type']);
		modLog('Banned fingerprint ' . $link);
		header('Location: ?/fp/' . imgboard_fp_ref($hash), true, $config['redirect_http']);
		return;
	}

	// Below show_ip: posts only, no addresses or device data.
	$can_ip = hasPermission($config['mod']['show_ip']);
	$can_raw = hasPermission($config['mod']['fp_raw']);
	$format = $_GET['format'] ?? '';

	// Manager-only: the stored history with every payload and header, as JSON.
	if ($format === 'json') {
		if (!$can_raw)
			error($config['error']['noaccess']);
		// shortcut: newest 500 records per download; everything stays in imgboard_fp_log.
		$history = imgboard_fp_history($hash, 500);
		foreach ($history as &$h) {
			$h['headers'] = json_decode((string)imgboard_fp_decrypt($h['headers']), true);
			$dec = imgboard_fp_decrypt($h['payload']);
			$h['payload'] = json_decode((string)$dec, true) ?? $dec;
		}
		unset($h);
		modLog('Downloaded raw fingerprint history');
		header('Content-Type: application/json; charset=utf-8');
		header('Content-Disposition: attachment; filename="fingerprint-' . $ref . '.json"');
		header('X-Content-Type-Options: nosniff');
		echo json_encode($history, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
		return;
	}

	// A visitor without JavaScript has activity but no device rows, even no table yet.
	$rows = imgboard_fp_reports($hash);
	$latest = $rows[0] ?? null;

	$role_name = $config['mod']['groups'][$mod['type']] ?? ('level ' . $mod['type']);
	$report_text = $can_ip && $rows ? imgboard_fp_report_text($hash, $can_raw, $role_name) : null;

	if ($format === 'txt') {
		if ($report_text === null)
			error($can_ip ? 'This device never sent a report, so there is nothing to download.' : $config['error']['noaccess']);
		header('Content-Type: text/plain; charset=utf-8');
		header('Content-Disposition: attachment; filename="fingerprint-' . $ref . '.txt"');
		header('X-Content-Type-Options: nosniff');
		echo $report_text;
		return;
	}

	imgboard_fp_log_table();
	imgboard_ppa_table();
	imgboard_fp_ban_ids_table();
	imgboard_fp_sig_table();
	$activity = imgboard_fp_activity($hash);

	$cookie_ids = []; $ips = array_fill_keys($activity['ips'], true);
	$first = $activity['first']; $last = $activity['last'];
	foreach ($rows as $r) {
		if (!empty($r['cookie_id'])) $cookie_ids[$r['cookie_id']] = true;
		if (!empty($r['ip']))        $ips[$r['ip']] = true;
		$first = $first ? min($first, (int)$r['first_seen']) : (int)$r['first_seen'];
		$last = max($last, (int)$r['last_seen']);
	}
	$cookie_ids += array_fill_keys($activity['cookies'], true);

	$lies = imgboard_fp_clean_tells(json_decode($latest['lies'] ?? '', true));
	$components = json_decode((string)imgboard_fp_decrypt($latest['components'] ?? ''), true);
	if (!is_array($components)) $components = [];

	// StopForumSpam: this device's addresses checked against the known-abuser list. A hit is
	// a strong external abuse signal, so it is surfaced as a flag AND docked from the trust
	// score shown here (the stored, client-reported trust is left untouched). Staff who can
	// see addresses only, and only when the integration is enabled.
	$sfs = ($can_ip && !empty($config['imgboard_sfs']['enabled']))
		? imgboard_sfs_for_ips(array_keys($ips)) : null;
	$sfs_penalty = ($sfs && $sfs['listed']) ? imgboard_sfs_trust_penalty($sfs) : 0;
	$trust_raw   = $latest ? imgboard_fp_trust_from($lies) : null;

	// Staff trust contributions (Janitor+): a net signed delta, summed into the
	// score shown. The client-reported `trust` column itself is never rewritten.
	$trust_adjustments = imgboard_fp_trust_adjustments($hash);
	$staff_delta = 0;
	foreach ($trust_adjustments as $a) { $staff_delta += (int)$a['delta']; }

	// Shown trust is a verbose composite: client base - SFS penalty + staff delta.
	// When there is no client report but staff have weighed in, show their standing
	// from a neutral 50 so the contribution is still visible.
	if ($trust_raw === null && !$trust_adjustments) {
		$trust_shown = null;
	} else {
		$base = ($trust_raw === null) ? 50 : (int)$trust_raw;
		$trust_shown = max(0, min(100, $base - $sfs_penalty + $staff_delta));
	}

	$groups = []; $device = [];
	if ($can_raw) {
		foreach ($components as $group => $vals) {
			$items = [];
			if (is_array($vals)) {
				foreach ($vals as $k => $v) $items[] = ['key' => (string)$k, 'value' => imgboard_fp_flatten($v)];
			} else {
				$items[] = ['key' => '', 'value' => imgboard_fp_flatten($vals)];
			}
			$groups[] = ['name' => imgboard_fp_group_label((string)$group), 'code' => (string)$group, 'items' => $items];
		}

		$g = function (string $grp, string $key, $d = '') use ($components) {
			return (isset($components[$grp]) && is_array($components[$grp]) && isset($components[$grp][$key]))
				? imgboard_fp_flatten($components[$grp][$key]) : $d;
		};
		$private = $components['incognito']['private'] ?? null;

		// The strongest, human-readable identifiers first — the ones a mod can actually
		// reason about (OS, GPU, CPU/RAM, screen, timezone, languages), not opaque hashes.
		$mem   = $g('nav', 'deviceMemory');
		$depth = $g('screen', 'colorDepth');
		$dpr   = $g('screen', 'devicePixelRatio');
		$screen = '';
		if ($g('screen', 'width') !== '' && $g('screen', 'height') !== '') {
			$screen = $g('screen', 'width') . ' x ' . $g('screen', 'height');
			if ($depth !== '') $screen .= ', ' . $depth . '-bit';
			if ($dpr !== '')   $screen .= ' @ ' . $dpr . 'x';
		}
		$device = array_filter([
			'Platform'         => trim($g('nav', 'platform') . '  ' . $g('uaData', 'platform')),
			'User agent'       => $g('nav', 'userAgent'),
			'GPU'              => $g('webgl', 'unmaskedRenderer', $g('webgl', 'renderer')),
			'GPU vendor'       => $g('webgl', 'unmaskedVendor', $g('webgl', 'vendor')),
			'CPU threads'      => $g('nav', 'hardwareConcurrency'),
			'Device memory'    => $mem !== '' ? $mem . ' GB' : '',
			'Screen'           => $screen,
			'Touch points'     => $g('nav', 'maxTouchPoints'),
			'Timezone'         => $g('locale', 'timezone'),
			'Languages'        => $g('nav', 'languages', $g('nav', 'language')),
			'Private browsing' => $private === null ? '' : (filter_var($private, FILTER_VALIDATE_BOOLEAN) ? 'likely' : 'no'),
		], 'strlen');
	}

	// Server-side signals: what the browser sent in its request headers (User-Agent,
	// Accept-Language/Encoding, Sec-CH-* client hints, Sec-Fetch-*, DNT/GPC). These are
	// captured on EVERY page view and post -- JavaScript or not -- so a frequent visitor
	// whose browser blocks the /fp.php beacon (ad-blockers, strict privacy modes, no-JS)
	// still has a readable breakdown here instead of a blank one.
	$server_headers = [];
	if ($latest_log = imgboard_fp_history($hash, 1)) {
		$server_headers = (array)json_decode((string)imgboard_fp_decrypt($latest_log[0]['headers'] ?? ''), true);
	}
	if ($can_raw && $server_headers) {
		$hitems = [];
		foreach ($server_headers as $hname => $hval) { $hitems[] = ['key' => (string)$hname, 'value' => imgboard_fp_flatten($hval)]; }
		array_unshift($groups, ['name' => imgboard_fp_group_label('serverHeaders'), 'code' => 'serverHeaders', 'items' => $hitems]);
		// Backfill the device summary from headers when the JS payload never arrived.
		$hv = function (string $k) use ($server_headers) { return (isset($server_headers[$k]) && is_scalar($server_headers[$k])) ? trim((string)$server_headers[$k], " \"") : ''; };
		if (empty($device['User agent']) && $hv('user-agent') !== '') $device['User agent'] = $hv('user-agent');
		if (empty($device['Languages']) && $hv('accept-language') !== '') $device['Languages'] = $hv('accept-language');
		if (empty($device['Platform']) && $hv('sec-ch-ua-platform') !== '') $device['Platform'] = $hv('sec-ch-ua-platform');
	}
	foreach ($rows as &$r) { $r['network'] = imgboard_fp_network($r['ip'] ?? ''); } unset($r);
	$browser = $can_ip && ($latest || $server_headers)
		? imgboard_browser_identify($components, $server_headers, (string)($latest['user_agent'] ?? '')) : null;

	$tag = imgboard_fp_tag($hash);
	$notes = [];
	if (hasPermission($config['mod']['view_notes'])) {
		// Unified notes: this fingerprint's own notes PLUS notes on every IP it has been
		// seen at, so a moderator sees the whole picture from either page. FP notes are
		// "native" (removable here); IP notes are read-only with a link to their ?/IP page.
		imgboard_fp_notes_table();
		$keys = implode(',', array_map([$pdo, 'quote'], imgboard_fp_cookies($hash))); // includes the key itself
		$q = query("SELECT ``imgboard_fp_notes``.*, `username` FROM ``imgboard_fp_notes`` LEFT JOIN ``mods`` ON `mod` = ``mods``.`id` WHERE `fp_key` IN ($keys) ORDER BY `time` DESC") or error(db_error());
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $n) {
			$n['scope'] = 'fp'; $n['native'] = true;
			$n['scope_label'] = 'FP ' . imgboard_fp_show($hash); $n['scope_url'] = '?/fp/' . $ref;
			$notes[] = $n;
		}
		// Merge in the notes on every address tied to this fingerprint.
		$note_ips = $can_ip ? array_keys($ips) : [];
		if ($note_ips) {
			try {
				$in = implode(',', array_map([$pdo, 'quote'], $note_ips));
				$q = query("SELECT ``ip_notes``.*, `username` FROM ``ip_notes`` LEFT JOIN ``mods`` ON `mod` = ``mods``.`id` WHERE `ip` IN ($in) ORDER BY `time` DESC");
				foreach (($q ? $q->fetchAll(PDO::FETCH_ASSOC) : []) as $n) {
					$n['scope'] = 'ip'; $n['native'] = false;
					$n['scope_label'] = $n['ip']; $n['scope_url'] = '?/IP/' . $n['ip'];
					$notes[] = $n;
				}
			} catch (\Throwable $e) { /* ip_notes may not exist yet */ }
		}
		usort($notes, fn($a, $b) => (int)$b['time'] <=> (int)$a['time']);
	}

	// IP bans tied to this fingerprint: every ban on an address the device was seen at,
	// shown alongside the notes so a moderator sees bans from either page. De-duplicated
	// by ban id; each links back to the address it was placed on.
	$fp_bans = [];
	if ($can_ip && hasPermission($config['mod']['view_banlist'])) {
		$seen_ban = [];
		$with_staff = hasPermission($config['mod']['view_banstaff']);
		foreach (array_keys($ips) as $aip) {
			if (filter_var($aip, FILTER_VALIDATE_IP) === false) continue;
			try {
				foreach (Bans::find($aip, false, $with_staff, null, false) as $b) {
					if (isset($seen_ban[$b['id']])) continue;
					$seen_ban[$b['id']] = true;
					$b['ip'] = $aip;
					$b['type'] = imgboard_ban_type((int)$b['id']);
					$fp_bans[] = $b;
				}
			} catch (\Throwable $e) { /* bans edge cases */ }
		}
		usort($fp_bans, fn($a, $b) => (int)$b['created'] <=> (int)$a['created']);
	}

	// Near-pinpoint: other devices whose precise identity vector closely matches this
	// one (same user across cookies/IPs/a spoofed signal). Manager-gated (raw signals).
	$earlier = $can_ip ? imgboard_fp_same_browser($hash, array_keys($cookie_ids)) : [];
	$near_matches = []; $rarity = []; $uniqueness = null; $cluster = null; $same_machine = [];
	$vector = $can_raw ? imgboard_fp_vector($components) : [];
	if ($vector) {
		// Backfill this device into the signal index (devices seen before the index, or
		// whose beacon never reached fp.php, still get indexed when a mod opens the page).
		imgboard_fp_sig_index($latest['stable_hash'] ?? $hash, $vector);
		$same_machine = imgboard_fp_same_machine((string)($latest['stable_hash'] ?? $hash), $vector['machine'],
			array_map(fn($a) => imgboard_net_key((string)$a), array_keys($ips)));

		$near_matches = imgboard_fp_precise_match($hash, $vector, array_keys($ips), array_keys($cookie_ids), array_column($earlier, 'hash'));

		// Rarity (k-anonymity) + overall uniqueness of this device across the index.
		$population = imgboard_fp_sig_population();
		$rarity_counts = imgboard_fp_sig_rarity($vector);
		$uniqueness = imgboard_fp_uniqueness($vector, $rarity_counts, $population);
		$Wm = IMGBOARD_FP_PRECISE_WEIGHTS;
		foreach ($rarity_counts as $g => $cnt) {
			$rarity[] = ['group' => $g, 'count' => $cnt, 'weight' => $Wm[$g] ?? 4, 'unique' => $cnt <= 1];
		}
		usort($rarity, fn($a, $b) => [$a['count'], $b['weight']] <=> [$b['count'], $a['weight']]);

		// Alt cluster: the group of devices that hang together with this one. A strong
		// match (>=75%) on something rare, or a hard-linked (shared network/cookie) match, is
		// treated as the same person; the rest are "possible" (two identical phones match too). Gives staff a headline "suspected alts".
		$strong = array_filter($near_matches, fn($m) => !empty($m['hard']) || (empty($m['common']) && max($m['confidence'], $m['score']) >= 75));
		$cluster = [
			'size'     => count($strong) + 1, // + this device
			'strong'   => count($strong),
			'possible' => count($near_matches) - count($strong),
		];
	}

	// Precise-match-aware bans: when the feature is on (warn or enforce), flag that this
	// device near-matches a BANNED device's identity vector, so staff see the evasion.
	$ban_near = null; $ban_near_mode = 'off';
	if ($vector) {
		$ban_near_mode = imgboard_fp_precise_ban_mode();
		if ($ban_near_mode !== 'off') {
			$bn = imgboard_fp_precise_ban_match($latest['stable_hash'] ?? $hash, $vector);
			if ($bn !== null && isset($bn['precise'])) {
				$ban_near = [
					'ban_id' => (int)$bn['id'],
					'score'  => (int)$bn['precise']['score'],
					'tag'    => $bn['precise']['tag'],
					'device' => $bn['precise']['device'],
					'reason' => $bn['reason'],
					'board'  => $bn['board'],
					'common' => $bn['precise']['common'],
					'updated' => (bool)$bn['precise']['updated'],
				];
			}
		}
	}

	$can_bans = hasPermission($config['mod']['view_banlist']);
	$privacy = is_string($components['privacy']['label'] ?? null) ? $components['privacy']['label'] : '';
	if ($browser && $browser['tested'] && preg_match('/^(Firefox with|Tor Browser or)/', $privacy)) { // the label is a guess, the browser is now known
		$privacy = strpos($privacy, 'protection') !== false ? 'fingerprint protection is on' : 'fingerprint resistance is on';
	}
	// A home IPv6 connection changes address daily, so count networks, not addresses.
	$nets = array_unique(array_map(fn($a) => imgboard_client_key((string)$a), array_keys($ips)));
	$verdict = imgboard_fp_verdict([
		'active_bans' => $can_bans ? $activity['counts']['active_bans'] : 0,
		'ban_near'    => $can_bans ? $ban_near : null,
		'tells'       => $lies,
		'sfs'         => $sfs && $sfs['listed'],
		'alts'        => $cluster['strong'] ?? 0,
		'earlier'     => count($earlier),
		'browsers'    => count(array_filter($same_machine, fn($m) => !$m['common'])),
		'machine_ban' => $can_bans && $can_raw && $latest ? imgboard_fp_machine_ban((string)$latest['stable_hash'], (string)$latest['ip'], '') : null,
		'cookies'     => $can_ip ? count($cookie_ids) : 0,
		'networks'    => $can_ip ? count($nets) : 0,
		'networks_today' => $can_ip ? count(array_unique(array_map(fn($r) => imgboard_client_key((string)$r['ip']),
			array_filter($rows, fn($r) => (int)$r['last_seen'] > time() - 86400)))) : 0,
		'hints'       => $can_ip ? imgboard_fp_hints($components, $server_headers) : [],
		'removed'     => $activity['counts']['removed'],
		'posts'       => $activity['counts']['posts'],
		'privacy'     => $can_ip ? $privacy : '',
		'browser'     => $browser,
		'first'       => $first,
	]);

	echo mod_page(($can_raw ? 'FP ' : 'FP cloak ') . $tag, 'mod/imgboard_fp.html', [
		'verdict'     => $verdict,
		'browser'     => $browser,
		'same_machine' => $same_machine,
		'earlier'     => $earlier,
		'timeline'    => $can_ip ? imgboard_fp_timeline($hash, $can_raw) : [],
		'privacy'     => $can_ip ? $privacy : '',
		'privacy_notes' => $can_raw && is_array($components['privacy']['notes'] ?? null) ? array_filter($components['privacy']['notes'], 'is_string') : [],
		'sha256'      => $can_raw ? imgboard_fp_sha256($hash) : '',
		'cloak'       => imgboard_fp_cloak($hash),
		'found'       => $rows || $activity['total'] || $activity['visits'],
		'notes'       => $notes,
		'bans'        => $fp_bans,
		'can_notes'   => hasPermission($config['mod']['view_notes']),
		'can_note'    => hasPermission($config['mod']['create_notes']),
		'can_unnote'  => hasPermission($config['mod']['remove_notes']),
		'can_ban'     => hasPermission($config['mod']['ban']),
		'fp_action'   => '?/fp/' . $ref,
		'fp_block_token' => make_secure_link_token('fp-block'),
		'boards'      => listBoards(),
		'reasons'     => $config['premade_ban_reasons'],
		'token'       => make_secure_link_token('fp/' . $ref),
		'hash'        => $ref,
		'tag'         => $tag,
		'can_ip'      => $can_ip,
		'can_raw'     => $can_raw,
		'can_bans'    => $can_bans,
		'alt'         => count($cookie_ids) > 1 || count($nets) > 1,
		'net_count'   => count($nets),
		'cookie_ids'  => array_keys($cookie_ids),
		'ips'         => $can_ip ? array_keys($ips) : [],
		'ip_count'    => count($ips),
		'first'       => $first,
		'last'        => $last,
		'activity'    => $activity,
		'trust'       => $trust_shown,
		'trust_raw'   => $trust_raw,
		'sfs'         => $sfs,
		'sfs_penalty' => $sfs_penalty,
		'staff_delta'       => $staff_delta,
		'trust_adjustments' => $trust_adjustments,
		'can_trust'         => hasPermission($config['mod']['fp_trust']),
		'rarity'            => $rarity,
		'uniqueness'        => $uniqueness,
		'cluster'           => $cluster,
		'ban_near'          => $ban_near,
		'ban_near_mode'     => $ban_near_mode,
		'user_agent'  => $can_ip ? ($latest['user_agent'] ?? '') : '',
		'lies'        => $lies,
		'device'      => $device,
		'groups'      => $groups,
		'sightings'   => $can_ip ? $rows : [],
		'report_text' => $report_text,
		'fp_label'    => imgboard_setting_get('fp_label', 'DTEG'),
		'staff'       => hasPermission($config['mod']['fp_staff']) ? imgboard_fp_staff($hash) : null,
		'near_matches' => $near_matches,
	], $mod);
}

/* ----------------------------------------------------------------------- *
 *  Mod homepage (?/)
 *
 *  Renders the site front page at mod.php?/ with the mod bar + mod features,
 *  so a logged-in mod lands on the homepage (keeping mod.php in the URL)
 *  instead of the dashboard. The dashboard moved to ?/dashboard.
 * ----------------------------------------------------------------------- */
function mod_home(Context $ctx) {
	global $mod;
	require_once __DIR__ . '/../imgboard-home.php';
	echo imgboard_render_home($mod);
}

/* ----------------------------------------------------------------------- *
 *  User fingerprint data (?/fingerprints)  - Admin (config.mod.fp_data)
 *
 *  Every visitor the fingerprint store has seen: posters AND lurkers, since
 *  DTEG (js/dteg/) records a sighting on page load. The list shows one row per
 *  device (stable_hash) with the latest IP / HWID / cookie and counts, linking
 *  to the full ?/fp/<hash> breakdown and a per-visitor .txt. "Download all"
 *  ships a .zip of one formatted .txt per visitor.
 * ----------------------------------------------------------------------- */

// Self-contained plain-text fingerprint report for one hash - same layout as
// the ?/fp/<hash>&format=txt download. Returns null if the hash is unknown.
// Network classification for a sighting IP: Tor / I2P (from the hidden-service
// pseudo-IP prefix) or VPN/Proxy / clear (from the proxycheck.io cache ONLY - a
// fresh lookup is never fired here, so exporting every fingerprint stays cheap and
// never floods proxycheck; an IP never checked at post time shows 'unknown').
function imgboard_fp_network(?string $ip): string {
	static $cache = [];
	$ip = (string)$ip;
	if ($ip === '') return '-';
	if (isset($cache[$ip])) return $cache[$ip];
	$hs = function_exists('imgboard_hs_label') ? imgboard_hs_label($ip) : '';
	if ($hs !== '') return $cache[$ip] = $hs; // Tor / I2P
	$net = 'unknown';
	try {
		$q = prepare("SELECT `is_vpn` FROM ``imgboard_vpn_cache`` WHERE `ip` = :ip");
		$q->bindValue(':ip', $ip);
		if ($q->execute() && ($r = $q->fetch(PDO::FETCH_ASSOC)) !== false) {
			$net = ((int)$r['is_vpn'] === 1) ? 'VPN/Proxy' : 'clear';
		}
	} catch (Exception $e) { /* cache table may not exist yet */ }
	return $cache[$ip] = $net;
}

function imgboard_fp_report_text(string $hash, bool $can_raw, string $role_name, bool $live_sfs = true, bool $with_matches = true): ?string {
	$hash = preg_replace('/[^a-f0-9]/', '', $hash);
	if ($hash === '') return null;

	$q = prepare("SELECT * FROM ``imgboard_fp`` WHERE `stable_hash` = :h OR `fp_hash` = :h ORDER BY `last_seen` DESC");
	$q->bindValue(':h', $hash);
	$q->execute();
	$rows = $q->fetchAll(PDO::FETCH_ASSOC);
	if (!$rows) return null;
	$latest = $rows[0];

	$cookie_ids = []; $hwids = []; $ips = [];
	foreach ($rows as $r) {
		if (!empty($r['cookie_id'])) $cookie_ids[$r['cookie_id']] = true;
		if (!empty($r['hwid']))      $hwids[$r['hwid']] = true;
		if (!empty($r['ip']))        $ips[$r['ip']] = true;
	}
	$components = json_decode((string)imgboard_fp_decrypt($latest['components'] ?? ''), true);
	if (!is_array($components)) $components = [];
	$lies = json_decode($latest['lies'] ?? '', true);
	if (!is_array($lies)) $lies = [];
	$alt = (count($cookie_ids) > 1 || count($ips) > 1);
	$browser = imgboard_browser_identify($components, [], (string)$latest['user_agent']);
	$first_seen = $latest['first_seen']; $last_seen = $latest['last_seen'];
	foreach ($rows as $r) { $first_seen = min($first_seen, $r['first_seen']); $last_seen = max($last_seen, $r['last_seen']); }

	global $config;
	$sfs_on = !empty($config['imgboard_sfs']['enabled']);
	$sfs = $sfs_on ? imgboard_sfs_for_ips(array_keys($ips), $live_sfs) : ['listed' => false, 'confidence' => null, 'frequency' => 0, 'ip' => null];
	$sfs_penalty = $sfs['listed'] ? imgboard_sfs_trust_penalty($sfs) : 0;
	$trust_raw = $latest['trust'];
	$staff_delta = imgboard_fp_trust_sum($hash);
	if ($trust_raw === null && $staff_delta === 0) {
		$trust_shown = '?';
	} else {
		$base = ($trust_raw === null) ? 50 : (int)$trust_raw;
		$final = max(0, min(100, $base - $sfs_penalty + $staff_delta));
		$parts = [];
		if ($sfs_penalty)       $parts[] = '-' . $sfs_penalty . ' StopForumSpam';
		if ($staff_delta !== 0) $parts[] = ($staff_delta > 0 ? '+' : '') . $staff_delta . ' staff';
		if ($trust_raw === null) $parts[] = 'no client report, from 50';
		$trust_shown = $final . '/100' . ($parts ? ' (' . implode(', ', $parts) . ')' : '');
	}

	$highlights = array_values(array_filter([
		['label' => 'Trust',         'value' => $trust_shown],
		['label' => 'Browser',       'value' => $browser['label'] . ' (' . $browser['sure_text'] . ')'],
		$browser['build'] !== '' ? ['label' => 'Exact build', 'value' => $browser['build']] : null,
		['label' => 'Calls itself',  'value' => ($browser['claim'] ?: 'nothing known') . ($browser['fake'] ? ' (NOT TRUE)' : '')],
		['label' => 'Alt / evasion', 'value' => $alt ? ('YES - ' . count($cookie_ids) . ' cookies, ' . count($ips) . ' IPs') : 'no'],
		$sfs_on ? ['label' => 'StopForumSpam', 'value' => $sfs['listed']
			? ('LISTED' . ($sfs['confidence'] !== null ? ' (confidence ' . $sfs['confidence'] . '%)' : '') . ($sfs['frequency'] ? ', seen ' . $sfs['frequency'] . 'x' : '') . ($sfs['ip'] ? ' [' . $sfs['ip'] . ']' : ''))
			: 'not listed'] : null,
		['label' => 'Spoof tells',   'value' => count($lies) ? (count($lies) . ' (' . implode(', ', array_slice($lies, 0, 4)) . ')') : 'none'],
		['label' => 'Sightings',     'value' => count($rows) . ' (' . count($cookie_ids) . ' cookies, ' . count($hwids) . ' hwids, ' . count($ips) . ' IPs)'],
		['label' => 'First seen',    'value' => date('Y-m-d H:i', (int)$first_seen)],
		['label' => 'Last seen',     'value' => date('Y-m-d H:i', (int)$last_seen)],
	]));

	$groups = [];
	if ($can_raw) {
		foreach ($components as $group => $vals) {
			$items = [];
			if (is_array($vals)) { foreach ($vals as $k => $v) $items[] = ['key' => (string)$k, 'value' => imgboard_fp_flatten($v)]; }
			else { $items[] = ['key' => '', 'value' => imgboard_fp_flatten($vals)]; }
			$groups[] = ['name' => imgboard_fp_group_label((string)$group), 'code' => (string)$group, 'items' => $items];
		}
	}

	// Staff without fp_raw get hashes of the ids, marked as such.
	$id = fn($v) => $can_raw ? (string)$v : 'cloak:' . substr(imgboard_fp_cloak($v), 0, 16);
	$ids = fn(array $set) => $set ? implode(', ', array_map($id, array_keys($set))) : '-';

	$L = []; $sep = str_repeat('=', 64);
	$L[] = $sep;
	$L[] = ' ' . imgboard_setting_get('fp_label', 'DTEG') . ' - browser fingerprint report';
	$L[] = $sep;
	$L[] = sprintf('%-15s: %s', 'Fingerprint', $can_raw ? $hash : 'cloak:' . imgboard_fp_cloak($hash));
	$L[] = sprintf('%-15s: %s', 'Generated', gmdate('Y-m-d H:i') . ' UTC');
	$L[] = sprintf('%-15s: %s', 'Viewer role', $role_name);
	$L[] = sprintf('%-15s: %s', 'Scope', $can_raw ? 'full (raw device signals included)' : 'bare-bones (moderation data only)');
	if (!$can_raw) $L[] = sprintf('%-15s: %s', 'Cloak', 'values marked cloak: are hashes, not the real fingerprint, cookie or HWID');
	$L[] = '';
	$L[] = 'Legend  Trust: 0-100, higher = fewer spoofing tells.  Network: Tor / I2P / VPN/Proxy / clear / unknown.';
	$L[] = '';
	$L[] = '--- Summary ' . str_repeat('-', 52);
	foreach ($highlights as $h) { $L[] = sprintf('%-17s: %s', $h['label'], $h['value']); }
	$L[] = sprintf('%-17s: %s', 'Last user agent', $latest['user_agent']);
	$L[] = '';
	$L[] = '--- How the browser was identified ' . str_repeat('-', 29);
	foreach ($browser['why'] as $w) { $L[] = '- ' . $w; }
	$L[] = '';
	$L[] = '--- Sightings ' . str_repeat('-', 50);
	$L[] = sprintf('%-3s %-16s %-16s %-5s %-5s %-39s %-10s %-23s %s', '#', 'Last seen', 'First seen', 'Hits', 'Trust', 'IP', 'Network', 'Cookie', 'HWID');
	$n = 1;
	foreach ($rows as $r) {
		$L[] = sprintf('%-3d %-16s %-16s %-5s %-5s %-39s %-10s %-23s %s',
			$n++, date('Y-m-d H:i', (int)$r['last_seen']), date('Y-m-d H:i', (int)$r['first_seen']),
			$r['hits'], ($r['trust'] === null ? '?' : $r['trust']),
			($r['ip'] ?: '-'), imgboard_fp_network($r['ip']), $r['cookie_id'] ? substr($id($r['cookie_id']), 0, $can_raw ? 12 : 22) : '-', $r['hwid'] ? $id($r['hwid']) : '-');
	}
	// Full identifier dump: every distinct hash / cookie / hwid / IP tied to this device.
	$fp_hashes = [];
	foreach ($rows as $r) { if (!empty($r['fp_hash'])) { $fp_hashes[$r['fp_hash']] = true; } }
	$L[] = '';
	$L[] = '--- Identifiers ' . str_repeat('-', 48);
	$L[] = sprintf('%-15s: %s', 'Stable hash', $latest['stable_hash'] ? $id($latest['stable_hash']) : '-');
	$L[] = sprintf('%-15s: %s', 'FP hash(es)', $ids($fp_hashes));
	$L[] = sprintf('%-15s: %s', 'Cookies', $ids($cookie_ids));
	$L[] = sprintf('%-15s: %s', 'HWIDs', $ids($hwids));
	$L[] = sprintf('%-15s: %s', 'Last user agent', $latest['user_agent'] ?: '-');
	$L[] = 'IPs (' . count($ips) . '):';
	if ($ips) { foreach (array_keys($ips) as $ipv) { $L[] = sprintf('  %-39s  %s', $ipv, imgboard_fp_network($ipv)); } }
	else { $L[] = '  -'; }

	// Suspected alts / near-match devices (same hardware profile across cookies/IPs).
	$alt_count = imgboard_fp_signal_alt_count($latest['stable_hash'] ?? $hash);
	$L[] = '';
	$L[] = '--- Suspected alts ' . str_repeat('-', 45);
	$L[] = sprintf('%-17s: %s', 'Signal-linked', $alt_count . ' other device(s) share a rare signal');
	$earlier = array_column(imgboard_fp_same_browser($hash, array_keys($cookie_ids)), 'hash');
	if ($earlier) $L[] = sprintf('%-17s: %s', 'Same browser', count($earlier) . ' other fingerprint(s) with its cookie: ' . $ids(array_fill_keys(array_slice($earlier, 0, 10), true)));
	if ($with_matches && ($vector = imgboard_fp_vector($components))) {
		$matches = imgboard_fp_precise_match($hash, $vector, array_keys($ips), array_keys($cookie_ids), $earlier, 15);
		if ($matches) {
			$L[] = sprintf('%-3s %-6s %-8s %-22s %-8s %s', '#', 'Conf', 'Overlap', 'Fingerprint', 'SharesID', 'Differs on');
			$i = 1;
			foreach ($matches as $m) {
				$L[] = sprintf('%-3d %-6s %-8s %-22s %-8s %s', $i++,
					(($m['confidence'] ?? $m['score']) . '%'), ($m['score'] . '%'), $can_raw ? $m['tag'] : $id($m['hash']),
					(!empty($m['hard']) ? 'yes' : '-'), ($m['diff'] ? implode(',', $m['diff']) : 'nothing') . (!empty($m['updated']) ? ' (browser update: ' . implode(',', $m['updated']) . ')' : ''));
			}
		} else {
			$L[] = '  (no close vector matches)';
		}
	}

	if ($with_matches && isset($components['nav'])) {
		foreach (imgboard_fp_same_machine((string)($latest['stable_hash'] ?? $hash), imgboard_fp_machine_key($components),
			array_map(fn($a) => imgboard_net_key((string)$a), array_keys($ips))) as $m) {
			$L[] = sprintf('%-17s: %s  %s%s', 'Same computer', $can_raw ? $m['tag'] : $id($m['hash']), $m['browser'], $m['common'] ? '  (a common kind of computer)' : '');
		}
	}

	if ($can_raw) {
		if ($history = imgboard_fp_history($hash, 1)) {
			$L[] = ''; $L[] = '--- Request headers (latest) ' . str_repeat('-', 35);
			foreach ((array)json_decode((string)imgboard_fp_decrypt($history[0]['headers']), true) as $name => $value) {
				$L[] = sprintf('  %-26s: %s', $name, str_replace(["\r", "\n"], ' ', (string)$value));
			}
		}
		$L[] = ''; $L[] = '--- Raw signal breakdown ' . str_repeat('-', 39);
		foreach ($groups as $grp) {
			$L[] = '[ ' . $grp['name'] . ' ]  (' . $grp['code'] . ')';
			foreach ($grp['items'] as $it) { $L[] = sprintf('  %-18s: %s', ($it['key'] !== '' ? $it['key'] : '(value)'), $it['value']); }
		}
	} else {
		$L[] = ''; $L[] = 'Raw device signals: Manager-only (not included in this report).';
	}
	$L[] = $sep;
	return implode("\n", $L) . "\n";
}

// Identifiers that belong to staff, so the User fingerprint export (the list and the
// zip) never includes a staff member's own device, IP or cookie. Staff IPs come from the
// mod log (every staff action logs the real IP); staff cookie ids / fingerprints come from
// their own posts (mod_id set; the stored fp_hash is the stable device hash). Cached per request.
// Sources: fp.php stamps every logged-in staff member's device/cookie/IP into
// imgboard_staff_fp on any page load (so even staff who only lurk are caught); plus staff
// IPs from the mod log and staff cookie ids / device hashes from their own posts (mod_id).
// A staff member browsing fully logged out is anonymous and cannot be told apart.
function imgboard_staff_fp_exclusions(): array {
	static $cache = null;
	if ($cache !== null) return $cache;
	$ips = []; $cookies = []; $fps = [];
	try {
		if ($q = query("SELECT `ip`, `cookie_id`, `stable_hash` FROM ``imgboard_staff_fp``")) {
			while ($r = $q->fetch(PDO::FETCH_ASSOC)) {
				if (!empty($r['ip']))         $ips[$r['ip']] = true;
				if (!empty($r['cookie_id']))  $cookies[$r['cookie_id']] = true;
				if (!empty($r['stable_hash'])) $fps[$r['stable_hash']] = true;
			}
		}
	} catch (\Throwable $e) {}
	try {
		if ($q = query("SELECT DISTINCT `ip` FROM ``modlogs`` WHERE `ip` IS NOT NULL AND `ip` <> ''")) {
			foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $ip) { if ($ip !== '') $ips[$ip] = true; }
		}
	} catch (\Throwable $e) {}
	foreach (listBoards() as $b) {
		try {
			$q = query(sprintf("SELECT DISTINCT `cookie_id`, `ip`, `fp_hash` FROM ``posts_%s`` WHERE `mod_id` IS NOT NULL", $b['uri']));
			if (!$q) continue;
			while ($r = $q->fetch(PDO::FETCH_ASSOC)) {
				if (!empty($r['cookie_id'])) $cookies[$r['cookie_id']] = true;
				if (!empty($r['ip']))        $ips[$r['ip']] = true;
				if (!empty($r['fp_hash']))   $fps[$r['fp_hash']] = true;
			}
		} catch (\Throwable $e) {}
	}
	return $cache = ['ips' => array_keys($ips), 'cookies' => array_keys($cookies), 'fps' => array_keys($fps)];
}

// A boolean SQL expression (on ``imgboard_fp`` rows) that is true for non-staff sightings.
// Values come from the DB (IPs / hashes), but are $pdo->quote'd anyway. Returns '1' when
// there is nothing to exclude. Filters per sighting, so every sighting of a staff device
// drops out; a non-staff visitor sharing only a staff NAT IP is dropped too (deliberately
// privacy-conservative).
function imgboard_staff_fp_where(bool $only_staff = false): string {
	global $pdo;
	$ex = imgboard_staff_fp_exclusions();
	$inlist = function (array $vals) use ($pdo) { return implode(',', array_map([$pdo, 'quote'], $vals)); };
	if ($only_staff) {
		// The inverse: rows that ARE a staff device/IP/cookie (for the staff-only export).
		$parts = [];
		if ($ex['ips'])     { $parts[] = "`ip` IN (" . $inlist($ex['ips']) . ")"; }
		if ($ex['cookies']) { $parts[] = "`cookie_id` IN (" . $inlist($ex['cookies']) . ")"; }
		if ($ex['fps'])     { $parts[] = "`stable_hash` IN (" . $inlist($ex['fps']) . ")"; $parts[] = "`fp_hash` IN (" . $inlist($ex['fps']) . ")"; }
		return $parts ? '(' . implode(' OR ', $parts) . ')' : '0';
	}
	$parts = [];
	if ($ex['ips'])     { $parts[] = "(`ip` IS NULL OR `ip` NOT IN (" . $inlist($ex['ips']) . "))"; }
	if ($ex['cookies']) { $parts[] = "(`cookie_id` IS NULL OR `cookie_id` = '' OR `cookie_id` NOT IN (" . $inlist($ex['cookies']) . "))"; }
	if ($ex['fps'])     { $parts[] = "(`stable_hash` NOT IN (" . $inlist($ex['fps']) . ") AND (`fp_hash` IS NULL OR `fp_hash` NOT IN (" . $inlist($ex['fps']) . ")))"; }
	return $parts ? implode(' AND ', $parts) : '1';
}

function mod_imgboard_fp_list(Context $ctx) {
	global $mod;
	$config = $ctx->get('config');
	if (!hasPermission($config['mod']['fp_data'])) error($config['error']['noaccess']);

	// Editable label for the fingerprinting system (shown in the viewer, the .txt
	// reports and the zip). Default "DTEG".
	if (isset($_POST['fp_label'])) {
		$label = mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]+/u', '', (string)$_POST['fp_label'])), 0, 40);
		imgboard_setting_set('fp_label', $label !== '' ? $label : 'DTEG');
		modLog('Changed the fingerprinting label');
		header('Location: ?/' . imgboard_mod_ext('fingerprints'), true, $config['redirect_http']);
		return;
	}

	$not_staff = imgboard_staff_fp_where();

	$per  = 100;
	$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
	$off  = ($page - 1) * $per;

	$total = 0;
	if ($q = query("SELECT COUNT(DISTINCT `stable_hash`) FROM ``imgboard_fp`` WHERE $not_staff")) {
		$total = (int)$q->fetchColumn();
	}
	$pages = max(1, (int)ceil($total / $per));

	// One row per visitor (stable_hash): latest IP/HWID/cookie/fp_hash plus the
	// spread (distinct cookies / IPs / hwids) and activity window.
	$q = prepare("SELECT `stable_hash`,
			SUBSTRING_INDEX(GROUP_CONCAT(`ip`                  ORDER BY `last_seen` DESC SEPARATOR 0x1f), 0x1f, 1) AS `ip`,
			SUBSTRING_INDEX(GROUP_CONCAT(COALESCE(`hwid`,'')      ORDER BY `last_seen` DESC SEPARATOR 0x1f), 0x1f, 1) AS `hwid`,
			SUBSTRING_INDEX(GROUP_CONCAT(COALESCE(`cookie_id`,'') ORDER BY `last_seen` DESC SEPARATOR 0x1f), 0x1f, 1) AS `cookie_id`,
			SUBSTRING_INDEX(GROUP_CONCAT(COALESCE(`fp_hash`,'')   ORDER BY `last_seen` DESC SEPARATOR 0x1f), 0x1f, 1) AS `fp_hash`,
			MAX(`last_seen`) AS `last_seen`, MIN(`first_seen`) AS `first_seen`, SUM(`hits`) AS `hits`,
			COUNT(*) AS `sightings`,
			COUNT(DISTINCT NULLIF(`cookie_id`,'')) AS `cookies`,
			COUNT(DISTINCT `ip`) AS `ips`,
			COUNT(DISTINCT NULLIF(`hwid`,'')) AS `hwids`,
			MAX(`trust`) AS `trust`
		FROM ``imgboard_fp``
		WHERE $not_staff
		GROUP BY `stable_hash`
		ORDER BY `last_seen` DESC
		LIMIT :lim OFFSET :off");
	$q->bindValue(':lim', $per, PDO::PARAM_INT);
	$q->bindValue(':off', $off, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	$visitors = $q->fetchAll(PDO::FETCH_ASSOC);

	// Signal-linked alt count per device (devices sharing a strong signal) -- one batched
	// index query for the whole page. A quick "possibly linked" indicator; the ?/fp panel
	// does the full weighted near-match.
	$alt_counts = imgboard_fp_signal_alt_counts(array_column($visitors, 'stable_hash'));
	foreach ($visitors as &$v) { $v['alts'] = $alt_counts[$v['stable_hash']] ?? 0; }
	unset($v);

	echo mod_page('User fingerprint data', 'mod/imgboard_fp_list.html', [
		'visitors' => $visitors,
		'total'    => $total,
		'page'     => $page,
		'pages'    => $pages,
		'per'      => $per,
		'fp_label' => imgboard_setting_get('fp_label', 'DTEG'),
		'token'    => make_secure_link_token('fingerprints'),
		'can_intel' => hasPermission($config['mod']['fp_raw']),
	], $mod);
}

/* ----------------------------------------------------------------------- *
 *  DTEG intelligence overview (?/fp-intel) -- Manager (fp_raw).
 *
 *  A read-only, index-backed bird's-eye view: how many devices are tracked, which
 *  are the most-linked (biggest alt clusters), and which hardware signatures are
 *  shared by the most devices (mass-produced configs / bot farms / spoof presets).
 * ----------------------------------------------------------------------- */
function mod_imgboard_fp_intel(Context $ctx) {
	global $mod;
	$config = $ctx->get('config');
	if (!hasPermission($config['mod']['fp_raw'])) error($config['error']['noaccess']);

	imgboard_fp_sig_table();
	$strong = "'" . implode("','", IMGBOARD_FP_STRONG_GROUPS) . "'";
	$since = time() - 60 * 60 * 24 * 30; // bound the heavier self-join to the last 30 days

	$stats = [
		'devices'    => imgboard_fp_sig_population(),
		'fp_rows'    => 0,
		'sightings'  => 0,
		'indexed'    => 0,
	];
	try { if ($q = query("SELECT COUNT(*) AS c, COALESCE(SUM(`hits`),0) AS h FROM ``imgboard_fp``")) { $r = $q->fetch(PDO::FETCH_ASSOC); $stats['fp_rows'] = (int)$r['c']; $stats['sightings'] = (int)$r['h']; } } catch (\Throwable $e) {}
	try { if ($q = query("SELECT COUNT(*) FROM ``imgboard_fp_sig``")) { $stats['indexed'] = (int)$q->fetchColumn(); } } catch (\Throwable $e) {}

	// Biggest alt clusters: devices sharing a strong signal with the most others.
	$clusters = [];
	try {
		$q = query("SELECT a.`stable_hash` AS s, COUNT(DISTINCT b.`stable_hash`) AS n
			FROM ``imgboard_fp_sig`` a
			JOIN ``imgboard_fp_sig`` b ON a.`grp` = b.`grp` AND a.`subhash` = b.`subhash` AND b.`stable_hash` <> a.`stable_hash`
			JOIN (SELECT `grp`, `subhash` FROM ``imgboard_fp_sig`` WHERE `grp` IN ($strong)
				GROUP BY `grp`, `subhash` HAVING COUNT(*) BETWEEN 2 AND " . IMGBOARD_FP_COMMON_DEVICES . ") r ON r.`grp` = a.`grp` AND r.`subhash` = a.`subhash`
			WHERE a.`grp` IN ($strong) AND a.`last_seen` > $since
			GROUP BY a.`stable_hash` ORDER BY n DESC LIMIT 100");
		// counted again without other fingerprints of the same browser
		$counts = imgboard_fp_signal_alt_counts($q ? $q->fetchAll(PDO::FETCH_COLUMN) : []);
		arsort($counts);
		foreach (array_slice(array_filter($counts), 0, 20, true) as $s => $n) {
			$clusters[] = ['hash' => (string)$s, 'tag' => imgboard_fp_tag($s), 'alts' => $n];
		}
	} catch (\Throwable $e) {}

	// Most-shared hardware signatures: a config many distinct devices present (common
	// hardware, or a shared spoof preset / bot image). Device-count per (group, subhash).
	$shared = [];
	try {
		$q = query("SELECT `grp` AS g, COUNT(DISTINCT `stable_hash`) AS n
			FROM ``imgboard_fp_sig`` WHERE `grp` IN ($strong)
			GROUP BY `grp`, `subhash` HAVING n > 1 ORDER BY n DESC LIMIT 20");
		foreach (($q ? $q->fetchAll(PDO::FETCH_ASSOC) : []) as $r) {
			$shared[] = ['group' => $r['g'], 'devices' => (int)$r['n']];
		}
	} catch (\Throwable $e) {}

	echo mod_page('DTEG intelligence', 'mod/imgboard_fp_intel.html', [
		'stats'      => $stats,
		'clusters'   => $clusters,
		'shared'     => $shared,
		'precise'    => imgboard_fp_precise_ban_mode(),
		'threshold'  => (int)imgboard_setting_get('fp_precise_ban_threshold', '85'),
		'fp_label'   => imgboard_setting_get('fp_label', 'DTEG'),
	], $mod);
}

function mod_imgboard_fp_zip(Context $ctx) {
	global $config, $mod;
	$config = $ctx->get('config');
	if (!hasPermission($config['mod']['fp_data'])) error($config['error']['noaccess']);
	imgboard_fp_zip_emit(false);
}

// Staff get their OWN separate export: they are excluded from the mass .zip above but still
// fingerprinted, and this .zip holds just their devices (one .txt each).
function mod_imgboard_fp_zip_staff(Context $ctx) {
	global $config, $mod;
	$config = $ctx->get('config');
	if (!hasPermission($config['mod']['fp_data'])) error($config['error']['noaccess']);
	imgboard_fp_zip_emit(true);
}

function imgboard_fp_zip_emit(bool $staff_only): void {
	global $mod, $config;
	if (!class_exists('ZipArchive')) error('ZIP support is not available on this server.');
	$can_raw   = hasPermission($config['mod']['fp_raw']);
	$role_name = $config['mod']['groups'][$mod['type']] ?? ('level ' . $mod['type']);

	$where = imgboard_staff_fp_where($staff_only);
	$hashes = [];
	if ($q = query("SELECT `stable_hash` FROM ``imgboard_fp`` WHERE $where GROUP BY `stable_hash` ORDER BY MAX(`last_seen`) DESC")) {
		$hashes = $q->fetchAll(PDO::FETCH_COLUMN);
	}

	$tmp = tempnam(sys_get_temp_dir(), 'fpzip');
	$zip = new ZipArchive();
	if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
		@unlink($tmp);
		error('Could not create the zip archive.');
	}
	$count = 0;
	foreach ($hashes as $h) {
		$txt = imgboard_fp_report_text((string)$h, $can_raw, $role_name, false, false);
		if ($txt !== null) {
			$zip->addFromString('fingerprint-' . preg_replace('/[^a-f0-9]/', '', (string)$h) . '.txt', $txt);
			$count++;
		}
	}
	$zip->addFromString('README.txt',
		imgboard_setting_get('fp_label', 'DTEG') . ($staff_only ? " STAFF fingerprint export\n" : " user fingerprint export\n") .
		"Generated: " . gmdate('Y-m-d H:i') . " UTC by " . $role_name . "\n" .
		($staff_only ? "Staff:     " : "Visitors:  ") . $count . "\n" .
		($staff_only
			? "One .txt per staff device (stable_hash). Staff are kept out of the mass export.\n"
			: "One .txt per device fingerprint (stable_hash) - posters and lurkers alike.\n"));
	$zip->close();

	modLog($staff_only
		? 'Downloaded STAFF fingerprint data (' . $count . ', zip)'
		: 'Downloaded all user fingerprint data (' . $count . ' visitors, zip)');

	header('Content-Type: application/zip');
	header('Content-Disposition: attachment; filename="' . ($staff_only ? 'staff' : 'imgboard') . '-fingerprints-' . date('Ymd-His') . '.zip"');
	header('Content-Length: ' . filesize($tmp));
	header('X-Content-Type-Options: nosniff');
	readfile($tmp);
	@unlink($tmp);
	exit;
}

/* ----------------------------------------------------------------------- *
 *  Post Pending approval (PPA)
 *  When enabled (admin/root toggle), non-staff posts are held in
 *  imgboard_pending_posts instead of being published, and only appear once a
 *  moderator approves them. Fail-safe: a held post simply does not exist in
 *  the posts table, so it can never leak to the public board.
 * ----------------------------------------------------------------------- */

const IMGBOARD_HS_QUEUE_MAX = 100; // held Tor/I2P posts allowed to wait at once

function imgboard_ppa_table(): string {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_pending_posts`` (
		`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
		`board` varchar(58) NOT NULL,
		`thread` int(11) DEFAULT NULL,
		`is_op` tinyint(1) NOT NULL DEFAULT 0,
		`subject` varchar(100) DEFAULT NULL,
		`name` varchar(35) DEFAULT NULL,
		`body_preview` varchar(255) DEFAULT NULL,
		`num_files` int(11) NOT NULL DEFAULT 0,
		`ip` varchar(45) CHARACTER SET ascii DEFAULT NULL,
		`cookie_id` varchar(64) CHARACTER SET ascii DEFAULT NULL,
		`fp_hash` varchar(32) CHARACTER SET ascii DEFAULT NULL,
		`data` mediumtext NOT NULL,
		`time` int(11) NOT NULL,
		PRIMARY KEY (`id`),
		KEY `board` (`board`),
		KEY `time` (`time`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());
	return 'imgboard_pending_posts';
}

// Boards that hold new posts for approval (comma list in the `ppa_boards` setting). The old
// sitewide `ppa` switch, if still on, means "every board".
function imgboard_ppa_boards(): array {
	if (!function_exists('imgboard_setting_get')) return [];
	return array_values(array_filter(array_map('trim', explode(',', imgboard_setting_get('ppa_boards', '')))));
}

// With a board: does that board hold new posts? Without: is any board holding?
function imgboard_ppa_enabled(?string $board = null): bool {
	if (!function_exists('imgboard_setting_get')) return false;
	if (imgboard_setting_get('ppa', '0') === '1') return true;
	$list = imgboard_ppa_boards();
	return $board === null ? count($list) > 0 : in_array($board, $list, true);
}

function imgboard_ppa_count(): int {
	global $mod, $config;
	if (!$mod || !hasPermission($config['mod']['ppa_approve'])) return 0;
	imgboard_ppa_table();
	$q = query('SELECT COUNT(*) AS c FROM ``imgboard_pending_posts`` WHERE ' . imgboard_my_boards_sql());
	$r = $q ? $q->fetch(PDO::FETCH_ASSOC) : null;
	return $r ? (int)$r['c'] : 0;
}

// Called from post.php right before the post would be inserted. Stashes the
// fully-prepared post (its files are already on disk) and shows the poster an
// "awaiting approval" page, then stops - the post is never inserted or built.
function imgboard_ppa_hold(string $board_uri, array $post): void {
	global $config;
	imgboard_ppa_table();
	// Tor/I2P visitors cannot be banned or flood-limited for long (they pick their own
	// pseudo-address), so the number of their posts waiting for staff is capped.
	if (imgboard_hs_label($post['ip'] ?? ($_SERVER['REMOTE_ADDR'] ?? '')) !== '') {
		$q = query("SELECT COUNT(*) FROM ``imgboard_pending_posts`` WHERE `ip` LIKE 'fdd0:%' OR `ip` LIKE 'fdd1:%'") or error(db_error());
		if ((int)$q->fetchColumn() >= IMGBOARD_HS_QUEUE_MAX) {
			undoImage($post);
			error('Too many posts from the hidden-service mirrors are waiting for approval. Try again later.');
		}
	}
	$preview = mb_substr(trim((string)($post['body_nomarkup'] ?? '')), 0, 255);
	$is_op = !empty($post['op']);
	$q = prepare("INSERT INTO ``imgboard_pending_posts``
		(`board`,`thread`,`is_op`,`subject`,`name`,`body_preview`,`num_files`,`ip`,`cookie_id`,`fp_hash`,`data`,`time`)
		VALUES (:b,:t,:op,:s,:n,:bp,:nf,:ip,:ck,:fp,:d,:time)");
	$q->bindValue(':b', $board_uri);
	if ($is_op || empty($post['thread'])) { $q->bindValue(':t', null, PDO::PARAM_NULL); }
	else { $q->bindValue(':t', (int)$post['thread'], PDO::PARAM_INT); }
	$q->bindValue(':op', $is_op ? 1 : 0, PDO::PARAM_INT);
	$q->bindValue(':s', ($post['subject'] ?? '') !== '' ? $post['subject'] : null);
	$q->bindValue(':n', ($post['name'] ?? '') !== '' ? $post['name'] : null);
	$q->bindValue(':bp', $preview);
	$q->bindValue(':nf', (int)($post['num_files'] ?? 0), PDO::PARAM_INT);
	$q->bindValue(':ip', $post['ip'] ?? ($_SERVER['REMOTE_ADDR'] ?? null));
	$q->bindValue(':ck', $post['cookie_id'] ?? null);
	$q->bindValue(':fp', $post['fp_hash'] ?? null);
	$q->bindValue(':d', json_encode($post));
	$q->bindValue(':time', time(), PDO::PARAM_INT);
	$q->execute() or error(db_error($q));

	imgboard_post_accepted();
	insertFloodPost($post); // held posts count towards the flood limits too

	if (function_exists('imgboard_notify_pending')) { imgboard_notify_pending($board_uri); }

	$idx = $config['root'] . $board_uri . '/' . $config['file_index'];
	$body = '<div class="ppa-held" style="text-align:center;margin:50px auto;max-width:620px;">'
		. '<h2>Post submitted</h2>'
		. '<p>Your post is awaiting staff approval. It will appear on the board once a moderator approves it.</p>'
		. '<p><a href="' . htmlspecialchars($idx, ENT_QUOTES) . '">Return to /' . htmlspecialchars($board_uri, ENT_QUOTES) . '/</a></p>'
		. '</div>';
	die(Element('page.html', [
		'config'    => $config,
		'title'     => 'Awaiting approval',
		'subtitle'  => '',
		'body'      => $body,
		'boardlist' => createBoardlist(false),
	]));
}

// Publish a previously-held post verbatim (on approval). Mirrors the tail of
// post.php: insert, backlinks, bump, and rebuild the thread/index/themes.
function imgboard_pending_commit(int $pending_id, string $board_uri, array $post): int {
	global $board, $config, $pdo;
	if (!openBoard($board_uri))
		error('The board this post was written for no longer exists. Reject the post to clear it.');
	if (empty($post['op']) && !threadExists($post['thread']))
		error('The thread this reply was written for no longer exists. Reject the post to clear it.');
	if (!empty($post['pass']) && !empty($post['files']))
		$post['files'] = imgboard_short_file_names($post['files'], $board['dir']);
	$post['id'] = $id = post($post);
	imgboard_ppa_delete($pending_id); // now, so that trouble further on cannot lead to a second copy
	$post['slug'] = slugify($post);

	if (!empty($post['tracked_cites']) && is_array($post['tracked_cites'])) {
		$rows = [];
		foreach ($post['tracked_cites'] as $cite) {
			$rows[] = '(' . $pdo->quote($board['uri']) . ', ' . (int)$id . ', ' . $pdo->quote($cite[0]) . ', ' . (int)$cite[1] . ')';
		}
		if ($rows) { query('INSERT INTO ``cites`` VALUES ' . implode(', ', $rows)); }
	}

	if (empty($post['op']) && strtolower((string)($post['email'] ?? '')) !== 'sage' && thread_can_bump($post['thread'])) {
		bumpThread($post['thread']);
	}

	buildThread(!empty($post['op']) ? $id : $post['thread']);
	buildIndex();
	Vichan\Functions\Theme\rebuild_themes(!empty($post['op']) ? 'post-thread' : 'post', $board['uri']);
	return $id;
}

// The held-posts queue lives on the combined /pending page (mod_pending_all);
// keep ?/ppa working by redirecting there.
function mod_ppa(Context $ctx) {
	global $config;
	header('Location: ?/' . imgboard_mod_ext('pending'), true, $config['redirect_http']);
}

function mod_ppa_toggle(Context $ctx, $board) {
	global $mod, $config;
	if (!hasPermission($config['mod']['ppa_toggle'] ?? 30))
		error($config['error']['noaccess']);
	$all = array_column(listBoards(), 'uri');
	if (!in_array($board, $all, true))
		error($config['error']['noboard']);
	if (!hasPermission($config['mod']['ppa_toggle'] ?? 30, $board))
		error($config['error']['noaccess']);
	// The old sitewide switch becomes an explicit list so one board can be switched on its own.
	$list = imgboard_setting_get('ppa', '0') === '1' ? $all : imgboard_ppa_boards();
	if (imgboard_setting_get('ppa', '0') === '1') imgboard_setting_set('ppa', '0');
	$on = !in_array($board, $list, true);
	$list = $on ? array_merge($list, [$board]) : array_values(array_diff($list, [$board]));
	imgboard_setting_set('ppa_boards', implode(',', array_unique($list)));
	modLog('Turned Post Pending approval ' . ($on ? 'ON' : 'OFF') . ' for /' . $board . '/', $board);
	header('Location: ?/' . imgboard_mod_ext('pending'), true, $config['redirect_http']);
}

// A held post, for whoever gets to it first. Anyone else waits until that is done and is then told.
function imgboard_ppa_take(int $id): array {
	global $config;
	if (!hasPermission($config['mod']['ppa_approve']))
		error($config['error']['noaccess']);
	imgboard_ppa_table();
	query("SELECT GET_LOCK('" . md5(__DIR__ . 'held post ' . $id) . "', 30)") or error(db_error()); // ends with the request
	$q = prepare("SELECT `board`,`data` FROM ``imgboard_pending_posts`` WHERE `id` = :id");
	$q->bindValue(':id', $id, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	if (!$row = $q->fetch(PDO::FETCH_ASSOC))
		error('That post is no longer waiting. Someone else may have dealt with it already.');
	if (!hasPermission($config['mod']['ppa_approve'], $row['board']))
		error($config['error']['noaccess']);
	$row['post'] = json_decode($row['data'], true) ?: [];
	return $row;
}

function imgboard_ppa_delete(int $id): void {
	$q = prepare("DELETE FROM ``imgboard_pending_posts`` WHERE `id` = :id");
	$q->bindValue(':id', $id, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
}

function mod_ppa_approve(Context $ctx, $id) {
	global $config;
	$id = (int)$id;
	$row = imgboard_ppa_take($id);
	if (!$row['post']) error('This held post cannot be read. Reject it to clear it.');
	$new = imgboard_pending_commit($id, $row['board'], $row['post']);
	modLog("Approved a held post (#$new)", $row['board']);
	header('Location: ?/' . imgboard_mod_ext('pending'), true, $config['redirect_http']);
}

function mod_ppa_reject(Context $ctx, $id) {
	global $config;
	$id = (int)$id;
	$row = imgboard_ppa_take($id);
	// Its files are on disk already.
	foreach ((array)($row['post']['files'] ?? []) as $f) {
		foreach (['file_path', 'thumb_path'] as $key) {
			if (!empty($f[$key]) && is_file($f[$key])) file_shred($f[$key]);
		}
	}
	imgboard_ppa_delete($id);
	imgboard_delete_post_polls($row['post']['body_nomarkup'] ?? '');
	modLog('Rejected a held post', $row['board']);
	header('Location: ?/' . imgboard_mod_ext('pending'), true, $config['redirect_http']);
}

/* ----------------------------------------------------------------------- *
 *  Staff notifications (approval-queue): an online poller (?/notify-poll) that
 *  open mod tabs read, plus offline Web Push. Push is a no-op until VAPID keys
 *  ($config['imgboard_vapid']) are set AND minishlink/web-push is installed
 *  (composer), so this ships inert. js/imgboard-staff-notify.js is the client.
 * ----------------------------------------------------------------------- */

// Total items in the approval queue the current mod can act on (pending files + links +
// held posts). Drives the title badge and the "N awaiting approval" notification.
function imgboard_notify_count(): int {
	global $mod, $config;
	$n = 0;
	if (function_exists('imgboard_pending_count')) {
		if (hasPermission($config['mod']['approve_files'])) $n += imgboard_pending_count('files');
		if (hasPermission($config['mod']['approve_links'])) $n += imgboard_pending_count('links');
	}
	if (function_exists('imgboard_ppa_count')) { $n += imgboard_ppa_count(); }
	if ($mod && hasPermission($config['mod']['reports'] ?? 10)) {
		try { if ($q = query('SELECT COUNT(*) FROM ``reports`` WHERE ' . imgboard_my_boards_sql())) { $n += (int)$q->fetchColumn(); } } catch (\Throwable $e) {}
	}
	$n += imgboard_fp_alerts_count();
	if (function_exists('imgboard_modreq_count')) { $n += imgboard_modreq_count(); } // 0 for roles that can't approve
	if ($mod && !empty($config['ban_appeals']) && hasPermission($config['mod']['view_ban_appeals'] ?? 20)) {
		try { if ($q = query("SELECT COUNT(*) FROM ``ban_appeals`` a JOIN ``bans`` b ON b.`id` = a.`ban_id` WHERE a.`denied` != 1 AND " . imgboard_my_boards_sql('b.`board`'))) { $n += (int)$q->fetchColumn(); } } catch (\Throwable $e) {}
	}
	return $n;
}

// JSON the client polls. Mod-only (mod.php sends non-mods to the login page, hence staff:0).
function mod_notify_poll(Context $ctx) {
	global $mod, $config;
	header('Content-Type: application/json');
	header('Cache-Control: no-store');
	if (!$mod) { echo '{"staff":0}'; return; }
	echo json_encode([
		'staff'   => 1,
		'pending' => imgboard_notify_count(),
		'vapid'   => $config['imgboard_vapid']['public'] ?? '',
	]);
}

function imgboard_push_table(): string {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_push_subs`` (
		`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
		`mod_id` int(11) DEFAULT NULL,
		`endpoint` varchar(512) NOT NULL,
		`p256dh` varchar(255) NOT NULL,
		`auth` varchar(255) NOT NULL,
		`time` int(11) NOT NULL,
		PRIMARY KEY (`id`),
		UNIQUE KEY `endpoint` (`endpoint`(191))
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());
	return 'imgboard_push_subs';
}

// Another page cannot send this content type without a CORS preflight, so it cannot
// change a staff member's push subscriptions with their cookie.
function imgboard_json_request(): bool {
	return stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') === 0;
}

function mod_notify_subscribe(Context $ctx) {
	global $mod;
	header('Content-Type: application/json');
	if (!$mod || !imgboard_json_request()) { echo '{"ok":0}'; return; }
	$d = json_decode((string)file_get_contents('php://input', false, null, 0, 8192), true);
	$ep = is_array($d) ? ($d['endpoint'] ?? '') : '';
	$p  = is_array($d) ? ($d['keys']['p256dh'] ?? '') : '';
	$a  = is_array($d) ? ($d['keys']['auth'] ?? '') : '';
	if (!is_string($ep) || !imgboard_push_endpoint_ok($ep) || !is_string($p) || $p === '' || !is_string($a) || $a === '') { echo '{"ok":0}'; return; }
	imgboard_push_table();
	$q = prepare("INSERT INTO ``imgboard_push_subs`` (`mod_id`,`endpoint`,`p256dh`,`auth`,`time`)
		VALUES (:m,:e,:p,:a,:t)
		ON DUPLICATE KEY UPDATE `mod_id`=:m2,`p256dh`=:p2,`auth`=:a2,`time`=:t2");
	$q->bindValue(':m', $mod['id'], PDO::PARAM_INT);
	$q->bindValue(':e', $ep);
	$q->bindValue(':p', $p);
	$q->bindValue(':a', $a);
	$q->bindValue(':t', time(), PDO::PARAM_INT);
	$q->bindValue(':m2', $mod['id'], PDO::PARAM_INT);
	$q->bindValue(':p2', $p);
	$q->bindValue(':a2', $a);
	$q->bindValue(':t2', time(), PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	echo '{"ok":1}';
}

function mod_notify_unsubscribe(Context $ctx) {
	global $mod;
	header('Content-Type: application/json');
	if (!$mod || !imgboard_json_request()) { echo '{"ok":0}'; return; }
	$d = json_decode((string)file_get_contents('php://input', false, null, 0, 8192), true);
	$ep = is_array($d) ? ($d['endpoint'] ?? '') : '';
	if (is_string($ep) && $ep !== '') {
		imgboard_push_table();
		// Only your own subscription.
		$q = prepare("DELETE FROM ``imgboard_push_subs`` WHERE `endpoint` = :e AND `mod_id` = :m");
		$q->bindValue(':m', $mod['id'], PDO::PARAM_INT);
		$q->bindValue(':e', $ep);
		$q->execute();
	}
	echo '{"ok":1}';
}

// Send a Web Push to the subscribed staff browsers that may act on it: $level is the permission it takes,
// $board where ('*' = on every board, null = anywhere). No-op unless VAPID keys are set and
// minishlink/web-push is installed. Gone subscriptions (404/410) are pruned. Failures are
// swallowed so a push problem never breaks the poster's request.
// shortcut: sends synchronously (curl_multi, ~one round-trip for all subs); move to the
//           queue/worker if the subscriber count grows large.
function imgboard_push_send(string $title, string $body, string $url, int $level, ?string $board = null): void {
	global $config;
	$pub = $config['imgboard_vapid']['public'] ?? '';
	$prv = $config['imgboard_vapid']['private'] ?? '';
	if ($pub === '' || $prv === '' || !class_exists('Minishlink\\WebPush\\WebPush')) { return; }
	try {
		imgboard_push_table();
		$rows = prepare("SELECT s.`id`, `endpoint`, `p256dh`, `auth` FROM ``imgboard_push_subs`` s JOIN ``mods`` m ON m.`id` = s.`mod_id`
			WHERE m.`type` >= :level" . ($board !== null ? " AND (FIND_IN_SET('*', m.`boards`) OR FIND_IN_SET(:board, m.`boards`))" : ''));
		$rows->bindValue(':level', $level, PDO::PARAM_INT);
		if ($board !== null) $rows->bindValue(':board', $board);
		$rows->execute();
		$subs = $rows->fetchAll(PDO::FETCH_ASSOC);
		if (!$subs) { return; }
		$webPush = new Minishlink\WebPush\WebPush([ 'VAPID' => [
			'subject'    => $config['imgboard_vapid']['subject'] ?? 'mailto:admin@example.com',
			'publicKey'  => $pub,
			'privateKey' => $prv,
		] ]);
		$payload = json_encode([ 'title' => $title, 'body' => $body, 'url' => $url ]);
		$byEndpoint = [];
		foreach ($subs as $s) {
			if (!imgboard_push_endpoint_ok($s['endpoint'])) continue;
			$byEndpoint[$s['endpoint']] = $s['id'];
			$webPush->queueNotification(
				Minishlink\WebPush\Subscription::create([
					'endpoint' => $s['endpoint'],
					'keys'     => [ 'p256dh' => $s['p256dh'], 'auth' => $s['auth'] ],
				]),
				$payload
			);
		}
		foreach ($webPush->flush() as $report) {
			$ep = $report->getEndpoint();
			if ($report->isSubscriptionExpired() && isset($byEndpoint[$ep])) {
				$del = prepare("DELETE FROM ``imgboard_push_subs`` WHERE `id` = :id");
				$del->bindValue(':id', $byEndpoint[$ep], PDO::PARAM_INT);
				$del->execute();
			}
		}
	} catch (\Throwable $e) { /* never break the caller */ }
}

// Fired when a post/image/link enters the approval queue (MPA/LPA in post.php, or a PPA
// hold). Online tabs poll ?/notify-poll themselves, so this only drives the offline push.
function imgboard_notify_pending(string $board = ''): void {
	global $config;
	$level = min($config['mod']['approve_files'], $config['mod']['approve_links'], $config['mod']['ppa_approve']);
	imgboard_push_send(
		'New post awaiting approval',
		'A post' . ($board !== '' ? ' on /' . $board . '/' : '') . ' is in the approval queue.',
		'/mod.php?/pending', $level, $board !== '' ? $board : null
	);
}

// Offline-push notify for a non-approval queue item (report / mod request / ban appeal).
// Online tabs see it through the ?/notify-poll count; this reaches closed browsers.
function imgboard_notify_item(string $what, string $url, int $level, ?string $board = null): void {
	imgboard_push_send('New ' . $what, 'A new ' . $what . ' is waiting in the queue.', $url, $level, $board);
}
