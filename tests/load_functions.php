<?php
/* Load selected production functions without running the appliance HTTP bootstrap.
   The source uses tabs at function-body depth and a column-zero closing brace. */
function caTestLoadFunctions(string $relativePath, array $names): void {
	$root = dirname(__DIR__) . '/source/community.applications/usr/local/emhttp/plugins/community.applications/';
	$source = file_get_contents($root . $relativePath);
	foreach ($names as $name) {
		if (!preg_match('/^function '.preg_quote($name, '/').'\(.*?^\}/ms', $source, $match)) {
			throw new RuntimeException("Missing production function: $name");
		}
		eval($match[0]);
	}
}
