<?php
// Self-check for the HTML minifier: a line break inside a sentence must stay a space.
// Run: php tools/selfcheck-minify.php
define('TINYBOARD', 1);
require __DIR__ . '/../inc/minify.php';

$cases = [
	// what the source says                                     => what the reader must see
	["on every page except\n\t\tthe mod panel",                    'on every page except the mod panel'],
	["<code>#</code> starts\n\t\ta comment",                       '<code>#</code> starts a comment'],
	["Currently blocking 1\n\t\tentry.",                           'Currently blocking 1 entry.'],
	["at the\r\n\t\tnginx edge",                                   'at the nginx edge'],
	["# vpn spam</code>.\n\tIPv4 and IPv6",                        '# vpn spam</code>. IPv4 and IPv6'],
	["is <b>on</b>\n\tnow",                                        'is <b>on</b> now'],
	["is\n\t<b>on</b>",                                            'is <b>on</b>'],
	["<b>one</b>\n\t<i>two</i>",                                   '<b>one</b> <i>two</i>'],
	["see <a href=\"?/x\">\n\tthe page\n\t</a>.",                  'see <a href="?/x">the page</a>.'],
	["<input type=\"checkbox\">\n\tEnabled",                       '<input type="checkbox"> Enabled'],
	["<div\n\tclass=\"a\"\n\tid=\"b\">x</div>",                    '<div class="a" id="b">x</div>'],
	// layout tags keep their old, gapless output
	["<tr>\n\t<td>a</td>\n\t<td>b</td>\n</tr>",                    '<tr><td>a</td><td>b</td></tr>'],
	["<span class=\"name\">A</span>\n\t<span class=\"trip\">!b</span>", '<span class="name">A</span><span class="trip">!b</span>'],
	// kept exactly as written
	["<pre>a\n\tb</pre>\n<p>x</p>",                                "<pre>a\n\tb</pre><p>x</p>"],
	["<textarea>1\n2</textarea>",                                  "<textarea>1\n2</textarea>"],
	["<script>// c\nx()</script>",                                 "<script>// c\nx()</script>"],
];
$fail = 0;
foreach ($cases as [$in, $want]) {
	$got = imgboard_minify_html($in);
	if ($got !== $want) { echo "FAIL\n  want: " . json_encode($want) . "\n  got:  " . json_encode($got) . "\n"; $fail++; }
}

// Performance guard: a large thread page must not make rebuilds crawl.
$page = str_repeat("<div class=\"post\">\n\t<p>line one\n\tline two</p>\n</div>\n", 20000);
$t = microtime(true);
imgboard_minify_html($page);
if (microtime(true) - $t > 2) { echo "FAIL too slow\n"; $fail++; }

if ($fail) { echo "$fail minifier check(s) failed\n"; exit(1); }
echo "all minifier checks passed\n";
