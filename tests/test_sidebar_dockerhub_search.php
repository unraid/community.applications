<?php
/* The sidebar of a container has a button that searches Docker Hub for its image. It comes after
   every other button except those of developer mode. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';

function tr($text) { return $text; }
function validURL($url) { return $url !== ''; }
function caIsDockerRunning() { return $GLOBALS['running']; }
caTestLoadFunctions('include/helpers.php', ['caHtml']);
caTestLoadFunctions('skins/Narrow/skin_helpers.php', ['caCanSearchDockerHub', 'caDockerImageName']);

foreach ([
	'plex'                                => 'plex',
	'linuxserver/plex'                    => 'plex',
	'lscr.io/linuxserver/plex:latest'     => 'plex',
	'registry.local:5000/me/my-app:1.2'   => 'my-app',
	'registry.local:5000/my-app'          => 'my-app',
	'me/app@sha256:0123abcd'              => 'app',
	'me/app:1.0@sha256:0123abcd'          => 'app',
	' me/app '                            => 'app',
	''                                    => '',
] as $repository => $name) eq("the image name of '$repository'", $name, caDockerImageName($repository));

$skin = file_get_contents(dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/skin.php');
$start = strpos($skin, '$showPin = (');
$end = strpos($skin, '<?php if ($Repo): ?>', (int)$start);
if ($start === false || $end === false) throw new RuntimeException('Missing the support buttons in displayPopup');
$GLOBALS['row'] = substr($skin, $start, $end - $start);

/* The buttons of the row from left to right, by their text. */
function rowButtons(array $app = [], bool $dev = true, bool $running = true): array {
	extract($app + ['LanguagePack'=>'', 'Blacklist'=>false, 'NoPin'=>false, 'Plugin'=>false, 'Language'=>false, 'Repository'=>'me/app:latest', 'pinnedClass'=>'unpinned', 'pinKey'=>'key', 'SortName'=>'App']);
	$GLOBALS['running'] = $running;
	$supportContext = [['icon'=>'i', 'link'=>'https://example.com', 'text'=>'Project'], ['icon'=>'i', 'link'=>'https://example.com', 'text'=>'Registry']];
	if ($dev) array_push($supportContext, ['icon'=>'i', 'action'=>'a()', 'text'=>'Template', 'class'=>'ca_devMode'], ['icon'=>'i', 'action'=>'a()', 'text'=>'Diff', 'class'=>'ca_devMode']);
	ob_start();
	eval($GLOBALS['row']);
	$GLOBALS['html'] = ob_get_clean();
	preg_match_all('~<span[^>]*>([^<]*)</span>~', $GLOBALS['html'], $found);
	return array_map('trim', $found[1]);
}
eq('it comes before the developer buttons', ['Project', 'Registry', 'Pin', 'Search Docker Hub', 'Template', 'Diff'], rowButtons());
ok('it searches for the image name', strpos($html, "data-search='app'") !== false);
eq('without developer mode it is last', ['Project', 'Registry', 'Pin', 'Search Docker Hub'], rowButtons([], false));
eq('an app that cannot be pinned still has it', ['Project', 'Registry', 'Search Docker Hub'], rowButtons(['NoPin'=>true], false));
eq('a plugin does not have it', ['Project', 'Registry', 'Pin', 'Template', 'Diff'], rowButtons(['Plugin'=>true]));
eq('a language pack does not have it', ['Project', 'Registry', 'Pin'], rowButtons(['Language'=>'German'], false));
eq('without Docker it is not there', ['Project', 'Registry', 'Pin'], rowButtons([], false, false));
rowButtons(['Repository'=>"me/a'><script>"]);
ok('the image name is escaped', strpos($html, '<script>') === false);
suite_done();
