<?php
/* Templates are XML files. xmlToArray reads them into lists, and arrayToXml writes the XML that dockerMan installs. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
$log = [];
function debug($message) { $GLOBALS['log'][] = $message; }
caTestLoadFunctions('include/helpers.php', ['xmlToArray', 'arrayToXml', 'makeXML', 'fixAttributes']);
$warnings = [];
set_error_handler(function($level, $message) use (&$warnings) { if (error_reporting() & $level) $warnings[] = $message; return true; });

eq('tags with the same name become a list', ['a'=>['1','2']], xmlToArray('<x><a>1</a><a>2</a></x>'));
eq('tags inside tags', ['a'=>['b'=>['1','2']]], xmlToArray('<x><a><b>1</b><b>2</b></a></x>'));
eq('a tag with attributes', ['a'=>['@attributes'=>['id'=>'1'], 'value'=>['b'=>'2']]], xmlToArray('<x><a id="1"><b>2</b></a></x>'));
eq('an empty tag is false, a zero is not', ['a'=>false, 'b'=>'0'], xmlToArray('<x><a/><b>0</b></x>'));
eq('text in CDATA is kept', ['a'=>'1 & <b>', 'c'=>['@attributes'=>['id'=>'1'], 'value'=>'2']], xmlToArray('<x><a><![CDATA[1 & <b>]]></a><c id="1"><![CDATA[2]]></c></x>'));
eq('text beside CDATA, and the spaces around text, are kept', ['a'=>'kx', 'b'=>"\nx\n", 'c'=>' x '], xmlToArray("<x><a>k<![CDATA[x]]></a><b>\n<![CDATA[x]]>\n</b><c> x </c></x>"));
eq('text that is not XML', false, xmlToArray('not xml'));
eq('broken XML', false, xmlToArray('<x><a></x>'));

eq('lists, true and false, empty values, attributes and special characters are written', '<?xml version="1.0" encoding="UTF-8"?>
<Container version="2">
  <Name>a &amp; &lt;b&gt;</Name>
  <yes>true</yes>
  <no>false</no>
  <none></none>
  <item>1</item>
  <item>2</item>
  <html><![CDATA[<b>]]></html>
  <Config Name="x">80</Config>
</Container>
', arrayToXml('Container', ['@attributes'=>['version'=>2], 'Name'=>'a & <b>', 'yes'=>true, 'no'=>false, 'none'=>null, 'item'=>[1,2], 'html'=>['@cdata'=>'<b>'], 'Config'=>[['@attributes'=>['Name'=>'x'], '@value'=>'80']]]));
eq('nothing is logged for a good template', [], $log);

$xml = arrayToXml('x', ['bad tag'=>['a'=>1], '1st'=>1, ''=>1, 'good'=>['@attributes'=>['bad name'=>1, 'id'=>'2'], '@value'=>'text'], 'last'=>'3']);
eq('names that XML does not allow are left out, and the rest is kept', ['good'=>['@attributes'=>['id'=>'2'], 'value'=>'text'], 'last'=>'3'], xmlToArray($xml));
eq('each of them is logged', 4, count($log));

$log = [];
$xml = arrayToXml('x', ['a'=>['@value'=>[]], 'b'=>['@value'=>['c'=>'1']], 'd'=>['@attributes'=>['id'=>['1'], 'z'=>'2'], '@value'=>'text'], 'e'=>new stdClass]);
eq('a value that is not text becomes empty, never the word Array', ['a'=>false, 'b'=>false, 'd'=>['@attributes'=>['id'=>'', 'z'=>'2'], 'value'=>'text'], 'e'=>false], xmlToArray($xml));
eq('each of those is logged', 4, count($log));

/* Write a template and read it back. Settings have their text in "value" when CA reads them, and in "@value" when it writes them. */
$setting = fn($name, $value) => ['@attributes'=>['Name'=>$name, 'Target'=>"/$name", 'Type'=>'Path'], 'value'=>$value];
$template = ['Name'=>'app', 'Overview'=>"Movies & <b>music</b>\nsecond \"line\"", 'Repository'=>'a/b:latest', 'Config'=>[$setting('config', '/mnt/user/appdata/app'), $setting('key', 'a&b<c>'), $setting('zero', '0'), $setting('empty', '')]];
eq('a template reads back as it was written', $template + ['Description'=>$template['Overview']], xmlToArray(makeXML($template)));
$single = ['Name'=>'app', 'Overview'=>'text', 'Config'=>$setting('config', '/x')];
eq('a template with one setting too', $single + ['Description'=>'text'], xmlToArray(makeXML($single)));

/* The template diff writes what it read from a template or a plugin. */
caTestLoadFunctions('include/diff.php', ['caNormalizeForXml', 'caRenderFeedAsXml']);
$plugin = '<PLUGIN><FILE Name="/tmp/a" Run="bash"><INLINE>echo first</INLINE></FILE><FILE Name="/tmp/b"><URL>https://x/b</URL><MD5 type="hex">1</MD5></FILE><FILE Name="/tmp/c"/><NOTE lang="en">text</NOTE><SET id="1"><value>v</value></SET></PLUGIN>';
$log = [];
eq('the diff keeps the tags inside a tag with attributes', xmlToArray($plugin), xmlToArray(caRenderFeedAsXml(xmlToArray($plugin), 'PLUGIN', true)));
$entry = ['a'=>['@attributes'=>['n'=>'1'], 'value'=>['p','q']], 'b'=>['@attributes'=>['n'=>'2'], 'c'=>'outer', 'value'=>['c'=>'inner']], 'd'=>['@attributes'=>['n'=>'3'], 'value'=>[]]];
eq('the diff also shows a list, and a name that is there twice', '<a n="1"><value>p</value><value>q</value></a><b n="2"><c>outer</c><value><c>inner</c></value></b><d n="3"/>', preg_replace('/^.*?<x>|<\/x>\s*$|\n\s*/s', '', caRenderFeedAsXml($entry, 'x', true)));
eq('the diff leaves nothing out', [], $log);

eq('no PHP warnings', [], $warnings);
suite_done();
