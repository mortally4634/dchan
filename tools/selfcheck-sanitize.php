<?php
// Self-check for imgboard_sanitize_html (inc/sanitize.php). Run: php tools/selfcheck-sanitize.php
require __DIR__ . '/../inc/sanitize.php';
$t = [ // input, must contain, must not contain
 ['<p onclick="x()">hi</p><script>alert(1)</script>', ['<p>hi</p>'], ['script','onclick']],
 ['<a href="javascript:alert(1)">x</a>', ['<a>x</a>'], ['javascript']],
 ['<a href=" JaVa&#09;script:alert(1)">x</a>', [], ['script:']],
 ['<a href="&#1;javascript:alert(1)">x</a>', [], ['script:']],
 ['<a href="vbscript:x">x</a><a href="data:text/html,<script>x</script>">y</a>', [], ['vbscript','data:']],
 ['<img src=x onerror=alert(1)>', ['<img src="x">'], ['onerror']],
 ['<iframe src="//evil"></iframe><b>ok</b>', ['<b>ok</b>'], ['iframe']],
 ['<noscript><p title="</noscript><img src=x onerror=alert(1)>"></noscript>ok', ['ok'], ['onerror','noscript']],
 ['<!--><img src=x onerror=alert(1)>-->ok', ['ok'], ['onerror','<!--']],
 ['<xmp><p title="</xmp><img src=x onerror=alert(1)>"></xmp>', [], ['onerror']],
 ['<noembed><p title="</noembed><img src=x onerror=alert(1)>"></noembed>', [], ['onerror']],
 ['<textarea><p title="</textarea><img src=x onerror=alert(1)>"></textarea>', [], ['<img']],
 ['<template><img src=x onerror=alert(1)></template>', [], ['onerror']],
 ['<svg><a xlink:href="javascript:alert(1)">x</a></svg>', [], ['javascript','svg']],
 ['</div></div><img src=x onerror=alert(1)><p>after</p>', ['after'], ['onerror']],
 ['<zqx onfocus=alert(1) tabindex=1 autofocus>text</zqx>', ['text'], ['zqx','onfocus']],
 ['<form action="//evil"><input name=password></form>ok', ['ok'], ['form','input']],
 ['<div style="position:fixed;top:0;color:red">x</div>', ['color:red'], ['fixed']],
 ['<div style="background:url(//evil/x)">x</div>', ['x'], ['evil']],
 ['<div style="background:u\72l(//evil/x)">x</div>', ['x'], ['evil']],
 ['<?php echo 1; ?><b>ok</b>', ['<b>ok</b>'], ['<?']],
 ['<a href="https://ok.com">fine</a> <b>bold</b>', ['https://ok.com','<b>bold</b>'], []],
 ['<a href="?/IP/1.2.3.4">1.2.3.4</a> <a href="/rules.php#3">r</a>', ['?/IP/1.2.3.4','/rules.php#3'], []],
 ['<a href="https://ok.com" target="_blank">x</a>', ['noopener'], []],
 ['<img src="data:image/png;base64,AAA">', ['data:image/png'], []],
 ['<ul class="c"><li>é ü 日本 &amp; &lt;b&gt;</li></ul>', ['class="c"','&amp;','&lt;b&gt;'], ['<b>']],
 ['plain text', ['plain text'], ['<']],
 ['', [], []],
];
$fail = 0;
foreach ($t as [$in, $must, $mustnt]) {
  $o = imgboard_sanitize_html($in);
  foreach ($must as $m) if (strpos($o, $m) === false) { echo "FAIL missing [$m] in [$o]\n"; $fail++; }
  foreach ($mustnt as $m) if (stripos($o, $m) !== false) { echo "FAIL leaked [$m] in [$o]\n"; $fail++; }
}
if (html_entity_decode(imgboard_sanitize_html('é 日本')) !== 'é 日本') { echo "FAIL text encoding\n"; $fail++; }
echo $fail ? "FAILED $fail\n" : "all sanitizer checks passed\n";
exit($fail ? 1 : 0);
