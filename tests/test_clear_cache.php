<?php
/* Clear Cache deletes the cache tree, except while the feed is downloading. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
$base=sys_get_temp_dir().'/ca-clear-'.bin2hex(random_bytes(6));
$tree=$base.'/ca';
mkdir($tree.'/tempFiles',0700,true);
define('CA_PATHS',['tempFiles'=>$tree.'/tempFiles','haveTemplates'=>$base.'/have','gettingTemplates'=>$base.'/getting']);
function postReturn($data) {$GLOBALS['response']=$data;}
caTestLoadFunctions('include/exec.php',['clearTempForReload']);

touch(CA_PATHS['gettingTemplates']);
clearTempForReload();
clearstatcache();
eq('downloading feed is left alone',true,is_dir($tree));
eq('downloading feed reports not cleared',false,$GLOBALS['response']['ok']);

touch(CA_PATHS['haveTemplates']);
clearTempForReload();
clearstatcache();
eq('cache tree is deleted',false,is_dir($tree));
eq('cleared cache reports ok',true,$GLOBALS['response']['ok']);

unlink(CA_PATHS['gettingTemplates']);
mkdir($tree.'/tempFiles',0700,true);
clearTempForReload();
clearstatcache();
eq('idle cache is deleted',false,is_dir($tree));

unlink(CA_PATHS['haveTemplates']);
mkdir($tree.'/tempFiles',0700,true);
clearTempForReload();
clearstatcache();
eq('cache is deleted when neither flag exists',false,is_dir($tree));
exec('rm -rf '.escapeshellarg($base));
suite_done();
