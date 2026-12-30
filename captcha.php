<?php
/*
 * captcha.php - dchan no-JS captcha (dynamic image endpoint)
 *
 * GET /captcha.php renders a GD PNG challenge, stores the expected answer in the
 * shared `captchas` table keyed by a cookie it sets (imgboard_captcha_id), and
 * streams the image with no-store headers. The post form embeds
 * <img src="/captcha.php"> plus a text field; post.php verifies the typed answer
 * against the stored one and consumes it (one-shot). No JavaScript and no
 * third-party service - the challenge is a rasterised image, so the answer is
 * never present in the page markup.
 *
 * Two modes (imgboard_captcha_mode setting, default 'puzzle'):
 *   - 'puzzle': a randomly chosen reasoning task - count the shapes, small sum,
 *     pick the odd-category word, or type a token backwards. OCR alone is not
 *     enough (the shape-count task has no readable text at all), and the task
 *     type varies, so a generic solver can't be pointed at it. Easy for a human.
 *   - 'text': the classic distorted 5-char code (legacy fallback).
 * Any error building/rendering the puzzle falls back to the text code, so a GD
 * edge case can never stop people posting.
 *
 * (The bundled vichan captcha is unusable here: inc/captcha/entrypoint.php is
 * JS-only with placeholder DB credentials. This is a self-contained replacement.)
 */
require_once 'inc/bootstrap.php';

const IMGBOARD_CAPTCHA_EXTRA = 'imgboard';
const IMGBOARD_CAPTCHA_TTL   = 600; // seconds a code stays valid
const IMGBOARD_CAPTCHA_BG     = [246, 246, 242];

