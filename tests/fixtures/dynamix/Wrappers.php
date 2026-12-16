<?php
// Only paths.php's config bootstrap is needed by the standalone PHP tests.
// Keep the real Markdown parser from webgui for description rendering coverage.
function parse_plugin_cfg($plugin, $sections = false, $scanner = INI_SCANNER_NORMAL) {
    return [];
}
