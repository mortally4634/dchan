<?php
/*
 *  Text lint for everything visitors and staff can read. Run: php tools/selfcheck-text.php
 *  Finds misspellings, doubled words, sentences or tags run together, and stray spaces before
 *  punctuation, in templates and in the text strings of the PHP files. Exits 1 on a finding.
 */
chdir(dirname(__DIR__));

const MISSPELLED = 'accross adress adresses agressive alot alright allready alway arbitary atleast availible becuase beleive catagory cant commited compatability comming completly configuraton consistant definately dependancy desciption diffrent dissapear doesnt dont embeded enviroment exmaple existant experiance explaination facist familar feild finaly foward goverment gaurd happend heirarchy immediatly independant infomation inital instaled intial interupt isnt knowlege lenght libary maintainance managment messsage mispell neccessary noticable occured occurence occurrance ommit openning orginal overriden paramater particulary peice permanantly permision posible preceeding prefered privelege privilage proccess programatically propery psuedo publically queires recieve recieved recomend refered relevent remeber reponse reqest retreive satisifed seperate seperated shoudl similiar sofware specifed succesful succesfully sucess supress suprise teh thier threshhold togehter tommorow treshold truely unecessary unfortunatly untill usefull vaild visable wether wich writting wont yeild';

function text_problems(string $text): array {
	static $bad = null;
	if ($bad === null) $bad = array_fill_keys(explode(' ', MISSPELLED), true);
	$found = [];
	preg_match_all("/[A-Za-z]+(?:['\u{2019}][A-Za-z]+)?/u", $text, $m);
	foreach ($m[0] as $w) if (isset($bad[strtolower($w)])) $found[] = "misspelled: $w";
	if (preg_match('/\b(?!(?:had|that|bye|ha|no|very)\b)([a-z]{2,})[ \t]+\1\b/i', $text, $m)) $found[] = 'doubled word: ' . $m[0];
	if (preg_match('/[a-z]{2,}[.!?](?:[A-Z][a-z]+|IP|A)\b(?!\()/', $text, $m)) $found[] = 'no space after the full stop: ' . $m[0];
	if (preg_match('/[a-z],[A-Za-z]{3,} [a-z]/', $text, $m)) $found[] = 'no space after the comma: ' . $m[0];
	if (preg_match('/[a-z] [,.;](?=\s|$)/', $text, $m)) $found[] = 'space before punctuation: ' . $m[0];
	return $found;
}

// Readable text of a template: tags that join words stay joined, everything else splits.
function template_text(string $html): string {
	$html = preg_replace(['/\{#.*?#\}/s', '~<(script|style|pre|code|textarea)\b.*?</\1>~is', '/<!--.*?-->/s'], ' ', $html);
	$html = preg_replace('/\{%-?\s*(?:trans|endtrans)\s*-?%\}/', '', $html);
	$html = preg_replace('/\{%-?\s*else.*?%\}/s', "\n", $html); // the two branches never print together
	$html = preg_replace(['/\{%.*?%\}/s', '/\{\{.*?\}\}/s'], ['', 'X'], $html); // a condition can sit inside a word or before a full stop
	$html = preg_replace('~</?(?:a|b|i|em|strong|span|small|u|label)\b[^>]*>~i', '', $html);
	return html_entity_decode(preg_replace('/<[^>]*>/', "\n", $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

// Text strings of a PHP file: at least three words, and not a query, path or pattern.
function php_texts(string $code): array {
	$out = [];
	foreach (token_get_all($code) as $t) {
		if (!is_array($t) || !in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) continue;
		$s = $t[1];
		if (preg_match('/\b(?:SELECT|INSERT|UPDATE|DELETE|CREATE|REPLACE|ALTER) |``|:\w+ ,|\\\\[pdswbxAz]|\(\?/', $s)) continue;
		$s = preg_replace(['~<(script|style)\b.*?</\1>~is', '~</?(?:p|div|li|ul|h\d|br|td|tr)\b[^>]*>~i'], ['', "\n"], $s);
		$s = strip_tags($s);
		if (preg_match_all('/\b[a-z]{2,}\b/i', $s) >= 3) $out[] = [$t[2], trim($s, "'\"")];
	}
	return $out;
}

$fail = 0;
foreach ([ // the lint has to work before it can vouch for anything
	['Every page exceptthe mod panel recieve', 1], ['blocks vpn spam.IPv4 and IPv6 too.Next', 1], ['at the the edge', 1],
	['This is fine. It costs 1.5 seconds, e.g. on example.com, and that that is allowed.', 0], ['Open inc/config.php, then save.', 0],
] as list($text, $want)) {
	if ((count(text_problems($text)) > 0) !== (bool)$want) { echo "SELF-TEST FAILED: $text\n"; $fail++; }
}

$files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator('.', FilesystemIterator::SKIP_DOTS),
	fn($f) => !($f->isDir() && in_array($f->getFilename(), ['vendor', '.git', '.claude', 'cache', 'static', 'locale', 'lib', 'local-instances', 'tmp'], true))));
$checked = 0;
foreach ($files as $f) {
	$path = substr($f->getPathname(), 2);
	$texts = [];
	if (preg_match('~^templates/.*\.html$~', $path)) {
		foreach (explode("\n", template_text(file_get_contents($path))) as $line) $texts[] = [0, $line];
	} elseif (substr($path, -4) === '.php' && !preg_match('~^tools/selfcheck~', $path)) {
		$texts = php_texts(file_get_contents($path));
	} else continue;
	$checked++;
	foreach ($texts as list($line, $text)) {
		foreach (text_problems($text) as $p) { echo $path . ($line ? ":$line" : '') . "  $p\n"; $fail++; }
	}
}
echo $fail ? "$fail problem(s) in $checked files\n" : "text OK ($checked files)\n";
exit($fail ? 1 : 0);
