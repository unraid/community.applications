<?php
/* The time spent waiting for another tab's download must come out of the request's own limit. */
require_once __DIR__.'/load_functions.php';
caTestLoadFunctions('include/exec.php', ['hydrateFullFeedWork']);
define('CA_PATHS',['fullFeedLock'=>'fixture']);
function caWithFeedLock($work, $waitSeconds, $lockPath) {$GLOBALS['lock']=[$waitSeconds,$lockPath];usleep(300000);return $work();}
function hydrateFullFeedLocked(float $deadline) {$GLOBALS['remaining']=$deadline-microtime(true);return 'ok';}
if (hydrateFullFeedWork(600)!=='ok') throw new RuntimeException('Hydration must return the worker status');
if ($lock!=[600,'fixture']) throw new RuntimeException('The requested wait must reach the full feed lock');
if ($remaining>599.8 || $remaining<590) throw new RuntimeException("The limit must start before the wait, not after it ($remaining seconds left)");
echo "PASS: waiting for another download counts against the request's time limit\n";
