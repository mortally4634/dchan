<?php
/*
 *  Two-step login: a six-digit code from a phone app (TOTP, RFC 6238), on top of the password.
 *  Each staff member turns it on for their own account at ?/two-step. SHA-1, 6 digits and
 *  30 seconds are what every authenticator app supports.
 */
defined('TINYBOARD') or exit;

const IMGBOARD_TWOSTEP_BACKUPS = 8;
const IMGBOARD_BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

function imgboard_twostep_table(): string {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_twostep`` (
		`mod_id` int(11) NOT NULL,
		`secret` varchar(255) CHARACTER SET ascii NOT NULL,
		`active` tinyint(1) NOT NULL DEFAULT 0,
		`last_step` bigint NOT NULL DEFAULT 0,
		`backups` text NOT NULL,
		PRIMARY KEY (`mod_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());
	return 'imgboard_twostep';
}

function imgboard_base32_encode(string $raw): string {
	$bits = '';
	foreach (str_split($raw) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
	$out = '';
	foreach (str_split($bits, 5) as $five) $out .= IMGBOARD_BASE32[bindec(str_pad($five, 5, '0'))];
	return $out;
}

function imgboard_base32_decode(string $text): string {
	$bits = '';
	foreach (str_split($text) as $c) {
		if (($n = strpos(IMGBOARD_BASE32, $c)) === false) return '';
		$bits .= str_pad(decbin($n), 5, '0', STR_PAD_LEFT);
	}
	$out = '';
	foreach (str_split($bits, 8) as $eight) if (strlen($eight) === 8) $out .= chr(bindec($eight));
	return $out;
}

// The code for one 30-second step.
function imgboard_totp(string $secret, int $step): string {
	$h = hash_hmac('sha1', pack('J', $step), imgboard_base32_decode($secret), true);
	$n = unpack('N', substr($h, ord($h[19]) & 15, 4))[1] & 0x7fffffff;
	return str_pad((string)($n % 1000000), 6, '0', STR_PAD_LEFT);
}

// Which step a code belongs to (now, or one either side for a clock that is a little off), or 0.
function imgboard_totp_step(string $secret, string $code, int $now): int {
	if ($secret === '') return 0;
	$found = 0;
	for ($i = -1; $i <= 1; $i++) {
		$step = intdiv($now, 30) + $i;
		if (hash_equals(imgboard_totp($secret, $step), $code)) $found = $step;
	}
	return $found;
}

function imgboard_twostep_row(int $mod_id): ?array {
	imgboard_twostep_table();
	$q = prepare("SELECT * FROM ``imgboard_twostep`` WHERE `mod_id` = :id");
	$q->bindValue(':id', $mod_id, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

function imgboard_twostep_on(int $mod_id): bool {
	return !empty(imgboard_twostep_row($mod_id)['active']);
}

function imgboard_twostep_delete(int $mod_id): void {
	imgboard_twostep_table();
	$q = prepare("DELETE FROM ``imgboard_twostep`` WHERE `mod_id` = :id");
	$q->bindValue(':id', $mod_id, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
}

function imgboard_twostep_hash(string $backup): string {
	return hash('sha256', $backup); // 50 random bits each, and login attempts are limited
}

// Accept a code: true if this account needs none, or if the code is right. Every code works
// once: the UPDATE only succeeds for whoever gets there first.
function imgboard_twostep_check(int $mod_id, $code): bool {
	$row = imgboard_twostep_row($mod_id);
	if (!$row || !$row['active']) return true;
	if (!is_string($code) || strlen($code) > 40) return false;
	$code = strtolower(preg_replace('/[\s-]+/', '', $code));

	if (preg_match('/^\d{6}$/', $code)) {
		$step = imgboard_totp_step((string)imgboard_fp_decrypt($row['secret']), $code, time());
		if (!$step) return false;
		$q = prepare("UPDATE ``imgboard_twostep`` SET `last_step` = :step WHERE `mod_id` = :id AND `last_step` < :step2");
		$q->bindValue(':step', $step, PDO::PARAM_INT);
		$q->bindValue(':step2', $step, PDO::PARAM_INT);
	} else {
		$left = $all = json_decode($row['backups'], true) ?: [];
		$i = array_search(imgboard_twostep_hash($code), $left, true);
		if ($i === false) return false;
		unset($left[$i]);
		$q = prepare("UPDATE ``imgboard_twostep`` SET `backups` = :left WHERE `mod_id` = :id AND `backups` = :all");
		$q->bindValue(':left', json_encode(array_values($left)));
		$q->bindValue(':all', json_encode($all));
	}
	$q->bindValue(':id', $mod_id, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	return $q->rowCount() === 1;
}

// Start a new set-up: a secret that does nothing until a code from it has been typed in.
function imgboard_twostep_begin(int $mod_id): string {
	$secret = imgboard_base32_encode(random_bytes(20));
	$q = prepare("INSERT INTO ``imgboard_twostep`` (`mod_id`, `secret`, `active`, `last_step`, `backups`) VALUES (:id, :s, 0, 0, '[]')
		ON DUPLICATE KEY UPDATE `secret` = IF(`active` = 1, `secret`, VALUES(`secret`))");
	$q->bindValue(':id', $mod_id, PDO::PARAM_INT);
	$q->bindValue(':s', imgboard_fp_encrypt($secret));
	$q->execute() or error(db_error($q));
	return $secret;
}

// Turn it on. Returns the backup codes, shown this once.
function imgboard_twostep_activate(int $mod_id, int $step): array {
	$codes = [];
	for ($i = 0; $i < IMGBOARD_TWOSTEP_BACKUPS; $i++) {
		$codes[] = strtolower(substr(imgboard_base32_encode(random_bytes(7)), 0, 10));
	}
	$q = prepare("UPDATE ``imgboard_twostep`` SET `active` = 1, `last_step` = :step, `backups` = :b WHERE `mod_id` = :id AND `active` = 0");
	$q->bindValue(':step', $step, PDO::PARAM_INT);
	$q->bindValue(':b', json_encode(array_map('imgboard_twostep_hash', $codes)));
	$q->bindValue(':id', $mod_id, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	if ($q->rowCount() !== 1) error('Two-step login was already turned on.');
	return array_map(static fn($c) => substr($c, 0, 5) . '-' . substr($c, 5), $codes);
}

// ?/two-step - every staff member, for their own account only.
function mod_two_step(\Vichan\Context $ctx) {
	global $config, $mod;
	$id = (int)$mod['id'];
	$row = imgboard_twostep_row($id);
	$args = [ 'token' => make_secure_link_token('two-step'), 'codes' => null, 'error' => null ];

	if (isset($_POST['turn_on'])) {
		imgboard_confirm_password();
		if (!$row || $row['active']) error('Open the two-step login page again and start over.');
		$code = is_string($_POST['code'] ?? null) ? preg_replace('/\s+/', '', $_POST['code']) : '';
		$step = imgboard_totp_step((string)imgboard_fp_decrypt($row['secret']), $code, time());
		if ($step) {
			$args['codes'] = imgboard_twostep_activate($id, $step);
			modLog('Turned on two-step login');
			// Every session opened with only the password ends; this one is renewed.
			imgboard_setting_set('logout_' . $id, (string)(time() - 1));
			if (login($mod['username'], $_POST['confirm_password'])) setCookies();
		} else {
			$args['error'] = 'That code is not right. Check that the clock on your phone is correct, then try the newest code.';
		}
	} elseif (isset($_POST['turn_off'])) {
		imgboard_confirm_password();
		if (!imgboard_login_attempt('2:' . $id, IMGBOARD_LOGIN_MAX_FAILS))
			error('Too many wrong codes. Try again in ' . ceil(IMGBOARD_LOGIN_LOCKOUT / 60) . ' minutes.');
		if (!imgboard_twostep_check($id, $_POST['code'] ?? '')) {
			modLog('Wrong code when turning off two-step login');
			error('That code is not right.');
		}
		imgboard_login_clear('2:' . $id);
		imgboard_twostep_delete($id);
		modLog('Turned off two-step login');
		header('Location: ?/' . imgboard_mod_ext('two-step'), true, $config['redirect_http']);
		return;
	}

	$row = imgboard_twostep_row($id);
	$args['on'] = !empty($row['active']);
	$args['left'] = $args['on'] ? count(json_decode($row['backups'], true) ?: []) : 0;
	if (!$args['on']) {
		// After a wrong code keep the same key: the phone already has it.
		$secret = $args['error'] ? (string)imgboard_fp_decrypt($row['secret']) : imgboard_twostep_begin($id);
		$site = preg_replace('/[^A-Za-z0-9.-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'site'));
		$args['secret'] = trim(chunk_split($secret, 4, ' '));
		$args['uri'] = 'otpauth://totp/' . rawurlencode($site . ':' . $mod['username']) . '?secret=' . $secret . '&issuer=' . rawurlencode($site);
	}
	mod_page(_('Two-step login'), 'mod/two_step.html', $args, $mod);
}
