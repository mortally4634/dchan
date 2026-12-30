<?php
/*
 *  HTML minifier used by Element(). Line breaks between layout tags are dropped; a line break
 *  inside a sentence becomes a space, so wrapped template text never loses one.
 */
defined('TINYBOARD') or exit;

function imgboard_minify_html(string $body): string {
	$protected = [];
	$body = preg_replace_callback('#<(textarea|pre|script)\b[^>]*>.*?</\1>#is', function ($m) use (&$protected) {
		$key = "\x02IMGBOARDKEEP" . count($protected) . "\x02";
		$protected[$key] = $m[0];
		return $key;
	}, $body) ?? $body;

	$prose = 'a|abbr|b|code|em|i|kbd|q|strong';
	$out = preg_replace([
		"~(</(?:$prose)>)[\\t\\r\\n]+(?=<(?:$prose)\\b)~i",            // <b>one</b> <i>two</i>
		'~(?<=>)[\t\r\n]+(?=[<\x02])|(?<=\x02)[\t\r\n]+(?=[<\x02])~',   // between layout tags
		'~(<(?!/|input\b|img\b)[a-z][^<>]*>)[\t\r\n]+~i',              // after an opening tag
		'~[\t\r\n]+(?=</)~',                                           // before a closing tag
		'~[\t\r\n]+~',                                                 // inside a sentence
	], ['$1 ', '', '$1', '', ' '], $body);
	$body = trim($out ?? $body);

	return $protected ? strtr($body, $protected) : $body;
}
