<?php
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
function tr($s) {return $s;}
function startsWith($s,$p) {return strpos($s,$p)===0;}
caTestLoadFunctions('include/helpers.php', ['caHtml','caPinKey']);
caTestLoadFunctions('skins/Narrow/skin_helpers.php', ['caRenderPinnedSpan','caBuildIconMarkup']);
$name = "O'Reilly & Friends";
$html = caRenderPinnedSpan(['Repository'=>'library/example','SortName'=>$name]);
ok('pin value encodes punctuation', str_contains($html, caHtml('example&'.$name)));
$icon = caBuildIconMarkup(['IconFA'=>"book'quote",'imageNoClick'=>"not-a-class"], false);
ok('icon class has no quote from metadata', str_contains($icon, 'fa-bookquote'));
ok('internal click class cannot be replaced', !str_contains($icon, 'not-a-class'));
suite_done();