// The schema ships `captchas`; create defensively so a fresh DB still works.
query("CREATE TABLE IF NOT EXISTS ``captchas`` (
	`cookie` VARCHAR(50), `extra` VARCHAR(200), `text` VARCHAR(255), `created_at` INT(11),
	PRIMARY KEY (`cookie`,`extra`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());

// Expire old codes in this namespace.
$cl = prepare("DELETE FROM ``captchas`` WHERE `extra` = :e AND `created_at` < :t");
$cl->bindValue(':e', IMGBOARD_CAPTCHA_EXTRA);
$cl->bindValue(':t', time() - IMGBOARD_CAPTCHA_TTL, PDO::PARAM_INT);
$cl->execute();

$mode = 'puzzle';
try {
	if (function_exists('imgboard_setting_get') && imgboard_setting_get('imgboard_captcha_mode', 'puzzle') === 'text') {
		$mode = 'text';
	}
} catch (\Throwable $e) { /* settings not ready; keep the default */ }

// Build the challenge: [answer-string, GD image]. On any failure in puzzle mode,
// fall back to the always-works text code so posting is never blocked.
try {
	list($answer, $im) = $mode === 'puzzle' ? imgboard_captcha_puzzle() : imgboard_captcha_text();
} catch (\Throwable $e) {
	list($answer, $im) = imgboard_captcha_text();
}

$cid = bin2hex(random_bytes(16));
$ins = prepare("REPLACE INTO ``captchas`` (`cookie`, `extra`, `text`, `created_at`) VALUES (:c, :e, :t, :ts)");
$ins->bindValue(':c', $cid);
$ins->bindValue(':e', IMGBOARD_CAPTCHA_EXTRA);
$ins->bindValue(':t', (string)$answer);
$ins->bindValue(':ts', time(), PDO::PARAM_INT);
$ins->execute() or error(db_error($ins));

setcookie('imgboard_captcha_id', $cid, [
	'expires'  => time() + IMGBOARD_CAPTCHA_TTL,
	'path'     => '/',
	'secure'   => !empty($_SERVER['HTTPS']) || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https',
	'httponly' => true,
	'samesite' => 'Lax',
]);

header('Content-Type: image/png');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
imagepng($im);
imagedestroy($im);

/* ----------------------------------------------------------------------- *
 *  Rendering helpers
 * ----------------------------------------------------------------------- */

// Fresh canvas with the standard background and light speckle noise.
function imgboard_captcha_canvas(int $w, int $h) {
	$im = imagecreatetruecolor($w, $h);
	list($r, $g, $b) = IMGBOARD_CAPTCHA_BG;
	imagefilledrectangle($im, 0, 0, $w, $h, imagecolorallocate($im, $r, $g, $b));
	$dots = (int) ($w * $h / 24);
	for ($i = 0; $i < $dots; $i++) {
		$c = imagecolorallocate($im, random_int(175, 225), random_int(175, 225), random_int(175, 225));
		imagesetpixel($im, random_int(0, $w - 1), random_int(0, $h - 1), $c);
	}
	return $im;
}

// A few wavy confusion strokes over the whole image.
function imgboard_captcha_confuse($im, int $w, int $h, int $lines = 3): void {
	for ($i = 0; $i < $lines; $i++) {
		$c = imagecolorallocate($im, random_int(90, 150), random_int(90, 150), random_int(90, 150));
		$ly = random_int(8, max(9, $h - 8));
		$px = 0; $py = $ly;
		for ($x = 0; $x <= $w; $x += 8) {
			$yy = $ly + (int) (sin($x / 17 + $i) * 7);
			imageline($im, $px, $py, $x, $yy, $c);
			$px = $x; $py = $yy;
		}
	}
}

// Draw $s as scaled, vertically jittered glyphs, centred on $cx at vertical
// middle $cy. The scale auto-shrinks (down to 2) so the line always fits $maxw.
function imgboard_captcha_text_line($im, string $s, int $cx, int $cy, int $maxw, int $maxscale = 3): void {
	$font = 5;
	$fw = imagefontwidth($font);
	$fh = imagefontheight($font);
	list($br, $bg, $bb) = IMGBOARD_CAPTCHA_BG;
	$n = strlen($s);
	$scale = $maxscale;
	for (; $scale > 1; $scale--) {
		if ($n * ($fw * $scale + $scale) <= $maxw) break;
	}
	$step = $fw * $scale + $scale;
	$gw = $fw * $scale;
	$gh = $fh * $scale;
	$x = $cx - intdiv($n * $step, 2);
	for ($i = 0; $i < $n; $i++) {
		$ch = $s[$i];
		if ($ch === ' ') { $x += $step; continue; }
		$tmp = imagecreatetruecolor($fw, $fh);
		imagefilledrectangle($tmp, 0, 0, $fw, $fh, imagecolorallocate($tmp, $br, $bg, $bb));
		$fg = imagecolorallocate($tmp, random_int(0, 65), random_int(0, 65), random_int(0, 90));
		imagestring($tmp, $font, 0, 0, $ch, $fg);
		$y = $cy - intdiv($gh, 2) + random_int(-4, 4);
		imagecopyresampled($im, $tmp, $x, $y, 0, 0, $gw, $gh, $fw, $fh);
		imagedestroy($tmp);
		$x += $step;
	}
}

// One filled shape centred at ($cx,$cy) with radius $r. Version-safe polygon call.
function imgboard_captcha_shape($im, string $kind, int $cx, int $cy, int $r, int $color): void {
	if ($kind === 'circle') {
		imagefilledellipse($im, $cx, $cy, $r * 2, $r * 2, $color);
	} elseif ($kind === 'square') {
		imagefilledrectangle($im, $cx - $r, $cy - $r, $cx + $r, $cy + $r, $color);
	} else { // triangle
		$pts = [$cx, $cy - $r, $cx - $r, $cy + $r, $cx + $r, $cy + $r];
		if (PHP_VERSION_ID >= 80100) {
			imagefilledpolygon($im, $pts, $color);
		} else {
			imagefilledpolygon($im, $pts, 3, $color);
		}
	}
}

/* ----------------------------------------------------------------------- *
 *  Challenges  -> [answer-string, GD image]
 * ----------------------------------------------------------------------- */

// Legacy distorted 5-char code. Also the fallback for any puzzle failure.
function imgboard_captcha_text(): array {
	$charset = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
	$code = '';
	for ($i = 0; $i < 5; $i++) $code .= $charset[random_int(0, strlen($charset) - 1)];
	$w = 200; $h = 70;
	$im = imgboard_captcha_canvas($w, $h);
	imgboard_captcha_text_line($im, $code, intdiv($w, 2), intdiv($h, 2), $w - 24, 3);
	imgboard_captcha_confuse($im, $w, $h, 3);
	return [$code, $im];
}

function imgboard_captcha_puzzle(): array {
	// Weighted pick: the shape count (no OCR foothold) leads.
	$bag = ['count', 'count', 'count', 'math', 'math', 'word', 'word', 'reverse'];
	switch ($bag[random_int(0, count($bag) - 1)]) {
		case 'math':    return imgboard_captcha_math();
		case 'word':    return imgboard_captcha_word();
		case 'reverse': return imgboard_captcha_reverse();
		default:        return imgboard_captcha_count();
	}
}

// Small arithmetic: "7 + 5 = ?" -> "12" (sums/differences, never negative).
function imgboard_captcha_math(): array {
	$a = random_int(2, 9);
	$b = random_int(2, 9);
	if (random_int(0, 1) === 0) {
		$ans = $a + $b; $op = '+';
	} else {
		if ($b > $a) { $t = $a; $a = $b; $b = $t; }
		$ans = $a - $b; $op = '-';
	}
	$w = 240; $h = 90;
	$im = imgboard_captcha_canvas($w, $h);
	imgboard_captcha_text_line($im, "$a $op $b = ?", intdiv($w, 2), intdiv($h, 2), $w - 24, 3);
	imgboard_captcha_confuse($im, $w, $h, 3);
	return [(string) $ans, $im];
}

// Odd-category word: show three words, ask for the one of a named category.
function imgboard_captcha_word(): array {
	$cats = [
		'animal' => ['WOLF', 'BEAR', 'FROG', 'GOAT', 'DUCK', 'LION', 'HARE', 'DEER', 'CRAB', 'MOLE'],
		'colour' => ['RED', 'BLUE', 'GREEN', 'BLACK', 'WHITE', 'PINK', 'GRAY', 'PURPLE'],
		'fruit'  => ['APPLE', 'GRAPE', 'LEMON', 'MANGO', 'PEACH', 'PLUM', 'PEAR', 'KIWI'],
	];
	$labels = ['animal' => 'ANIMAL', 'colour' => 'COLOUR', 'fruit' => 'FRUIT'];
	$keys = array_keys($cats);
	$target = $keys[random_int(0, count($keys) - 1)];
	$others = array_values(array_diff($keys, [$target]));

	$answer = $cats[$target][random_int(0, count($cats[$target]) - 1)];
	$words = [$answer];
	// Two distractors, each from a different non-target category.
	foreach ($others as $oc) {
		$words[] = $cats[$oc][random_int(0, count($cats[$oc]) - 1)];
	}
	shuffle($words);

	$w = 400; $h = 120;
	$im = imgboard_captcha_canvas($w, $h);
	imgboard_captcha_text_line($im, 'TYPE THE ' . $labels[$target], intdiv($w, 2), 30, $w - 20, 2);
	$slot = intdiv($w, count($words));
	foreach ($words as $i => $word) {
		imgboard_captcha_text_line($im, $word, $slot * $i + intdiv($slot, 2), 82, $slot - 10, 2);
	}
	imgboard_captcha_confuse($im, $w, $h, 2);
	return [$answer, $im];
}

// Type a short token backwards.
function imgboard_captcha_reverse(): array {
	$charset = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
	$token = '';
	for ($i = 0; $i < 4; $i++) $token .= $charset[random_int(0, strlen($charset) - 1)];
	$w = 260; $h = 110;
	$im = imgboard_captcha_canvas($w, $h);
	imgboard_captcha_text_line($im, 'TYPE IT BACKWARDS', intdiv($w, 2), 28, $w - 16, 2);
	imgboard_captcha_text_line($im, $token, intdiv($w, 2), 78, $w - 30, 3);
	imgboard_captcha_confuse($im, $w, $h, 2);
	return [strrev($token), $im];
}

// Count one kind of shape among distractors of the other kinds. No readable
// text names the shapes, so OCR gives nothing; it needs real shape recognition.
function imgboard_captcha_count(): array {
	$kinds = ['circle', 'square', 'triangle'];
	$plural = ['circle' => 'CIRCLES', 'square' => 'SQUARES', 'triangle' => 'TRIANGLES'];
	$target = $kinds[random_int(0, count($kinds) - 1)];
	$others = array_values(array_diff($kinds, [$target]));

	$targetN = random_int(2, 5);
	$distractN = random_int(2, 4);

	// Build the shape list, then scatter into a jittered grid.
	$list = array_fill(0, $targetN, $target);
	for ($i = 0; $i < $distractN; $i++) $list[] = $others[random_int(0, count($others) - 1)];
	shuffle($list);

	$w = 420; $h = 150;
	$im = imgboard_captcha_canvas($w, $h);
	imgboard_captcha_text_line($im, 'HOW MANY ' . $plural[$target] . '?', intdiv($w, 2), 26, $w - 16, 2);

	$cols = 6; $rows = 2;
	$cells = range(0, $cols * $rows - 1);
	shuffle($cells);
	$cellW = intdiv($w, $cols);
	$areaTop = 52; $areaH = $h - $areaTop - 6;
	$cellH = intdiv($areaH, $rows);
	foreach ($list as $i => $kind) {
		$cell = $cells[$i];
		$cxBase = ($cell % $cols) * $cellW + intdiv($cellW, 2);
		$cyBase = $areaTop + intdiv($cell, $cols) * $cellH + intdiv($cellH, 2);
		$cx = $cxBase + random_int(-6, 6);
		$cy = $cyBase + random_int(-5, 5);
		$r = random_int(11, 16);
		$color = imagecolorallocate($im, random_int(20, 120), random_int(20, 120), random_int(30, 140));
		imgboard_captcha_shape($im, $kind, $cx, $cy, $r, $color);
	}
	imgboard_captcha_confuse($im, $w, $h, 2);
	return [(string) $targetN, $im];
}
