<?php
/* The memory graph must show what docker stats shows: the usage without the files that Linux keeps
   in memory only while nothing else needs it. Cgroup v1 and v2 have different names for those. */
require_once __DIR__.'/lib.php';
require_once __DIR__.'/load_functions.php';
class DockerClient { function getDockerJSON($url) { return ['cpu_stats'=>['online_cpus'=>4], 'memory_stats'=>$GLOBALS['memory']]; } }
caTestLoadFunctions('scripts/caLiveStats.php', ['caReadContainerStats']);
const MB = 1048576;
foreach ([
	'cgroup v2'                          => [['inactive_file'=>5400 * MB, 'active_file'=>100 * MB, 'file'=>5500 * MB], 600.0],
	'cgroup v1'                          => [['total_inactive_file'=>5400 * MB, 'inactive_file'=>1, 'cache'=>5500 * MB], 600.0],
	'no details about the memory'        => [null, 6000.0],
	'more file memory than the usage'    => [['inactive_file'=>7000 * MB], 6000.0],
	'cgroup v1, only the total is more than the usage' => [['total_inactive_file'=>7000 * MB, 'inactive_file'=>5400 * MB], 600.0],
	'cgroup v1, only the total is equal to the usage'  => [['total_inactive_file'=>6000 * MB, 'inactive_file'=>5400 * MB], 600.0],
	'cgroup v1, the total is zero'       => [['total_inactive_file'=>0, 'inactive_file'=>5400 * MB], 6000.0],
	'as much file memory as the usage'   => [['inactive_file'=>6000 * MB], 6000.0],
	'cgroup v1, both are more than the usage'          => [['total_inactive_file'=>8000 * MB, 'inactive_file'=>7000 * MB], 6000.0],
] as $case => [$details, $expected]) {
	$memory = ['usage'=>6000 * MB, 'limit'=>12000 * MB, 'stats'=>$details];
	$stats = caReadContainerStats(new DockerClient, 'plex');
	eq("$case: memory in MB", $expected, $stats['memMb']);
	eq("$case: percentage of the limit", $expected / 120, $stats['memPerc']);
}
suite_done();
