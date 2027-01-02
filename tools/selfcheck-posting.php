<?php
// Self-check for what decides about a post: filters, look-alike text, ban lengths, file names.
// Changes nothing. Run: docker compose exec -T -u www-data -w /var/www php php tools/selfcheck-posting.php
require 'inc/bootstrap.php';
require_once 'inc/bans.php';

$fail = 0;
function chk($cond, $msg) { global $fail; if (!$cond) { echo "FAIL $msg\n"; $fail++; } }

// The child abuse filter: clear wording bans, doubtful wording waits for staff, the rest passes.
$post = fn($text) => ['body_nomarkup' => $text, 'body' => $text, 'subject' => '', 'name' => ''];
foreach (['selling child porn here', 'child porn mega folder'] as $text)
	chk(imgboard_csam_spam_check($post($text)), "bans: $text");
foreach (['you need the cp command', 'laws against child porn are good', 'free cheese pizza at the party'] as $text) {
	chk(!imgboard_csam_spam_check($post($text)), "does not ban: $text");
	chk(imgboard_csam_doubtful($post($text)), "holds: $text");
}
foreach (['hello world', 'my child likes this game', 'I love cheese pizza'] as $text)
	chk(!imgboard_csam_spam_check($post($text)) && !imgboard_csam_doubtful($post($text)), "passes: $text");

// Two different texts are never the same text, whatever the alphabet.
$hashes = array_map('make_comment_hex', ['привет как дела', 'совсем другое', 'こんにちは', 'さようなら', '12345', '67890', 'hello', 'goodbye']);
chk(count(array_unique($hashes)) === count($hashes), 'different texts have different hashes');
chk(make_comment_hex('Hello!!') === make_comment_hex('hello'), 'case and punctuation do not matter');

chk(Bans::parse_time('1w3d') > time() + 9 * 86400, 'ban length 1w3d');

$names = [];
for ($i = 0; $i < 200; $i++) $names[imgboard_random_letters(16)] = true;
chk(count($names) === 200, 'waiting file names are random');

chk(imgboard_my_boards_sql() === '0', 'without a login, no board is yours');

echo $fail ? "FAILED $fail\n" : "all posting checks passed\n";
exit($fail ? 1 : 0);
