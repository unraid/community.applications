<?php
/* Closing the out of memory warning lasts until a feed update or another raise. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
$base=sys_get_temp_dir().'/ca-warning-'.bin2hex(random_bytes(6));
mkdir("$base/tempFiles",0700,true);
define('CA_MEMORY_OVERRIDE',"$base/limit.json");
define('CA_PATHS',['tempFiles'=>"$base/tempFiles",'memoryWarningClosed'=>"$base/tempFiles/memoryWarningClosed"]);
function getPost($name,$default) {return $_POST[$name] ?? $default;}
function postReturn($data) {$GLOBALS['response']=$data;}
function tr($text,$return=false) {if ($return) return $text; echo $text;}
$plugin=__DIR__.'/../source/community.applications/usr/local/emhttp/plugins/community.applications';
require_once "$plugin/include/memory_recovery.php";
caTestLoadFunctions('include/helpers.php',['ca_file_put_contents']);
caTestLoadFunctions('include/exec.php',['closeMemoryWarning']);

$skin=file_get_contents("$plugin/skins/Narrow/skin.html");
$start=strpos($skin,"<?\n\$caMemoryWarning =");
$part=substr($skin,$start,strpos($skin,"<div class='mainArea",$start)-$start);
$part=str_replace(['<?tr','<? ',"<?\n"],['<?php tr','<?php ',"<?php\n"],$part);
function shown(): bool {
	global $part;
	ob_start();
	eval('?>'.$part);
	$html=ob_get_clean();
	eq('the page makes room only for a warning that is there',str_contains($html,"class='caMemoryWarning'"),str_contains($html,'caHasMemoryWarning'));
	return str_contains($html,"caMemoryWarningClose'");
}
/** Click the X on a page that shows this limit. */
function close(int $limit): void {
	$_POST['limit']=(string)$limit;
	closeMemoryWarning();
}
function raise(int $limit): void {
	file_put_contents(CA_MEMORY_OVERRIDE,json_encode(['newLimit'=>$limit*2,'failures'=>[['limit'=>$limit,'action'=>'get_content']],'build'=>caMemoryBuild()]));
}

eq('no warning without a raised limit',false,shown());
close(1024**3);
eq('there is nothing to close',[false,false],[$GLOBALS['response']['ok'],is_file(CA_PATHS['memoryWarningClosed'])]);
raise(512*1024**2);
eq('a raised limit shows the warning',true,shown());
close(1024**3);
eq('closing is saved',true,$GLOBALS['response']['ok']);
eq('a closed warning stays closed',false,shown());
raise(1024**3);
eq('another raise shows it again',true,shown());
close(1024**3);
eq('a page with the older warning does not close the new one',[false,true],[$GLOBALS['response']['ok'],shown()]);
close(2*1024**3);
eq('it can be closed again',false,shown());
exec('rm -rf '.escapeshellarg(CA_PATHS['tempFiles']));
eq('a feed update shows it again',true,shown());
exec('rm -rf '.escapeshellarg($base));

ok('a feed update keeps the raised limit',!str_contains(file_get_contents("$plugin/include/memory_recovery.php"),'tempFiles/ca_memoryLimit'));
$paths=file_get_contents("$plugin/include/paths.php");
ok('the flag is in the folder that a feed update deletes',(bool)preg_match('/\'memoryWarningClosed\'\s*=> "\$tempFiles\/memoryWarningClosed"/',$paths));
suite_done();
