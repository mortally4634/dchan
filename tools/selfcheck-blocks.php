<?php
// Self-check for inc/blocks.php (networks, keeping two sites the same) and inc/mod/surveys.php (reading answers and forms).
// Run: docker compose exec -T -u www-data -w /var/www php php tools/selfcheck-blocks.php
define('TINYBOARD', 1);
$inc = is_file(__DIR__ . '/../inc/blocks.php') ? __DIR__ . '/../inc' : '/var/www/inc';
$config = ['mod' => [], 'cookies' => ['salt' => 'x']];
require "$inc/blocks.php";
require "$inc/mod/surveys.php";

$fail = 0;
function chk($cond, $msg) { global $fail; if (!$cond) { echo "FAIL $msg\n"; $fail++; } }

foreach (['1.2.3.0/24' => '1.2.3', '1.2.3.4/16' => null, '1.2.3.4' => null, '2001:DB8:1::/48' => '2001:db8:1', '2001:db8::/48' => '2001:db8:0',
	'2001:db8:1:2::/64' => '2001:db8:1:2', '2001:db8:1::/64' => '2001:db8:1:0', '2001:db8::/32' => null, '../x/24' => null] as $cidr => $flag) {
	chk(imgboard_net_flag($cidr) === $flag, "network flag of $cidr");
}
chk(imgboard_ip_line_key(' 2001:DB8::1 # Note') === '2001:db8::1' && imgboard_ip_line_key('# only a note') === '', 'address lines');

$none = ['ips' => [], 'fps' => [], 'words' => [], 'links' => [], 'hashes' => []];
$same = ['ips' => ['1.1.1.1', '2.2.2.2']] + $none;
$a = ['ips' => ['1.1.1.1' => '1.1.1.1 # a', '3.3.3.3' => '3.3.3.3'], 'synced' => $same] + $none;
$b = ['ips' => ['1.1.1.1' => '1.1.1.1 # b', '2.2.2.2' => '2.2.2.2', '4.4.4.4' => '4.4.4.4 # new'], 'synced' => $same] + $none;
chk(imgboard_blocks_plan($a, $b)['ips'] === ['add' => ['4.4.4.4' => '4.4.4.4 # new'], 'remove' => []], 'new entries come over, removed ones stay away');
chk(imgboard_blocks_plan($b, $a)['ips'] === ['add' => ['3.3.3.3' => '3.3.3.3'], 'remove' => ['2.2.2.2' => '2.2.2.2']], 'an entry removed there goes here too');
$first = imgboard_blocks_plan(['synced' => []] + $a, ['synced' => []] + $b)['ips'];
chk(count($first['add']) === 2 && !$first['remove'], 'a first sync removes nothing');
$hashes = ['hashes' => ['123' => '123']] + $none;
chk(array_keys(imgboard_blocks_plan(['synced' => []] + $none, ['synced' => []] + $hashes)['hashes']['add']) === [123], 'a key made of digits');

$questions = [
	['text' => 'A', 'kind' => 'one', 'options' => ['x', 'y'], 'required' => true],
	['text' => 'B', 'kind' => 'many', 'options' => ['x', 'y', 'z'], 'required' => false],
	['text' => 'C', 'kind' => 'text', 'options' => [], 'required' => false],
];
chk(imgboard_survey_read($questions, ['1', ['2', '0', '2'], " hi\r\nyou "]) === [[1], [0, 2], "hi\nyou"], 'answers are read');
chk(imgboard_survey_read($questions, ['0']) === [[0], [], ''], 'optional ones may stay empty');
foreach ([null, 'x', [], ['2'], ['-1'], ['0 '], [['0', '1']], [[['0']]], ['0', ['9']], ['0', [], str_repeat('a', 2001)]] as $bad) {
	chk(is_string(imgboard_survey_read($questions, $bad)), 'refused: ' . json_encode($bad));
}
chk(is_string(imgboard_survey_read([$questions[2]], [' '])), 'an empty answer is no answer');

chk(preg_match('/\A12-[a-f0-9]{16}\z/', imgboard_survey_code(12)) && substr(imgboard_survey_code(12), 3) !== substr(imgboard_survey_code(13), 3), 'every survey has its own code');
foreach ([null, [], '', '12', '12-', '12-0123456789abcdef', imgboard_survey_code(12) . "\n", '13' . substr(imgboard_survey_code(12), 2)] as $bad) {
	chk(imgboard_survey_by_code($bad) === null, 'refused link: ' . json_encode($bad));
}

list($s, $error) = imgboard_survey_form(['title' => " T\n", 'closes' => '2027-01-31', 'q' => ['', 'Q'], 'kind' => ['one', 'one'], 'options' => ['', "a\n\n a \r\nb"], 'required' => '1'], true);
chk($error === null && $s['title'] === 'T' && $s['questions'] === [['text' => 'Q', 'kind' => 'one', 'options' => ['a', 'b'], 'required' => true]] && $s['closes'] === gmmktime(0, 0, 0, 2, 1, 2027), 'a survey form');
foreach (['1' => true, '' => false] as $tick => $want) {
	$q = imgboard_survey_form(['title' => 'T', 'q' => ['Q', 'W'], 'kind' => ['many', 'text'], 'options' => ["a\nb"], 'required' => (string)$tick], true)[0]['questions'];
	chk(array_column($q, 'required') === [$want, $want], 'every question or none must be answered: ' . json_encode($want));
}
foreach ([['title' => ''], ['closes' => '2027-02-31'], ['q' => []], ['q' => ['']], ['options' => ['a']], ['kind' => 'x', 'options' => 'a']] as $bad) {
	chk(imgboard_survey_form($bad + ['title' => 'T', 'q' => ['Q'], 'kind' => ['one'], 'options' => ["a\nb"]], true)[1] !== null, 'refused form: ' . json_encode($bad));
}

echo $fail ? "FAILED $fail\n" : "all block and survey checks passed\n";
exit($fail ? 1 : 0);
