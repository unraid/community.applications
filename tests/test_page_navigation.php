<?php
/* The page numbers under a list. */
require_once __DIR__ . "/sandbox.php";

/** The numbers that are shown, with [] around the current page and ... for a gap. */
function numbers(int $page, int $apps): string {
	$html = getPageNavigation($page,$apps,false);
	preg_match_all("~pageSelected'>(\d+)<|pageNumber' onclick='[^']*'>(\d+)</a>|(pageDots)~",$html,$found,PREG_SET_ORDER);
	return implode(" ",array_map(fn($m) => isset($m[3]) ? "..." : (isset($m[2]) ? $m[2] : "[$m[1]]"),$found));
}
$caSettings['maxPerPage'] = 10;
foreach ([
	[1,11,"[1] 2"],
	[2,20,"1 [2]"],
	[1,60,"[1] 2 3 4 5 6"],
	[1,70,"[1] 2 3 4 5 6 7"],
	[1,80,"[1] 2 3 4 5 6 ... 8"],
	[7,200,"1 2 3 4 5 6 [7] 8 9 10 11 12 ... 20"],
	[10,200,"1 ... 5 6 7 8 9 [10] 11 12 13 14 15 ... 20"],
	[20,200,"1 ... 15 16 17 18 19 [20]"],
] as [$page,$apps,$expected]) eq("page $page of $apps apps",$expected,numbers($page,$apps));

$html = getPageNavigation(2,25,false);
ok("the text says which apps are shown",str_contains($html,"Displaying 11 - 20 (of 25)"));
ok("the last page ends with the last app",str_contains(getPageNavigation(3,25,false),"Displaying 21 - 25 (of 25)"));
ok("the text can be left out",! str_contains(getPageNavigation(2,25,false,false),"Displaying"));
ok("for swiping: the page before, this one and the next",str_contains($html,"data.prevpage = 1;") && str_contains($html,"data.currentpage = 2;") && str_contains($html,"data.nextpage = 3;"));
ok("no page before the first",substr_count(getPageNavigation(1,25,false),"pageNavNoClick") === 1 && str_contains(getPageNavigation(1,25,false),"data.prevpage = 0;"));
ok("no page after the last",str_contains(getPageNavigation(3,25,false),"data.nextpage = 0;"));

eq("one page has no numbers","",numbers(1,10));
ok("one page with few apps hides the page size",str_contains(getPageNavigation(1,9,false),"$('.maxPerPage').hide();"));
$caSettings['maxPerPage'] = 48;
ok("one page with many apps keeps the page size",str_contains(getPageNavigation(1,30,false),"$('.maxPerPage').show();"));

ok("Docker Hub has 25 results on a page",str_contains(dockerNavigate(4,2),"Displaying 26 - 50 (of 100)"));
ok("and its own function",str_contains(dockerNavigate(4,2),"dockerSearch(&quot;3&quot;)") && ! str_contains(dockerNavigate(4,2),"changePage"));
ok("one page of Docker Hub has no numbers",! str_contains(dockerNavigate(1,1),"pageNumber"));

suite_done();
