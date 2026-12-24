<?php
/* In the app sidebar, a lone action or support link must be on the button itself.
   When it was on the text inside, clicking the rest of the button did nothing. */
require_once __DIR__ . "/lib.php";

$skin = file(dirname(__DIR__) . "/source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/skin.php");

/** Run the one line of displayPopup() that contains $marker and return the button it adds. */
function render_button(array $skin, string $marker, array $actionsContext, array $supportContext): DOMElement {
	$lines = array_filter($skin, fn($line) => str_contains($line, $marker));
	if (count($lines) !== 1) throw new RuntimeException("Expected one line with $marker");
	$card = "";
	eval(current($lines));
	$page = new DOMDocument();
	$page->loadHTML($card, LIBXML_NOERROR);
	return $page->getElementsByTagName("body")->item(0)->firstChild;
}

/** Elements inside the button that would handle the same click a second time. */
function inner_handlers(DOMElement $button): int {
	return (new DOMXPath($button->ownerDocument))->query(".//*[@onclick or self::a or contains(@class,'ca_href')]", $button)->length;
}

$actions = [["icon" => "ca_fa-install", "text" => "Install", "action" => "displayTags('12',false,'','[]');"]];
$support = [["icon" => "ca_fa-support", "text" => "Support", "link" => "https://forums.unraid.net/topic/1"]];

$button = render_button($skin, "\$actionsContext[0]['text'])", $actions, $support);
eq("the action button is a button", "caButton actionsPopup", $button->getAttribute("class"));
eq("the action runs from the whole button", $actions[0]['action'], $button->getAttribute("onclick"));
eq("nothing inside the button runs the action again", 0, inner_handlers($button));
eq("the action button keeps its text", "Install", trim($button->textContent));

$button = render_button($skin, "\$supportContext[0]['link']}' target='_blank'><span class='{\$supportContext", $actions, $support);
eq("the support button is a button", "caButton supportPopup", $button->getAttribute("class"));
eq("the whole support button is the link", $support[0]['link'], $button->getAttribute("href"));
eq("the support link opens in a new tab", "_blank", $button->getAttribute("target"));
eq("nothing inside the button opens the link again", 0, inner_handlers($button));
eq("the support button keeps its text", "Support", trim($button->textContent));

suite_done();
