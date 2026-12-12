<?php
/* Dynamix translations encode apostrophes in translated labels. */
function tr($text, $options = -1) {
	return str_replace("'", "&apos;", $text);
}

require_once __DIR__ . "/lib.php";
require_once __DIR__ . "/load_functions.php";

caTestLoadFunctions("skins/Narrow/skin_helpers.php", [
	"caResolveAuthor",
	"caBuildRepositoryContext",
	"caBuildApplicationHeader",
]);
caTestLoadFunctions("include/helpers.php", ["caHtml"]);

foreach (["yayitazale's Repository", "yayitazale&apos;s Repository"] as $repoName) {
	$author = caResolveAuthor(["RepoShort" => $repoName], $repoName);
	eq("repository author uses an apostrophe", "yayitazale's Repository", $author);
	$header = caBuildApplicationHeader([], "frigate", $author, "");
	ok("card shows an apostrophe", str_contains($header, "yayitazale&#039;s Repository"));
	ok("card does not show an entity", !str_contains($header, "&amp;apos;"));
	$repo = caBuildRepositoryContext([], $repoName, $author);
	eq("repository card uses the short name", "yayitazale", $repo["name"]);
}

suite_done();
