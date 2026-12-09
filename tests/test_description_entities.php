<?php
// Run with: php -d short_open_tag=1 tests/test_description_entities.php /path/to/dynamix/include [/path/to/emhttp]
// Use the appliance's Markdown parser rather than a test replacement.
$docroot = $argv[2] ?? '/usr/local/emhttp';
$markdownDir = $argv[1] ?? '/usr/local/emhttp/plugins/dynamix/include';
require_once "$markdownDir/MarkdownInterface.php";
require_once "$markdownDir/Markdown.php";
require_once "$markdownDir/MarkdownExtra.php";
function markdown($text) { return \Michelf\MarkdownExtra::defaultTransform($text); }
require_once dirname(__DIR__) . '/source/community.applications/usr/local/emhttp/plugins/community.applications/include/helpers.php';

require_once dirname(__DIR__) . '/source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/skin_helpers.php';
function tr($text) { return $text; }
$count = 0;
function check($label, $actual, $expected) {
  global $count;
  $count++;
  if ($actual !== $expected) {
    throw new RuntimeException($label . ': ' . var_export($actual, true));
  }
}

$debridOverview = 'Lightweight (<50 MB RAM) self-hosted Debrid daemon (FastAPI + aria2c + unrar) with qBittorrent Web API v2 emulation for *arr stacks and companion browser extensions.';
$cases = [
  'debrid-hub overview' => [$debridOverview, $debridOverview],
  'less-than comparison' => ['Needs < 50 MB and > 10 MB', 'Needs < 50 MB and > 10 MB'],
  'less-than with raw attack' => ['<50 MB <img src=x onerror=alert(1)> remaining', '<50 MB  remaining'],
  // JSON decoding happens before description formatting in download_json().
  'JSON Unicode brackets' => [json_decode('"1 \\u003C 2 \\u003E 0"'), '1 < 2 > 0'],
  'JSON Unicode script' => [json_decode('"\\u003Cscript\\u003Ealert(1)\\u003C/script\\u003E"'), 'alert(1)'],
  'JSON lowercase Unicode image' => [json_decode('"\\u003cimg src=x onerror=alert(1)\\u003e"'), ''],
  'JSON Unicode entity' => [json_decode('"\\u0026lt;script\\u0026gt;"'), '<script>'],
  'literal Unicode escapes' => ['\\u003Cscript\\u003E', '\\u003Cscript\\u003E'],
  'named entities' => ['Use &lt;folder&gt; &amp; &quot;quotes&quot;', 'Use <folder> & "quotes"'],
  'encoded script' => ['&lt;script&gt;alert(1)&lt;/script&gt;', '<script>alert(1)</script>'],
  'numeric script' => ['&#60;script&#62;alert(1)&#60;/script&#62;', '<script>alert(1)</script>'],
  'hex image' => ['&#x3c;img src=x onerror=alert(1)&#x3e;', '<img src=x onerror=alert(1)>'],
  'break handler' => ['before<br onmouseover=alert(1)>after', "before\nafter"],
  'encoded break handler' => ['&lt;br onmouseover=alert(1)&gt;', '<br onmouseover=alert(1)>'],
  'SVG payload' => ['&lt;svg onload=alert(1)&gt;', '<svg onload=alert(1)>'],
  'nested entities' => ['&amp;lt;script&amp;gt;', '&lt;script&gt;'],
  'raw markup' => ['<img src=x onerror=alert(1)>hello<script>alert(1)</script>', 'helloalert(1)'],
  'legacy formatting' => ['[b]Hello[/b][br]world', "Hello\nworld"],
  'markdown' => ['**Hello**', 'Hello'],
];
foreach ($cases as $label => [$input, $visible]) {
  foreach ([false, true] as $multiline) {
    $template = ['Overview' => $input];
    $html = $multiline ? caFormatOverview($template) : caNormalizeOverview($template, 'Example');
    $expectedText = $multiline ? $visible : str_replace("\n", ' ', $visible);
    $expected = htmlspecialchars($expectedText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if ($multiline) $expected = str_replace("\n", '<br>', $expected);
    check("$label rendered", $html, $expected);
    $dom = new DOMDocument();
    @$dom->loadHTML('<html><body><div>'.$html.'</div></body></html>');
    foreach ($dom->getElementsByTagName('*') as $element) {
      check("$label safe element", in_array($element->tagName, ['html', 'body', 'div', 'br'], true), true);
      check("$label no attributes", $element->attributes->length, 0);
    }
  }
}
// Exercise the ingestion chain too: an output-only fix must not hide loss
// caused by XML cleanup or Previously Installed description normalization.
foreach (['debrid-hub overview', 'named entities', 'encoded script', 'numeric script', 'hex image', 'nested entities', 'JSON Unicode brackets', 'JSON Unicode entity', 'literal Unicode escapes'] as $label) {
  [$input, $visible] = $cases[$label];
  $expectedHtml = htmlspecialchars($visible, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  check("$label previous-app text", caDescriptionHtml(fixDescription($input)), $expectedHtml);
  $loaded = ['Overview' => $input];
  removeXMLtags($loaded);
  $loaded['Overview'] = fixDescription($loaded['Overview']);
  check("$label XML to card", caNormalizeOverview($loaded, 'Example'), $expectedHtml);
  check("$label XML to sidebar", caFormatOverview($loaded), $expectedHtml);
}

$template = array_fill_keys(['Overview', 'Description', 'OriginalOverview', 'OriginalDescription', 'CardDescription'], '&lt;script&gt;alert(1)&lt;/script&gt;');
$expected = $template;
$template['Name'] = '&lt;b&gt;name&lt;/b&gt;';
$template['Config'] = ['Description' => '&lt;b&gt;config&lt;/b&gt;'];
removeXMLtags($template);
foreach ($expected as $key => $value) check("$key retained", $template[$key], $value);
check('other fields retain cleanup', $template['Name'], 'bname/b');
check('nested fields retain cleanup', $template['Config']['Description'], 'bconfig/b');
check('previous apps retain entities', fixDescription('&lt;folder&gt;'), '&lt;folder&gt;');
check('raw comparison survives XML cleanup', (function () {
  $template = ['Overview' => 'Uses <50 MB RAM'];
  removeXMLtags($template);
  return $template['Overview'];
})(), 'Uses <50 MB RAM');
check('previous apps preserve comparison', caNormalizeOverview(['Overview' => fixDescription('Uses <50 MB RAM')], 'Example'), 'Uses &lt;50 MB RAM');
check('sidebar indentation normalized', caFormatOverview(['Overview' => "    First\n        Second\r"]), 'First<br>&nbsp;&nbsp;&nbsp;&nbsp;Second');
check('card Description fallback', caNormalizeOverview(['Description' => 'Uses <50 MB'], 'Example'), 'Uses &lt;50 MB');
check('sidebar Description fallback', caFormatOverview(['Description' => 'Uses <50 MB']), 'Uses &lt;50 MB');
check('sidebar original overview', caFormatOverview(['Overview' => 'fallback', 'OriginalOverview' => 'Uses <50 MB']), 'Uses &lt;50 MB');
check('invalid UTF-8 replaced' , caDescriptionHtml("bad\xff"), "bad\xef\xbf\xbd");
echo "PASS: $count checks\n";
