<?php
/* The Info panel asks whether any CA file differs from the release. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
$docroot = sys_get_temp_dir()."/ca modified ".bin2hex(random_bytes(6));
$plugin = "$docroot/plugins/community.applications";
mkdir("$plugin/include", 0700, true);
function postReturn($data) { $GLOBALS['response'] = $data; }
caTestLoadFunctions('include/exec.php', ['checkModifiedCode']);

function caTestModified() {
	$GLOBALS['response'] = null;
	checkModifiedCode();
	return $GLOBALS['response'];
}

file_put_contents("$plugin/Apps.page", "page");
file_put_contents("$plugin/include/exec.php", "exec");
file_put_contents("$plugin/ca.md5", md5("page")."  ./Apps.page\n".md5("exec")."  ./include/exec.php\n");
eq('files that match ca.md5 are not modified', ['modified' => false], caTestModified());

file_put_contents("$plugin/include/exec.php", "changed");
eq('a changed file is modified', ['modified' => true], caTestModified());

unlink("$plugin/include/exec.php");
eq('a missing file is modified', ['modified' => true], caTestModified());

unlink("$plugin/ca.md5");
eq('a missing ca.md5 is modified', ['modified' => true], caTestModified());

exec("rm -rf ".escapeshellarg($docroot));
suite_done();
