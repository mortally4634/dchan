<?php

/*
 *  Who counts as one visitor, and how often they may do something.
 *
 *  An IPv6 connection owns a whole /64 network and can use a new address for every request,
 *  so limits and bans on one IPv6 address stop nobody. Public IPv6 is counted per /64.
 *  Everything else keeps its exact address, including the made-up fdd0:/fdd1: addresses that
 *  tell Tor and I2P visitors apart. nginx.conf ($client_net) follows the same rule.
 */

defined('TINYBOARD') or exit;

function imgboard_client_key(?string $ip = null): string {
	$ip = $ip ?? (string)($_SERVER['REMOTE_ADDR'] ?? '');
	$bin = strpos($ip, ':') !== false ? @inet_pton($ip) : false;
	if ($bin === false || strlen($bin) !== 16 || (ord($bin[0]) & 0xE0) !== 0x20) return $ip;
	return inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
}

// First and last address of the visitor's network, for comparing with INET6_ATON(column).
function imgboard_client_range(?string $ip = null): array {
	$key = imgboard_client_key($ip);
	if (substr($key, -3) !== '/64') {
		$bin = (string)@inet_pton($key);
		return [$bin, $bin];
	}
	$net = substr(inet_pton(substr($key, 0, -3)), 0, 8);
	return [$net . str_repeat("\0", 8), $net . str_repeat("\xff", 8)];
}

function imgboard_rate_table(): void {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_rate`` (
		`what` varchar(20) CHARACTER SET ascii NOT NULL,
		`client` varchar(45) CHARACTER SET ascii NOT NULL,
		`n` int unsigned NOT NULL,
		`until` int unsigned NOT NULL,
		PRIMARY KEY (`what`, `client`), KEY `until` (`until`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());
}

// Count one event for this visitor and return how many there were in the current window.
function imgboard_rate_hit(string $what, int $seconds): int {
	imgboard_rate_table();
	$now = time();
	$q = prepare("INSERT INTO ``imgboard_rate`` (`what`, `client`, `n`, `until`) VALUES (:w, :c, 1, :end)
		ON DUPLICATE KEY UPDATE `n` = IF(`until` <= :now, 1, `n` + 1), `until` = IF(`until` <= :now2, :end2, `until`)");
	$q->bindValue(':w', $what);
	$q->bindValue(':c', imgboard_client_key());
	foreach ([':end' => $now + $seconds, ':end2' => $now + $seconds, ':now' => $now, ':now2' => $now] as $k => $v)
		$q->bindValue($k, $v, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	if (random_int(1, 200) === 1) query("DELETE FROM ``imgboard_rate`` WHERE `until` <= $now");
	return imgboard_rate_count($what);
}

function imgboard_rate_count(string $what): int {
	imgboard_rate_table();
	$q = prepare("SELECT `n` FROM ``imgboard_rate`` WHERE `what` = :w AND `client` = :c AND `until` > :now");
	$q->bindValue(':w', $what);
	$q->bindValue(':c', imgboard_client_key());
	$q->bindValue(':now', time(), PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	return (int)$q->fetchColumn();
}

const IMGBOARD_CAPTCHA_MAX_WRONG = 10;
const IMGBOARD_CAPTCHA_WINDOW = 600;

// One post per visitor at a time. Without this, posts sent at the same moment all pass the
// flood check before any of them is counted. The lock also ends with the database connection.
function imgboard_post_lock(bool $release = false): void {
	$q = prepare($release ? 'SELECT RELEASE_LOCK(:k)' : 'SELECT GET_LOCK(:k, 1)');
	$q->bindValue(':k', 'post_' . md5(__DIR__ . imgboard_client_key()));
	$q->execute() or error(db_error($q));
	if ((int)$q->fetchColumn() !== 1 && !$release) {
		error('Another post from your connection is still being processed. Wait a moment and try again.');
	}
}
