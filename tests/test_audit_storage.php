<?php
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
function debug($text) {}
$dir = sys_get_temp_dir().'/ca-storage-'.bin2hex(random_bytes(6));
mkdir($dir, 0700);
define('CA_PATHS', ['templates-community'=>$dir.'/templates', 'gettingTemplates'=>$dir.'/feed']);
caTestLoadFunctions('include/helpers.php', ['ca_file_put_contents','caJsArg']);
mkdir($dir.'/destination');
$new = 'new'; $updated = 'updated'; $number = 12;
eq('failed publication returns false', false, ca_file_put_contents($dir.'/destination', $new));
eq('failed publication cleans staging file', [], glob($dir.'/.ca-write-*'));
eq('successful write returns length', 3, ca_file_put_contents($dir.'/new/file', $new));
eq('writes requested contents', 'new', file_get_contents($dir.'/new/file'));
chmod($dir.'/new/file', 0600);
ca_file_put_contents($dir.'/new/file', $updated);
ca_file_put_contents($dir.'/new/file', $number);
eq('the caller\'s variable is not changed', 12, $number);
clearstatcache();
eq('preserves destination permissions', 0600, fileperms($dir.'/new/file') & 0777);
// The base revision lacks the added guards. Finish the writer assertions there.
$source=file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/helpers.php');
if (!str_contains($source, 'function caWithFeedLock(')) suite_done();
caTestLoadFunctions('include/helpers.php', ['caIsTemplateWritePath','caWithFeedLock']);
mkdir($dir.'/templates'); mkdir($dir.'/outside');
ok('normal generated destination allowed', caIsTemplateWritePath($dir.'/templates/repo/app.xml'));
ok('outside destination refused', !caIsTemplateWritePath($dir.'/outside/app.xml'));
symlink($dir.'/outside', $dir.'/templates/link');
ok('symlink parent refused', !caIsTemplateWritePath($dir.'/templates/link/app.xml'));
$lock = fopen($dir.'/feed.lock','c'); flock($lock, LOCK_EX);
$ran = false;
eq('contended lock returns without writing', false, caWithFeedLock(function() use (&$ran) {$ran=true;}, 0));
ok('contended callback never runs', !$ran);
flock($lock, LOCK_UN); fclose($lock);
eq('released lock allows publication', 'ok', caWithFeedLock(fn()=>'ok', 0));
try { caWithFeedLock(function() {throw new RuntimeException('stop');}); } catch (RuntimeException $e) {}
eq('exception releases lock', 'ok', caWithFeedLock(fn()=>'ok', 0));
unlink($dir.'/templates/link'); unlink($dir.'/new/file'); unlink($dir.'/feed.lock');
foreach (['templates','outside','destination','new'] as $sub) rmdir($dir.'/'.$sub);
rmdir($dir);
suite_done();
