<?php
/* The time spent waiting for another tab's download must come out of the request's own limit. */
require_once __DIR__.'/chatty.php';
require_once __DIR__.'/load_functions.php';
caTestLoadFunctions('include/exec.php', ['hydrateFullFeedWork']);
define('CA_PATHS',['fullFeedLock'=>'fixture']);
function caWithFeedLock($work, $waitSeconds, $lockPath) {$GLOBALS['lock']=[$waitSeconds,$lockPath];usleep(300000);return $work();}
function hydrateFullFeedLocked(float $deadline) {$GLOBALS['remaining']=$deadline-microtime(true);return 'ok';}
CATest::mustEq('Hydration must return the worker status', 'ok', hydrateFullFeedWork(600));
CATest::must('The requested wait must reach the full feed lock', $lock==[600,'fixture'], 'got '.json_encode($lock));
CATest::must('The limit must start before the wait, not after it', $remaining<=599.8 && $remaining>=590, "$remaining seconds left");
echo "PASS: waiting for another download counts against the request's time limit\n";
