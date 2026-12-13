<?php
require_once __DIR__.'/lib.php';
require_once dirname(__DIR__).'/source/community.applications/usr/local/emhttp/plugins/community.applications/include/populate_autocomplete_helpers.php';
// A process alarm makes a regression fail rather than hanging the test runner.
pcntl_async_signals(true);
pcntl_signal(SIGALRM, function() {fwrite(STDERR, "FAIL: empty snapshot did not return\n"); exit(1);});
pcntl_alarm(2);
$GLOBALS['templates'] = [];
eq('empty snapshot returns immediately', [], PopulateAutoCompleteHelpers::waitForTemplates());
pcntl_alarm(0);
$GLOBALS['templates'] = [['Name'=>'Example']];
eq('populated snapshot retained', $GLOBALS['templates'], PopulateAutoCompleteHelpers::waitForTemplates());
suite_done();
