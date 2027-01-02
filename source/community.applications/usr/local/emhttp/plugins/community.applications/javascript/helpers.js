/*
########################################
#                                      #
# Community Applications               #
# Copyright 2020-2026, Lime Technology #
# Copyright 2015-2026, Andrew Zawadzki #
#                                      #
# Licensed under GPL-2.0-or-later      #
#                                      #
########################################

SPDX-License-Identifier: GPL-2.0-or-later
*/

/**
 * @file Shared browser helpers for the Community Applications UI (utilities, spinners, DOM sync).
 */

/**
 * Dev-gated console.log. No-op unless CA's dev mode is enabled
 * (default.cfg's `dev` key flipped from `no` to `yes`).
 *
 * Reads the live setting via `caHasSetting("dev")` (single source of truth
 * = the #caSettingsFlags hidden div emitted by Apps.page) instead of a
 * page-load-time snapshot — flipping dev mode in another tab and coming
 * back to /Apps stays correctly reflected without a hard reload of this
 * tab's JS bundle.
 *
 * Wrapped in try/catch so a broken console (e.g. swal-modal sandboxing)
 * never throws out of a caller's middle. Use this instead of console.log()
 * for diagnostic chatter you only want end users to see when they've
 * explicitly turned dev mode on.
 *
 * @param {...*} _args Forwarded to console.log
 * @returns {void}
 */

function caDebug() {
	if (!caHasSetting("dev")) return;
	try { console.log.apply(console, arguments); } catch (e) { /* no-op */ }
}

/**
 * True when the named CA setting currently differs from its shipped
 * default.cfg value, false otherwise.
 *
 * Backed by the `#caSettingsFlags` hidden div that Apps.page emits at page
 * render time — it carries a `ca_<key>` class for every default.cfg key
 * whose runtime value in $GLOBALS['caSettings'] doesn't match the default.
 * So `caHasSetting("dev")` is shorthand for "the user has flipped dev
 * mode away from the shipped default", which for dev (default `no`) means
 * "dev is on", and for hideIncompatible (default `true`) means
 * "hideIncompatible has been turned off". The semantic is *differs*, not
 * *truthy* — the class name is the key, not the value.
 *
 * Uses an attribute selector + length so the answer doesn't depend on the
 * div existing in any particular spot — if a future caller moves or dupes
 * the flag div, the lookup still works.
 *
 * @param {string} name Setting key from default.cfg (eg. "dev", "displayUsageGraphs").
 * @returns {boolean}
 */
function caHasSetting(name) {
	if (!name) return false;
	return $("#caSettingsFlags.ca_" + name).length > 0;
}

/**
 * Parse `url` with the URL API; returns a `URL` instance or `false` if invalid.
 *
 * @param {string} url
 * @returns {URL|false}
 */
function isValidURL(url) {
	try {
		var ret = new URL(url);
		return ret;
	} catch (err) {
		return false;
	}
}

/**
 * Escape HTML special characters in the string (`&`, `<`, `>`) for safe DOM insertion.
 *
 * @returns {string} HTML-escaped copy of the string.
 */
String.prototype.escapeHTML = function() {
	return this.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
}

/**
 * Return a new array containing the unique elements of this array, preserving
 * first-seen order.
 *
 * @returns {Array} Deduplicated copy of this array.
 */
Array.prototype.uniqueArrayElements = function() {
	var uniqueEntries = new Array();
	$.each(this, function(i, el) {
		if ($.inArray(el,uniqueEntries) === -1) {
		uniqueEntries.push(el)
		}
	});
	return uniqueEntries;
}

/**
 * Return the last path segment of a `/`-separated string (filename basename).
 *
 * @returns {string} Final segment after the last forward slash.
 */
String.prototype.basename = function() {
	return this.split('/').reverse()[0];
}

/**
 * Strip HTML tags from a string (regex-based).
 *
 * @param {string} str
 * @returns {string}
 */
function stripTags(str) {
	if ( ! str )
		return "";

	return str.replace(/(<([^>]+)>)/ig,"");
}

/**
 * Escape a feed value for insertion into an HTML string.
 * @param {string} value
 * @returns {string}
 */
function caHtmlText(value) {
	return $("<div>").text(value == null ? "" : String(value)).html();
}

/**
 * Fire-and-forget invalidate of the server-side getAllInfo() cache file.
 * Used by saveState / restoreState, init paths that don't trigger a feed
 * update, and the ca_browser_back_helper.page child-page detector — all spots where
 * the container fleet might have changed under us. Uses postNoSpin so it
 * never raises a spinner or otherwise disturbs the UI.
 */
function caDropInfoCache() {
	try { postNoSpin({ action: "dropInfoCache" }); } catch (e) { /* no-op */ }
}

/* Pending show-spinner timer. The spinner is shown 250ms after it's requested,
   not immediately, so quick operations that finish inside that window never
   flash it. myCloseSpinner cancels a still-pending show. */
var caSpinnerTimer = null;

/**
 * Show the global spinner after a 250ms delay (skipped if the operation
 * completes first).
 */
function mySpinner(wait=250) {
	if (caSpinnerTimer !== null) return;            // a show is already pending
	if ($("div.spinner").is(":visible")) return;
	if ( wait===0) {	  // Skip the delay
		$("div.spinner").show();
	} else {
		caSpinnerTimer = setTimeout(function() {
			caSpinnerTimer = null;
			mySpinner(0);
		}, wait);
	}
}

/**
 * Hide the spinner (and cancel any pending delayed show).
 */
function myCloseSpinner() {
	if (caSpinnerTimer !== null) {
		clearTimeout(caSpinnerTimer);
		caSpinnerTimer = null;
	}
	$("div.spinner").hide();
}

/**
 * Reset navigation state after multi-select flows (clears selected category on `data`).
 */
function enableButtons() {
	data.selected_category = "";
}

/**
 * After container install/uninstall at deep scroll: refetch pages 1..current and restore `.mainArea` scrollTop.
 * For page 1 delegates to `changeSortOrder` only.
 */
function refreshDisplay() {
	/* changeSortOrder() refetches a SINGLE page (data.currentpage), which is
	   fine for sort-button clicks (user expects to land back at the top) but
	   breaks the scroll model when install/uninstall hooks call us from a
	   deep-scroll position: the cardCache gets replaced with just the current
	   page's slice and there's nothing to restore when the user scrolls up.
	   Bulk-load pages 1..currentpage in a single fetch, then put the viewport
	   back where it was. Reuses post()'s callback so we don't poll. */
	/* Most install/uninstall flows funnel through here (directly or via the
	   openPlugin "refreshDisplay" callback string), so this is the single
	   chokepoint where we re-sync the Installed/Previous submenu disable
	   states from server-side counts. Guard for skin variants that don't
	   ship the Apps.page helper. */
	if (typeof caRefreshInstalledMenuStates === "function") caRefreshInstalledMenuStates();
	/* Home has several rows, but the server's displayed list holds only the last
	   one (Random), so display_content would replace Home with those few apps.
	   A late menu refresh can leave Home on screen with nothing selected. */
	if (!$(".selectedMenu").not(".startupButton").length && $("#templates_content .ca_homeTemplates").length) {
		appStore();
		return;
	}
	var savedPage    = parseInt(data.currentpage, 10) || 1;
	var savedPerPage = parseInt(data.maxPerPage, 10) || (typeof getMaxPerPage === "function" ? getMaxPerPage() : 12);
	if (savedPage <= 1) {
		changeSortOrder(null, null, null);
		return;
	}
	var $ma = $(".mainArea");
	var savedScrollTop = $ma.length ? ($ma[0].scrollTop || 0) : 0;
	var startup = false;
	$(".startupButton").each(function() { if ($(this).hasClass("selectedMenu")) startup = "true"; });
	data.allLoaded = false;
	data.searchFlag = false;
	post({
		action:     "display_content",
		pageNumber: 1,
		selected:   data.selected,
		startup:    startup,
		maxPerPage: savedPage * savedPerPage
	}, function(result) {
		updateDisplay(result.display_data || result.display);
		/* Put the viewport back where the user was. updateDisplay just rebuilt
		   the DOM with all cards through the user's page, so scrollTop maps to
		   the same content. Restore on the next frame so layout has settled. */
		data.currentpage = savedPage;
		data.maxPerPage  = savedPerPage;
		requestAnimationFrame(function() {
			if ($ma.length) $ma[0].scrollTop = savedScrollTop;
		});
	});
}

/**
 * Append trailing `s` when count is 0 or greater than 1 (English plural helper).
 *
 * @param {string} string
 * @param {number} count
 * @returns {string}
 */
function makePlural(string,count) {
	return ( (count > 1) || (count == 0) ) ? string + "s" : string;
}

/**
 * Sort comparator for `[folder, app]` pairs (multi-install list) by folder name then app id.
 *
 * @param {Array} a
 * @param {Array} b
 * @returns {number}
 */
function installSort(a,b) {
	if (a[0] === b[0]) {
		if (a[1] === b[1]) return 0;
		return (a[1] < b[1]) ? -1 : 1;
	}
	return (a[0] < b[0]) ? -1 : 1;
}

/**
 * Full page reload.
 */
function reloadPage() {
	window.location.reload();
}

/**
 * Whether `el` overflows horizontally (`type` truthy) or vertically (default).
 *
 * @param {HTMLElement} el
 * @param {boolean} [type] true = horizontal
 * @returns {boolean}
 */
function isOverflown(el,type=false){
	// Optimized to minimize forced reflows by using the most efficient DOM properties
	// offsetWidth/offsetHeight are generally faster than clientWidth/clientHeight
	if (type) {
		// For horizontal overflow: compare scrollable content width with element's offset width
		return el.scrollWidth > el.offsetWidth;
	}
	// For vertical overflow: compare scrollable content height with element's offset height
	return el.scrollHeight > el.offsetHeight;
}


/**
 * Store the real height of the Unraid header and tabs in the CSS layout variables.
 * Their height depends on the browser, the width and the Unraid font size, so the
 * values in responsive.css are only a fallback until this runs.
 */
function caSyncUnraidHeaderHeight() {
	var $header = $("#header");
	/* responsive.css hides the header on narrow screens. jQuery still reports a height
	   for a hidden element, so drop the measured value and let the CSS one apply. */
	var headerHidden = $header.css("display") === "none";
	var headerHeight = $header.outerHeight();
	if (!headerHidden && !headerHeight) return;
	/* Keep a small gap below the header. */
	$("html").css("--ca-header-image-height", headerHidden ? "" : (headerHeight + 4) + "px");
	/* The sidebar layout has no tabs, its value stays 0 in the CSS. */
	var menuHeight = $("html").hasClass("Theme--sidebar") ? 0 : $("#menu").outerHeight();
	$("html").css("--ca-menu-height", menuHeight ? menuHeight + "px" : "");
}

/**
 * Keep the header height variables current: the header fills in after page load, and
 * wraps when the window gets narrow.
 */
function caTrackUnraidHeaderHeight() {
	caSyncUnraidHeaderHeight();
	$(window).on("resize.caHeaderHeight", caSyncUnraidHeaderHeight);
	if (typeof ResizeObserver === "undefined") return;
	var offset = function() {
		var style = document.documentElement.style;
		return style.getPropertyValue("--ca-header-image-height") + style.getPropertyValue("--ca-menu-height");
	};
	var observer = new ResizeObserver(function() {
		var before = offset();
		caSyncUnraidHeaderHeight();
		/* The card area changed height too. Apps.page fits the cards to it. An
		   observer always reports once at the start, when nothing has changed. */
		if (offset() !== before) $(window).trigger("caHeaderResize");
	});
	$("#header, #menu").each(function() { observer.observe(this); });
}

/** Store the height that is visible above the on-screen keyboard. */
function caSyncVisibleHeight() {
	$("html").css("--ca-visible-height", Math.floor(window.visualViewport.height) + "px");
}

/** Keep the visible height current while the on-screen keyboard opens and closes. */
function caTrackVisibleHeight() {
	if (!window.visualViewport) return;
	caSyncVisibleHeight();
	$(window.visualViewport).on("resize.caVisibleHeight", caSyncVisibleHeight);
}

/**
 * Unraid's banner is one line below 1024px, and at every width before 7.2. Make its
 * text smaller until the whole message fits.
 */
function caFitBanner() {
	var $banner = $(".upgrade_notice");
	$banner.css("font-size", "");
	/* responsive.css hides the header at the same width as it makes the banner one line. */
	if (!$banner.length || (!$("html").hasClass("Theme--legacyOS") && $("#header").css("display") !== "none")) return;
	var size = parseFloat($banner.css("font-size"));
	/* Browser zoom can round the widths 1px apart when the text does fit. */
	while (size > 1 && $banner[0].scrollWidth > $banner[0].offsetWidth + 1) {
		size -= 0.5;
		$banner.css("font-size", size + "px");
	}
}

/** Fit the banner each time Unraid changes its message, and when the window changes size.
 *  showMenu() and closeMenu() fit it too: with the sidebar, the menu makes it narrower. */
function caTrackBanner() {
	caFitBanner();
	$(window).on("resize.caBanner", caFitBanner);
	var observer = new MutationObserver(caFitBanner);
	$(".upgrade_notice").each(function() { observer.observe(this, { childList: true, subtree: true, characterData: true }); });
}

/**
 * Disable the main search input (during alerts).
 */
function disableSearch() {
	$("#searchBox").prop("disabled",true);
	$("#searchBox").blur();
}

/**
 * Re-enable the search input after `disableSearch()`.
 */
function enableSearch() {
	$("#searchBox").prop("disabled",false);
}

/**
 * If the field is empty but a search is still active (e.g. user backspaced in the modal and closed it),
 * put data.committedSearchFilter back in the input so the bar/modal show the current query.
 */
function caRestoreCommittedSearchTermIntoBoxIfEmpty() {
	var d = typeof data !== "undefined" && data ? data : null;
	if (!d) return false;
	var c = $.trim(String(d.committedSearchFilter || ""));
	var v = $.trim(String($("#searchBox").val() || ""));
	if (!c || v) return false;
	$("#searchBox").val(c);
	return true;
}

/**
 * Filled overlay + fixed panel (same #searchBox + Awesomplete).
 * @param {object} [options] noRefocus: if true, do not move focus to #searchBox (e.g. focus handler already has it).
 */
function caOpenSearchModal(options) {
	/* Desktop uses the always-visible inline search input + horizontal
	   suggestion strip in .searchArea instead of the modal flow. Route
	   to focusing the inline input so the Cmd/Ctrl+K global hotkey
	   (caInitGlobalSearchHotkeyOverride) still puts the cursor on the
	   primary desktop search control instead of becoming a no-op.
	   body.ca_searchModalOpen is deliberately never set on desktop —
	   that class is what the .ca_modal_overlay click handler (and a
	   handful of other places) checks to decide "click outside should
	   close" / "input got focus while modal is open", and it would
	   otherwise tear the inline strip down whenever the user clicks
	   a caret. */
	if (window.innerWidth >= 768) {
		try {
			var $inline = $("#caInlineSearchBox");
			if ($inline.length && $inline.is(":visible")) {
				$inline.trigger("focus").select();
			}
		} catch (e) { /* no-op */ }
		return;
	}
	options = options || {};
	caRestoreCommittedSearchTermIntoBoxIfEmpty();
	$("body").addClass("ca_searchModalOpen");
	caInitSearchModalSuggestionInputMode();
	$("#searchFilter").removeClass("ca_searchInputCollapsed");
	requestAnimationFrame(function() {
		setTimeout(function() {
			if (!options.noRefocus) {
				$("#searchBox").trigger("focus");
			}
			/* Always refresh chips when reopening: committed text is often already in #searchBox (didRestore false). */
			var kick = function() {
				caKickSearchModalAwesomplete();
			};
			requestAnimationFrame(function() {
				kick();
				setTimeout(kick, 40);
				setTimeout(kick, 100);
			});
			/* Ensure the Awesomplete dropdown area is open/visible when the modal opens, but only when the
			   input has enough text. Otherwise force it closed so stale suggestions don't flash. */
			try {
				if (typeof searchBoxAwesomplete !== "undefined" && searchBoxAwesomplete) {
					var minChars = typeof searchBoxAwesomplete.minChars === "number" ? searchBoxAwesomplete.minChars : 2;
					var hasEnough = !data.docker && $.trim(String($("#searchBox").val() || "")).length >= minChars;
					if (hasEnough && !searchBoxAwesomplete.opened) {
						if (typeof searchBoxAwesomplete.open === "function") searchBoxAwesomplete.open();
					} else if (!hasEnough) {
						if (typeof searchBoxAwesomplete.close === "function") searchBoxAwesomplete.close();
					}
				}
			} catch (e) { /* no-op */ }
			caSyncSearchModalClearButton();
		}, 0);
	});
}

/** Run Awesomplete's internal evaluate (jQuery .trigger("input") does not always fire native listeners). */
function caRunSearchBoxAwesompleteEvaluate() {
	var el = document.getElementById("searchBox");
	if (!el || typeof searchBoxAwesomplete === "undefined" || !searchBoxAwesomplete) return;
	if (typeof searchBoxAwesomplete.evaluate === "function") {
		searchBoxAwesomplete.evaluate();
	} else {
		var ev;
		try {
			ev = typeof InputEvent === "function" ? new InputEvent("input", { bubbles: true, cancelable: true }) : new Event("input", { bubbles: true });
		} catch (err) {
			ev = new Event("input", { bubbles: true });
		}
		el.dispatchEvent(ev);
	}
}

/**
 * Re-run suggestions when the search modal is shown.
 * - If the field meets minChars, run evaluate() so the list (re)populates from the current term.
 * - If the field is empty/below minChars, run evaluate() anyway so Awesomplete drops any cached
 *   `<li>` items from a prior search and then close the dropdown.
 */
function caKickSearchModalAwesomplete() {
	if (typeof searchBoxAwesomplete === "undefined" || !searchBoxAwesomplete) return;
	var $el = $("#searchBox");
	if (!$el.length) return;
	var v = String($el.val() || "");
	var minC = typeof searchBoxAwesomplete.minChars === "number" ? searchBoxAwesomplete.minChars : 2;
	caRunSearchBoxAwesompleteEvaluate();
	if (v.length < minC) {
		try { searchBoxAwesomplete.close(); } catch (e) { /* no-op */ }
	}
}

/**
 * Search suggestions: once the user uses the mouse to hover a suggestion, do not keep
 * the keyboard-selected suggestion "hovered" when the mouse leaves. Require another
 * ArrowUp/ArrowDown keypress to re-enable the keyboard hover state.
 */
function caInitSearchModalSuggestionInputMode() {
	if (window.ca_searchModalSuggestionInputModeInit) return;
	window.ca_searchModalSuggestionInputModeInit = true;

	/* Mouse hover marks "mouse used" */
	$(document).on("mouseenter.caSuggestionInputMode", "body.ca_searchModalOpen #searchFilter .awesomplete > ul > li", function() {
		$("body").addClass("ca_suggestionMouseUsed");
		/* Keep arrow-key navigation working by ensuring the input stays focused.
		   Use the native focus() so we can pass preventScroll (jQuery .trigger("focus") can't). */
		try {
			var $sb = $("#searchBox");
			if ($sb.length && !$sb.is(":focus")) {
				$sb[0].focus({ preventScroll: true });
			}
		} catch (err) { /* no-op */ }
	});

	/* Arrow key navigation clears "mouse used" so keyboard hover can show again */
	$(document).on("keydown.caSuggestionInputMode", "#searchBox", function(e) {
		var k = e && (e.key || e.keyCode);
		if (k === "ArrowDown" || k === "ArrowUp" || k === 40 || k === 38) {
			$("body").removeClass("ca_suggestionMouseUsed");
		}
	});

	/*
	Ensure arrow-key navigation always works even if focus drifts after mouse hover:
	on ArrowUp/ArrowDown while the search modal is open, force focus back to #searchBox
	and clear ca_suggestionMouseUsed. Capture phase is required so this runs before
	Awesomplete's own keydown handler — jQuery does not expose the capture flag.
	*/
	try {
		var sbArrow = $("#searchBox")[0];
		if (sbArrow && !sbArrow.__caSuggestionArrowKeyCap) {
			sbArrow.__caSuggestionArrowKeyCap = true;
			window.addEventListener("keydown", function(e) {
				if (!$("body").hasClass("ca_searchModalOpen")) return;
				var k = e && (e.key || e.keyCode);
				if (!(k === "ArrowDown" || k === "ArrowUp" || k === 40 || k === 38)) return;
				try {
					var $sb = $("#searchBox");
					if ($sb.length && !$sb.is(":focus")) {
						$sb[0].focus({ preventScroll: true });
					}
				} catch (err) { /* no-op */ }
				$("body").removeClass("ca_suggestionMouseUsed");
			}, true);
		}
	} catch (err) { /* no-op */ }

	/*
	Enter key: if the mouse was used (so keyboard highlight is suppressed) and nothing is
	currently hovered by the mouse, prevent Awesomplete from selecting the last keyboard
	item on Enter. This keeps the raw input value as the search term. Capture phase is
	required to run before Awesomplete — jQuery does not expose the capture flag.
	*/
	try {
		var sbEnter = $("#searchBox")[0];
		if (sbEnter && !sbEnter.__caSuggestionInputModeEnterCap) {
			sbEnter.__caSuggestionInputModeEnterCap = true;
			sbEnter.addEventListener("keydown", function(e) {
				var k = e && (e.key || e.keyCode);
				if (!(k === "Enter" || k === 13)) return;
				if (!$("body").hasClass("ca_suggestionMouseUsed")) return;
				if ($("body.ca_searchModalOpen #searchFilter .awesomplete > ul > li:hover").length) return;

				/* Clear any active selection before Awesomplete's key handler runs */
				try {
					if (typeof searchBoxAwesomplete !== "undefined" && searchBoxAwesomplete) {
						searchBoxAwesomplete.index = -1;
					}
				} catch (err) { /* no-op */ }
			}, true);
		}
	} catch (err) { /* no-op */ }
}

/**
 * If the field has any text (committed search or draft), focus/mousedown reopens the search modal
 * so Awesomplete uses the in-modal chip layout. (mousedown runs when the input is already focused.)
 * Empty field: opening the modal is done via the search icon or by focusing #searchBox (e.g. Tab).
 */
function caReopenSearchModalIfNeeded() {
	if ($("body").hasClass("ca_searchModalOpen")) return;
	var v = $.trim(String($("#searchBox").val() || ""));
	if (!v) {
		caRestoreCommittedSearchTermIntoBoxIfEmpty();
		v = $.trim(String($("#searchBox").val() || ""));
	}
	if (!v) return;
	caOpenSearchModal({ noRefocus: true });
	var afterListReady = function() {
		if (typeof searchBoxAwesomplete === "undefined" || !searchBoxAwesomplete) return;
		var list = searchBoxAwesomplete._list;
		if (list == null) {
			try { list = searchBoxAwesomplete.list; } catch (e) { list = null; }
		}
		if (!list || (Array.isArray(list) && !list.length)) {
			if (typeof populateAutoComplete === "function") {
				populateAutoComplete(function() {
					caRunSearchBoxAwesompleteEvaluate();
				});
			} else {
				caRunSearchBoxAwesompleteEvaluate();
			}
			return;
		}
		caRunSearchBoxAwesompleteEvaluate();
	};
	/* Defer until modal + layout; repeat so Awesomplete sees the visible ul (flex-wrap) */
	var kick = function() { afterListReady(); };
	requestAnimationFrame(function() {
		requestAnimationFrame(function() {
			kick();
			setTimeout(kick, 0);
			setTimeout(kick, 40);
			setTimeout(kick, 100);
		});
	});
}

/**
 * Tear down the search modal: body classes, Awesomplete, optional draft discard.
 *
 * @param {object} [options] discardDraft: restore committed term or clear when abandoning modal
 */
function caCloseSearchModal(options) {
	options = options || {};

	/*
	Abandonment paths (backdrop click, focusout, ESC) pass discardDraft:true:
	- If an active committed search exists, restore the input to that committed term
	  (so reopening shows the prior search and its autocomplete).
	- Otherwise, clear the draft entirely so reopening starts blank.
	Commit paths (doSearch) pass nothing and must not have the input touched here.
	*/
	if (options.discardDraft) {
		try {
			var d = (typeof data !== "undefined" && data) ? data : null;
			var committed = d ? $.trim(String(d.committedSearchFilter || "")) : "";
			var hasActive = d && !!(d.searchActive || d.searchFlag || d.docker);
			$("#searchBox").val((committed && hasActive) ? committed : "");
			/* Force Awesomplete to re-evaluate against the new value so its cached <li> list updates
			   (empty input drops the list; a restored committed term repopulates from that term). */
			if (typeof searchBoxAwesomplete !== "undefined" && searchBoxAwesomplete && typeof searchBoxAwesomplete.evaluate === "function") {
				searchBoxAwesomplete.evaluate();
			}
		} catch (e) { /* no-op */ }
	}

	$("body").removeClass("ca_searchModalOpen ca_suggestionMouseUsed ca_awesomplete_open");
	if (typeof searchBoxAwesomplete !== "undefined" && searchBoxAwesomplete) {
		try { searchBoxAwesomplete.close(); } catch (e) { /* no-op */ }
	}
	try {
		var $sb = $("#searchBox");
		if ($sb.is(":focus")) $sb.trigger("blur");
	} catch (e) { /* no-op */ }
	caSyncSearchFilterCollapsed();
}

/** Modal: show X when there is text to clear or an active search/docker context to exit. */
function caSyncSearchModalClearButton() {
	var $x = $(".searchModalClearBtn");
	if (!$x.length) return;
	var v = $.trim(String($("#searchBox").val() || ""));
	var d = typeof data !== "undefined" && data ? data : null;
	var c = d ? $.trim(String(d.committedSearchFilter || "")) : "";
	var hasActive = d && !!(d.searchActive || d.searchFlag || d.docker);
	var show = !!v;
	if (!show && c && hasActive) {
		show = true;
	}
	if (show) {
		$x.removeClass("ca_hide");
	} else {
		$x.addClass("ca_hide");
	}
}

/** Toolbar: icon-only row; full input only while the search modal is open. */
function caSyncSearchFilterCollapsed() {
	var $f = $("#searchFilter");
	if (!$f.length) return;
	if ($("body").hasClass("ca_searchModalOpen")) {
		$f.removeClass("ca_searchInputCollapsed");
	} else {
		$f.addClass("ca_searchInputCollapsed");
	}
	caSyncSearchModalClearButton();
}


/**
 * True if string matches common truthy tokens (true, 1, on).
 *
 * @param {string} str
 * @returns {boolean}
 */
function evaluateBoolean(str) {
	var regex=/^\s*(true|1|on)\s*$/i
	return regex.test(str);
}

/**
 * Whether the browser reports cookies enabled (via `evaluateBoolean` on `navigator.cookieEnabled`).
 */
function cookiesEnabled() {
	return evaluateBoolean(navigator.cookieEnabled);
}

/**
 * Scroll document and `.mainArea` to top (category switches rely on main pane reset).
 */
function scrollToTop() {
	/* A phone scrolls the document to keep the search box above its on-screen
	   keyboard. Live search runs while typing, so leave the document alone then. */
	if (!$("#caInlineSearchBox").is(":focus")) $('html,body').animate({scrollTop:0},0);
	/* CA's actual scroller is .mainArea, not the document. Resetting only
	   html/body left the user at the bottom of the previous category when
	   switching to a new one (eg. clicking Repositories after scrolling deep
	   into All Apps). Snap .mainArea too. */
	var ma = $(".mainArea")[0];
	if (ma) ma.scrollTop = 0;
}

/**
 * Put the document back at the top once the search box loses focus. It cannot be
 * scrolled by hand, so it would stay where the on-screen keyboard left it. Waits a
 * moment so a tap that took the focus still lands on its target.
 */
function caResetPageScrollAfterSearch() {
	setTimeout(function() {
		if (!$("#caInlineSearchBox").is(":focus")) $("html,body").scrollTop(0);
	}, 300);
}

/** Line under Home: last committed app search (after Enter/submit), not draft typing (non-clickable). */
function caSyncHomeSearchSubtitle() {
	var $el = $("#ca_homeSearchSubtitle");
	if ($el.length && typeof data !== "undefined" && data) {
		var committed = $.trim(String(data.committedSearchFilter || ""));
		/* caShowInApps puts the template Name in the search box but wants the
		   subtitle to read the URL instead. The override only applies while it
		   still belongs to the current committed term. Any new search or
		   navigation changes committedSearchFilter and the override is dropped. */
		var override = (data.committedSearchSubtitleFor && data.committedSearchSubtitleFor === committed)
			? $.trim(String(data.committedSearchSubtitle || ""))
			: "";
		var v = override || committed;
		if (!v) {
			$el.empty().addClass("ca_hide");
		} else {
			$el.text(v).removeClass("ca_hide");
		}
	}
	caSyncHomeMenuLabel();
}

/**
 * Toggle the Home menu item's label between "Home" and "Clear Search" based on whether
 * a search is in progress. The two translated strings come from data attributes set by skin.html.
 */
function caSyncHomeMenuLabel() {
	var d = (typeof data !== "undefined" && data) ? data : null;
	var c = d ? $.trim(String(d.committedSearchFilter || "")) : "";
	var hasActive = d && !!(d.searchActive || d.searchFlag || d.docker);
	var inProgress = !!c || hasActive;
	if (!c && typeof caUpdateAllResults === "function") caUpdateAllResults(); // the search was cleared
	$(".caHomeMenuLabel").each(function() {
		var $el = $(this);
		var home = $el.attr("data-home-label") || "Home";
		var clear = $el.attr("data-clear-label") || "Clear Search";
		var want = inProgress ? clear : home;
		if ($el.text() !== want) $el.text(want);
	});
	$(".caAllAppsMenuLabel").each(function() {
		var $el = $(this);
		var allApps = $el.attr("data-all-apps-label") || "All Apps";
		var allResults = $el.attr("data-all-results-label") || "All Results";
		var want = inProgress ? allResults : allApps;
		if ($el.text() !== want) $el.text(want);
	});
}

/** If the box was edited (e.g. backspaced) but not submitted, put the last committed search back. Called from the nav menu (#mobileMenu) or page change (changePage / dockerSearch). */
function caRestoreCommittedSearchIfDrafted() {
	if (typeof data === "undefined" || !data) return;
	var c = $.trim(String(data.committedSearchFilter || ""));
	if (!c) return;
	var cur = $.trim(String($("#searchBox").val() || ""));
	if (cur === c) return;
	$("#searchBox").val(c);
	caSyncSearchFilterCollapsed();
}

/**
 * Translate via Dynamix `_()` — thin wrapper for consistency in CA JS.
 *
 * @param {string} string
 * @returns {string}
 */
function tr(string) {
	return _(string);
}

/**
 * Show full-screen blocker element before a hard reload/navigation.
 */
function caBlockViewportForReload() {
	try {
		$("#caViewportBlocker").removeClass("ca_hide");
	} catch(e) {}
}

/**
 * Non-auto-reloading fatal banner: user must click or keypress to trigger Home or `location.reload()`.
 *
 * Used for the benign cross-tab "another instance updated the feed" reload — a
 * stale tab just needs to pick up fresh content. For an actual failed request
 * (a broken exec.php POST) use caShowFatalErrorBanner instead, which shows
 * explicit buttons and error detail rather than reloading on any click.
 *
 * @param {string} [message] Banner text (translated default when empty)
 * @param {*} _unusedDelay Reserved
 */
function caShowFatalReloadBanner(message, _unusedDelay) {
	try {
		if (window.ca_reloadPending) return;
		window.ca_reloadPending = true;
		try {
			if (typeof closeSidebar === "function") closeSidebar(true, true);
		} catch(e) {}
		var msg = (typeof message === "string" && message) ? message : tr("Click anywhere to reload the page.");

		var $banner = $(".ca_bottomBanner");
		var $msg = $(".ca_fatalReloadBanner");
		if ($banner.length && $msg.length) {
			$(".ca_pageGeometryChange").addClass("ca_hide");
			$msg.text(msg).removeClass("ca_hide");
			$banner.removeClass("ca_hide");
		} else {
			alert(msg);
		}

		var doHomeReload = function() {
			window.location.reload();
		};
		/* User-driven reload instead of a timer: multiple tabs receiving the
		   same "feed updated" signal would otherwise all reload simultaneously,
		   each spawning a new tabId and pile of cache files. Waiting for an
		   explicit click means tabs only reload when the user actually wants
		   to reuse them. Capture phase + once: true so the very first input
		   anywhere triggers it without bubbling into other handlers first. */
		var onAny = function() {
			document.removeEventListener("click", onAny, true);
			document.removeEventListener("keydown", onAny, true);
			/* If a real exec.php failure has since taken the banner over via
			   caShowFatalErrorBanner, don't reload out from under its buttons and
			   error detail — let this click reach those buttons instead. */
			if (window.ca_fatalErrorActive) return;
			doHomeReload();
		};
		document.addEventListener("click", onAny, true);
		document.addEventListener("keydown", onAny, true);
	} catch(e) {
		var $homeBtn = $(".startupButton").first();
		if ($homeBtn.length) $homeBtn.trigger("click");
		else window.location.reload();
	}
}

/**
 * Fatal ERROR banner (a failed exec.php request) with explicit Ignore /
 * Download logs / Reload buttons. Unlike caShowFatalReloadBanner — the
 * click-anywhere feed-update reload — this one NEVER reloads on a stray click;
 * the user chooses. Shows `message`, and the caller appends the failed action
 * and a PHP-log tail beneath it.
 *
 * CA itself is hidden until the user picks Ignore, so nothing in it can be used.
 * The rest of the Unraid page keeps working, so the viewport is not blocked.
 *
 * @param {string} [message] Banner text (translated default when empty)
 */
function caShowFatalErrorBanner(message) {
	try {
		/* Gate on THIS banner's own flag, NOT the shared ca_reloadPending: a real
		   failure must be able to take over even if the benign feed-update banner
		   (caShowFatalReloadBanner) already claimed ca_reloadPending first —
		   otherwise the failure's buttons and diagnostics are silently dropped.
		   Setting ca_reloadPending too then suppresses any later feed banner. */
		if (window.ca_fatalErrorActive) return;
		window.ca_fatalErrorActive = true;
		window.ca_reloadPending = true;
		try {
			if (typeof closeSidebar === "function") closeSidebar(true, true);
		} catch(e) {}
		/* An open dialog would sit on top of the banner or keep the page blocked. */
		try { swal.close(); } catch(e) {}
		var msg = (typeof message === "string" && message) ? message : tr("Something went wrong.");

		var $banner = $(".ca_bottomBanner");
		var $msg = $(".ca_fatalReloadBanner");
		var $buttons = $(".ca_fatalReloadButtons");
		if ($banner.length && $msg.length && $buttons.length) {
			$(".ca_pageGeometryChange").addClass("ca_hide");
			$msg.text(msg).removeClass("ca_hide");
			/* Namespaced + off-first so re-showing the banner never stacks
			   duplicate handlers on the buttons. */
			$(".ca_fatalReloadBtn").off("click.caFatal").on("click.caFatal", function() {
				window.location.reload();
			});
			$(".ca_fatalIgnoreBtn").off("click.caFatal").on("click.caFatal", function() {
				caDismissFatalReloadBanner();
				if ( ! data.searchInProgress && typeof caInlineSearchAfterError === "function") caInlineSearchAfterError();
			});
			$(".ca_fatalDownloadBtn").off("click.caFatal").on("click.caFatal", caDownloadFatalLogs);
			$buttons.removeClass("ca_hide");
			$banner.removeClass("ca_hide");
			/* The feed-update banner may have blocked the viewport already. */
			$("#caViewportBlocker").addClass("ca_hide");
			$("body").addClass("caFatalError");
		} else {
			/* Skin markup missing (shouldn't happen): fall back to a confirm. */
			if (confirm(msg + "\n\n" + tr("Reload the page now?"))) window.location.reload();
			else { window.ca_fatalErrorActive = false; window.ca_reloadPending = false; }
		}
	} catch(e) {
		var $homeBtn = $(".startupButton").first();
		if ($homeBtn.length) $homeBtn.trigger("click");
		else window.location.reload();
	}
}

/**
 * Dismiss the fatal reload banner (the Ignore action): hide the banner and its
 * buttons, clear the appended message / PHP-log detail, show CA again,
 * and clear the pending flag so a later failure can raise the banner again.
 */
function caDismissFatalReloadBanner() {
	try {
		$(".ca_fatalReloadButtons").addClass("ca_hide");
		$(".ca_fatalReloadBanner").addClass("ca_hide").empty();
		$(".ca_bottomBanner").addClass("ca_hide");
		$(".ca_pageGeometryChange").removeClass("ca_hide");
		$("#caViewportBlocker").addClass("ca_hide").removeClass("caReloadBlur");
		$("body").removeClass("caFatalError");
		window.ca_fatalErrorActive = false;
		window.ca_reloadPending = false;
	} catch(e) {}
}

/**
 * "Download logs" action on the fatal banner: trigger the standalone
 * downloadlog.php (a GET that streams a zip of CA's logs). Kept off post() /
 * exec.php on purpose — the banner is only up because a post() just failed, so
 * reusing that path would hit the same broken endpoint / stale csrf_token. The
 * server's Content-Disposition: attachment means the browser downloads without
 * navigating away, so the banner stays up.
 */
function caDownloadFatalLogs() {
	try {
		if (typeof downloadLogURL !== "string" || !downloadLogURL) return;
		var a = document.createElement("a");
		a.href = downloadLogURL;
		a.rel = "noopener";
		a.download = "";	// without it beforeunload fires, which stops the container stats
		document.body.appendChild(a);
		a.click();
		document.body.removeChild(a);
	} catch(e) {
		try { window.location = downloadLogURL; } catch(e2) {}
	}
}

/**
 * Append the name of the exec.php action that failed under the fatal banner's
 * message, so the user (and support) sees WHICH request broke — not just that
 * something did. Best-effort; no-op when the action or banner is absent.
 */
function caAppendFatalActionDetail(action) {
	try {
		if ( ! action ) return;
		var $msg = $(".ca_fatalReloadBanner");
		if ( ! $msg.length ) return;
		$msg.find(".caErrorAction").remove();
		/* .text() so the action id can't inject markup into the banner. */
		$("<div>").addClass("caErrorAction").text(tr("Failed action") + ": " + action).appendTo($msg);
	} catch(e) {}
}

/**
 * Best-effort: fetch the last line or two of the system PHP error log and append
 * them, as a muted detail block, beneath the fatal reload banner's message so
 * the user (and support) can see WHY the POST failed without digging through
 * logs. Any failure — endpoint unreachable, empty log, banner not on the page —
 * silently leaves the banner as-is.
 *
 * A plain GET to errorLogURL, NOT the usual post(): the banner only ever appears
 * because a post() to exec.php just failed, so reusing that path would hit the
 * same broken endpoint / stale csrf_token. See include/errorlog.php.
 */
function caAppendPhpLogTail() {
	try {
		if (typeof errorLogURL !== "string" || !errorLogURL) return;
		$.get(errorLogURL, {lines: 2}).done(function(result) {
			var tail = (result && typeof result.log === "string") ? result.log : "";
			if ( ! tail ) return;
			var $msg = $(".ca_fatalReloadBanner");
			if ( ! $msg.length ) return;
			/* .text() so raw log content (may contain <, &, quotes) is escaped
			   and can't inject markup into the banner. */
			$("<div>").addClass("caErrorLogDetail").text(tail).appendTo($msg);
		});
	} catch(e) {}
}

/**
 * Show the bottom banner announcing a required reload, wait `delayMs`
 * (default 5s), then run the reload routine. Used in place of an immediate
 * auto-reload after a settings change or a repository enable/disable so the
 * user sees why the page is about to refresh.
 *
 * An optional `beforeReload(done)` callback runs when the countdown elapses and
 * MUST call `done()` to perform the reload. The repository path uses this to
 * defer its /tmp wipe until after the countdown — nothing destructive happens
 * while the banner is up.
 *
 * @param {function} [beforeReload] Optional pre-reload step; receives a `done` callback.
 * @param {number}   [delayMs]      Countdown in ms (default 5000).
 * @param {string}   [message]      Translated text to show instead of the default. Not escaped.
 */
function caShowReloadNoticeBanner(beforeReload, delayMs, message) {
	if (window.ca_reloadPending) return;
	window.ca_reloadPending = true;
	window.ca_reloadCountdown = true;
	delayMs = (typeof delayMs === "number") ? delayMs : 5000;

	try { if (typeof closeSidebar === "function") closeSidebar(true, true); } catch (e) {}

	/* Blurred, full-screen blocker so the user can't interact with the
	   about-to-be-stale page while the countdown runs (z-index 9999, below the
	   .ca_bottomBanner toast at 10000 so the message stays crisp on top). */
	$("#caViewportBlocker").addClass("caReloadBlur").removeClass("ca_hide");

	var baseMsg = message || tr("Community Applications needs to reload for the changes to take effect");
	var $banner = $(".ca_bottomBanner");
	var $msg = $(".ca_fatalReloadBanner");
	var secs = Math.ceil(delayMs / 1000);
	/* baseMsg is a fixed translated string (no user input) so .html() is safe;
	   the live countdown sits on its own line beneath it. */
	var render = function() {
		$msg.html(baseMsg + "<br><span class='caReloadCountdown'>" + tr("Reloading in") + " " + secs + "s</span>");
	};
	if ($banner.length && $msg.length) {
		$(".ca_pageGeometryChange").addClass("ca_hide");
		render();
		$msg.removeClass("ca_hide");
		$banner.removeClass("ca_hide");
	}

	var tick = setInterval(function() {
		secs = Math.max(0, secs - 1);
		render();
		if (secs <= 0) clearInterval(tick);
	}, 1000);

	var doReload = function() {
		window.location.reload();
	};

	setTimeout(function() {
		window.ca_reloadCountdown = false;
		clearInterval(tick);
		if (typeof beforeReload === "function") {
			try { beforeReload(doReload); return; } catch (e) { /* fall through */ }
		}
		doReload();
	}, delayMs);
}

/**
 * Reload after the server ran out of memory and saved a higher limit, which it does
 * only a few times (see include/memory_recovery.php). The reloaded page shows a
 * warning. Used by post(), and by the ajaxError handler in Apps.page for
 * requests that do not go through post().
 *
 * @param {object} xhr The failed request
 * @returns {boolean} True when the page is reloading, so the failure needs no error banner
 */
function caHandleMemoryRaised(xhr) {
	if (window.ca_memoryReload) return true;
	if ( ! xhr || ! xhr.responseJSON || xhr.responseJSON.memoryRaised !== true) return false;
	/* A countdown for a settings or repository change already ends in a reload, and
	   may have work to do first. */
	if (window.ca_reloadCountdown) return true;

	window.ca_memoryReload = true;
	try { swal.close(); } catch(e) {}
	myCloseSpinner();
	/* Another banner may be up already, and would stop this one from showing. */
	caDismissFatalReloadBanner();
	$("body").addClass("caMemoryReload");
	caShowReloadNoticeBanner(null, 3000, tr("Community Applications ran out of memory"));
	return true;
}

/**
 * Same as {@link post} but forces `noSpinner` (logging prefix "No Spin Post").
 *
 * @param {object|function} options POST payload or callback when first arg is the callback
 * @param {function} [callback]
 */
function postNoSpin(options,callback) {
	var msg = "No Spin Post: ";
	caDebug(msg+JSON.stringify(options));
	if ( typeof options === "function" ) {
		callback = options;
		options = {};
	}
	options.noSpinner = true;
	return post(options,callback);
}

/**
 * AJAX POST to Community Applications `execURL` with spinner refcount, `tabId` stamp, and script eval.
 *
 * @param {object} [options] action and POST fields; `noSpinner` skips overlay; `tabId` optional override
 * @param {function} [callback] Receives parsed JSON response
 */
function post(options,callback) {
	if ( typeof options === "function" ) {
		callback = options;
		options = {};
	} else {
		var msg = postCount > 0 ? "Embedded Post: " : "Post: ";
		caDebug(msg+JSON.stringify(options));
	}
	if ( ! options || typeof options !== "object" ) {
		options = {};
	}
	/* Stamp the per-tab id on every request so paths.php can suffix the cache
	   files for this tab. Skipped only if the caller already supplied one. */
	if (options && typeof options === "object" && !options.tabId && typeof data !== "undefined" && data.tabId) {
		options.tabId = data.tabId;
	}
	/* Cross-tab feed-update detection. Once a tab has rendered its first
	   content (Apps.page arms caFeedTrackingArmed in get_content's success
	   callback — at which point displayed-{tabId}.json is guaranteed to
	   exist on disk), every subsequent request carries caFeedCheck=true.
	   exec.php's pre-switch guard re-checks the file's existence; if
	   another tab triggered a DownloadApplicationFeed (which wipes
	   tempFiles), the file is gone and the server short-circuits with
	   feedUpdated=true — the done callback below shows the reload banner.
	   No nchan, no buffered-message race; the check only fires when the
	   user actually does something on a stale tab. */
	if (window.caFeedTrackingArmed && !options.caFeedCheck) {
		options.caFeedCheck = true;
	}
	if ( ! options.noSpinner ) {
		if ( postCount == 0) {
			if ( ! $(".ca_sweetalert_open").length ) {
				mySpinner();
			}

		}
		postCount++;
	}

	return $.post(execURL,options).done(function(result) {
		/* Server's pre-switch guard short-circuited: another tab triggered
		   a feed download while this tab was sitting around, our per-tab
		   displayed cache is gone, and the action we were about to do
		   would be running against stale state. Show the reload banner
		   and stop processing this response (no script eval, no caller
		   callback — they'd be operating on the empty {feedUpdated:true}
		   payload anyway). */
		if (result && (result.feedUpdated || result.feedMismatch)) {
			if (result.feedMismatch) caSessSet("ca_forceFeedReload", "true");
			if (typeof caHandleForeignFeedUpdate === "function") {
				caHandleForeignFeedUpdate(result.feedMismatch
					? tr("The application feed does not match. Community Applications must reload. Click anywhere to reload the page.")
					: undefined);
			}
			if ( ! options.noSpinner ) {
				postCount--;
				if (postCount < 0) postCount = 0;
				if (postCount === 0) myCloseSpinner();
			}
			return;
		}
		if (result.script) {
			try {
				eval(result.script);
			} catch(e) {
				alert("Could not execute result.script "+e);
			}
		}
		if (result.globalScript) {
			try {
				eval(result.globalScript);
			} catch(e) {
				alert("Could not execute result.globalScript "+e);
			}
		}
		if ( typeof callback === "function" ) {
			try {
				callback(result);
			} catch(e) {
				if ( ! data.loggedOut ) {
					post({action:'javascriptError',postCall:options.action,retval:result});
					alert("Fatal error during "+options.action+" "+e);
				}
			}
		}

		/* After a user-driven server round-trip, hide any parent-with-subs
		   the user expanded but never picked from. Branches that hold the
		   active selection are left in whatever expanded/compact state the
		   click handler left them in — we don't snap a freshly-picked
		   branch back to compact mid-flow. Skipped for noSpinner / postNoSpin
		   so background polls don't yank UI state. */
		if (!options.noSpinner && typeof caHideUnselectedSubs === "function") {
			caHideUnselectedSubs();
		}


		if ( ! options.noSpinner ) {
			postCount--;
			if (postCount < 0) {
				postCount = 0;
			}
			if ( postCount == 0 ) {
				myCloseSpinner();
			}
		}

	}).fail(function(result){
		if ( ! options.noSpinner ) {
			postCount--;
			if (postCount < 0) {
				postCount = 0;
			}
			if (postCount === 0) {
				myCloseSpinner();
			}
		}
		/* Suppress the failed-communication banner when the user clicked
		   EXIT on the updating-applications popup — the failure is just the
		   in-flight POST being aborted by the impending history.back() nav. */
		if (data.quittingUpdate) return;
		if (caHandleMemoryRaised(result)) return;
		/* Failed POST (network glitch, or a stale csrf_token after the server
		   was reset) leaves this tab unable to talk to the server. Hide CA and
		   show the error banner with explicit Ignore / Download
		   logs / Reload buttons (NOT the click-anywhere feed-update banner) so a
		   stray click can't discard the page or the error detail we append. */
		/* Only enrich on the error banner's FIRST show — gate on ca_fatalErrorActive
		   (not ca_reloadPending, which a benign feed banner may already hold) so a
		   real failure still gets its action / log lines, and repeated in-flight
		   failures while the error banner is up don't stack duplicates. */
		var caFirstShow = ! window.ca_fatalErrorActive;
		caShowFatalErrorBanner(tr("Unfortunately something went wrong."));
		if (caFirstShow) {
			/* Name the failed action, then pull in the tail of /var/log/phplog,
			   so the banner says more than "something went wrong". Both are
			   best-effort and shown under the message. */
			caAppendFatalActionDetail(options && options.action);
			caAppendPhpLogTail();
		}
	});
}

function overrideSweetAlertConfirm() {
	$("body").addClass("ca_done_override");
}
function restoreSweetAlertConfirm() {
	$("body").removeClass("ca_done_override");
}
/**
 *
 * Per-tab session-storage helpers used in place of cookies for transient CA
 * state (sidebar app, plugin-install round-trip, language update, etc.) so two
 * CA tabs in the same browser can't overwrite each other's state. Wrapped in
 * try/catch because sessionStorage access throws in some private-mode contexts.
 *
 * @param {string} key
 * @returns {?string}
 */
function caSessGet(key) {
	try { return sessionStorage.getItem(key); } catch (e) { return null; }
}
function caSessSet(key, value) {
	try { sessionStorage.setItem(key, value); } catch (e) { /* no-op */ }
}
function caSessRemove(key) {
	try { sessionStorage.removeItem(key); } catch (e) { /* no-op */ }
}

/**
 * Persistent (cross-session, cross-tab) storage helpers, used in place of
 * long-lived preference cookies (startup screen, selected menu) so they survive
 * a browser restart and stay shared between tabs. Same try/catch guard.
 *
 * @param {string} key
 * @returns {?string}
 */
function caLocalGet(key) {
	try { return localStorage.getItem(key); } catch (e) { return null; }
}
function caLocalSet(key, value) {
	try { localStorage.setItem(key, value); } catch (e) { /* no-op */ }
}

/**
 * SweetAlert wrapper with search disabled for the duration; mirrors older CA alert API.
 *
 * @param {string} description Title
 * @param {string} textdescription Body HTML
 * @param {string} textimage Unused image slot
 * @param {string} imagesize Default "80"
 * @param {boolean} outsideClick Allow dismiss by backdrop
 * @param {boolean} showCancel
 * @param {boolean} showConfirm
 * @param {string} alertType SweetAlert type
 */
function myAlert(description,textdescription,textimage,imagesize, outsideClick, showCancel, showConfirm, alertType) {
	if ( !outsideClick ) outsideClick = false;
	if ( !showCancel )   showCancel = false;
	if ( !showConfirm )  showConfirm = false;
	if ( imagesize == "" ) { imagesize = "80"; }
	disableSearch();

	swal({
		title: description,
		text: textdescription,
		allowOutsideClick: outsideClick,
		allowEscapeKey: outsideClick,
		showConfirmButton: showConfirm,
		showCancelButton: showCancel,
		cancelButtonText: tr("Cancel"),
		type: alertType,
		animation: false,
		html: true
	});
}

/* caShowTemplateDiff / caHideTemplateDiff / caRenderDiff and friends moved to
   javascript/diff.js — loaded only when developer mode is enabled (the
   <script> tag in Apps.page is wrapped in a caSettings['dev'] PHP guard). */

/* Cache fitText results keyed by class + text content + overFlowType so each
   unique label is measured only once across the entire session. The shrink
   loop calls isOverflown which forces layout/reflow on every iteration, and
   ribbon labels (INSTALLED / UPDATED / Blacklisted / etc.) repeat across
   every page render — without caching we'd re-measure them constantly. */
window.caFitTextCache = window.caFitTextCache || {};
/**
 * Shrink the font-size of each matched element in 10% steps until its contents
 * no longer overflow (using {@link isOverflown}). Results are memoized in
 * `window.caFitTextCache` keyed by class, text, overflow axis, and box size so
 * repeated ribbon labels are measured only once.
 *
 * @param {boolean} [overFlowType=false] When truthy, check horizontal overflow; otherwise vertical.
 * @returns {jQuery} The original jQuery collection for chaining.
 */
jQuery.fn.fitText = function(overFlowType=false) {
	var el = this;
	var cache = window.caFitTextCache;
	$(el).each(function() {
		/* Geometry must be part of the cache key — overflow depends on the
		   element's box, so the same label/class can need different sizes in a
		   wider vs narrower container after a layout change. */
		var w = Math.round(this.clientWidth || 0);
		var h = Math.round(this.clientHeight || 0);
		var key = (this.className || "") + "|" + ((this.textContent || "").trim()) + "|" + (overFlowType ? 1 : 0) + "|" + w + "x" + h;
		if (Object.prototype.hasOwnProperty.call(cache, key)) {
			var cached = cache[key];
			if (cached !== 100) $(this).css("font-size", cached + "%");
			return;
		}
		var test = 100;
		while (isOverflown(this, overFlowType)) {
			test = test - 10;
			if (test < 10) break;
			$(this).css("font-size", test + "%");
		}
		cache[key] = test;
	});
	return el;
}

/**
 * Clone the matched element's contents into `#sidenavContent`, reset the
 * sidenav scroll position, and open the alternate-view sidebar.
 *
 * Used to project a hidden template (e.g. settings/statistics) into the
 * sidebar overlay. Calls the global {@link showAlternateView} after copying.
 *
 * @returns {jQuery} The original jQuery collection for chaining.
 */
jQuery.fn.showAlternateView = function() {
	const $src = $(this);
	const $dest = $("#sidenavContent");
	$dest.empty().append($src.contents().clone(true, true));
	/* `.sidenav` is the overflow-y:scroll container; `#sidenavContent` is just
	   the inner wrapper (no scrollbar of its own), so resetting scrollTop on
	   the wrapper is a no-op. Reset the actual scroller so alternate views
	   always open at the top. */
	$dest.closest(".sidenav").scrollTop(0);
	showAlternateView();
	return this;
}

/**
 * Get the rendered pixel width of the first matched element.
 *
 * @param {boolean} [everything=true] When true, include horizontal padding and margins; when false, content width only.
 * @returns {number} Width in pixels.
 */
jQuery.fn.getWidth = function(everything=true) {
	var width = $(this).css("width").replace("px","");
	if ( ! everything ) {
		return parseInt(width);
	}
	var paddingLeft = $(this).css("padding-left").replace("px","");
	var paddingRight = $(this).css("padding-right").replace("px","");
	var marginLeft = $(this).css("margin-left").replace("px","");
	var marginRight = $(this).css("margin-right").replace("px","");
	return parseInt(width) + parseInt(paddingLeft) + parseInt(paddingRight) + parseInt(marginLeft) + parseInt(marginRight);
}

/**
 * Attach context-menu items (text, divider, external link, or `eval` action) to `el` via `context.attach`.
 *
 * @param {Array<object>} menu Awesomplete/context menu descriptor rows
 * @param {string|JQuery} el Selector or element the menu binds to
 */
function setupContext(menu,el) {
	if ( ! menu ) return;
	var opts = [];
	menu.forEach(function(item,index){
		if ( item.text ) {
			item.text = tr(item.text);
		}
		if ( item.divider ) {
			opts.push({divider:true});
		} else {
			if ( item.link ) {
				opts.push({text:item.text,icon:item.icon,href:item.link,target:'_blank'});
			} else {
				if ( item.action ) {
					opts.push({text:item.text,icon:item.icon,action:function(){
						eval(item.action);
					}});
				}
			}
		}
	});
	if ( opts.length > 0 ) {
		context.attach(el,opts);
	}
}

/**
 * Read the computed value of a CSS custom property on `:root`.
 *
 * @param {string} varName Property name including leading `--`.
 * @returns {string} Computed value (may include leading whitespace).
 */
function cssVar(varName) {
	return window.getComputedStyle(document.documentElement).getPropertyValue(varName);
}

/**
 * True when the unified .ca_modal_overlay scrim is currently up — i.e. the
 * sidebar, mobile menu, search modal, or an nchan-flavored swal is showing.
 * Use from any handler that needs to bail out while a CA modal is active
 * instead of repeating the trigger-class union in each handler.
 *
 * Excludes MagnificPopup, which paints its own .mfp-bg scrim — callers that
 * also need to gate on mfp should add a separate `$(".mfp-bg").length` check.
 */
function caIsModalOverlayUp() {
	var $overlay = $(".ca_modal_overlay");
	return $overlay.length > 0 && $overlay.css("pointer-events") === "auto";
}

/**
 * Invoke `cb` whenever the `class` attribute of any matched element mutates.
 *
 * Sets up a `MutationObserver` per element scoped to `attributeFilter:['class']`.
 *
 * @param {function(HTMLElement, string): void} cb Callback receiving the changed element and its current `className`.
 * @returns {jQuery} The original jQuery collection for chaining.
 */
$.fn.onClassChange = function(cb) {
	return $(this).each((_, el) => {
		new MutationObserver(mutations => {
			mutations.forEach(mutation => cb && cb(mutation.target, mutation.target.className));
		}).observe(el, {
			attributes: true,
			attributeFilter: ['class'] // only listen for class attribute changes
		});
	});
}
/**
 * Invoke `callback` (bound to the element) whenever any matched element
 * transitions to not-intersecting the viewport.
 *
 * Uses `IntersectionObserver` when available; logs a console warning on older
 * browsers and silently does nothing. The observer is stashed on
 * `$.data('visibilityObserver')` for later cleanup by callers.
 *
 * @param {Function} callback Called with `this` = the element that became hidden.
 * @returns {jQuery} The original jQuery collection for chaining.
 */
$.fn.onVisibilityHidden = function(callback) {
	return this.each(function() {
		const $element = $(this);

		if ('IntersectionObserver' in window) {
			const observer = new IntersectionObserver(function(entries) {
				entries.forEach(function(entry) {
					if (!entry.isIntersecting) {
						// Element is hidden/not visible
						callback.call(entry.target);
					}
				});
			}, {
				threshold: 0
			});

			observer.observe(this);

			// Store observer for cleanup
			$element.data('visibilityObserver', observer);
		} else {
			// Fallback for older browsers
			console.warn('IntersectionObserver not supported');
		}
	});
};

/**
 * Persist CA UI state via {@link saveState}, used as the unload hook when
 * Dynamix GUI Search navigates away from the page. saveState() writes to
 * sessionStorage (was cookies pre-refactor); this is the only place where
 * a save fires off-flow from showSidebarApp.
 *
 * @returns {void}
 */
function guiSearchOnUnload() {
	saveState();
}

/**
 * Update `data.*` pagination fields from server-computed nav payload. The
 * UI is fully infinite-scroll; the only thing this still does is keep
 * `data.nextpage` / `data.totalApps` (and friends) accurate so the scroll
 * trigger and display-count math have the truth from the server.
 *
 * @param {object} navigationData `pageNumber`, `totalApps`, `maxPerPage`, `dockerSearch`
 */
function caRenderPageNavigation(navigationData) {
	var nav = navigationData || {};
	var totalApps = Math.max(0, parseInt(nav.totalApps, 10) || 0);
	var maxPerPage = Math.max(1, parseInt(nav.maxPerPage, 10) || 1);
	var totalPages = Math.max(1, Math.ceil(totalApps / maxPerPage));
	var pageNumber = Math.min(Math.max(1, parseInt(nav.pageNumber, 10) || 1), totalPages);

	data.currentpage = pageNumber;
	data.prevpage = pageNumber - 1;
	data.nextpage = (pageNumber < totalPages) ? (pageNumber + 1) : 0;
	data.totalApps = totalApps;
}

/** Sum of offsetTop along offsetParent from el up to ancestor (layout; stable when inner scroll moves getBoundingClientRect). */
function caOffsetTopWithinAncestor(el, ancestor) {
	var y = 0;
	var n = el;
	while (n && n !== ancestor) {
		y += n.offsetTop;
		n = n.offsetParent;
	}
	return n === ancestor ? y : null;
}

/**
 * Cards per request for infinite-scroll / pagination (fixed batch size).
 *
 * @returns {number}
 */
/**
 * Measure the outer box (border-box + margins) of an app card. Prefers a real
 * rendered `.ca_holder`; when none exists yet (first load) it appends a hidden
 * throwaway one so the very first fetch is already viewport-sized. The result
 * is cached on `window._caCardDims` for calls made while the grid is empty
 * (e.g. between views).
 *
 * @returns {{w:number,h:number}|null}
 */
function caMeasureCardDims() {
	/* Card size scales with font-size / zoom, so the fallback cache is keyed to
	   the current viewport geometry — a measurement taken at one size is never
	   reused after a resize/zoom. */
	var key = (window.innerWidth || 0) + "x" + (window.innerHeight || 0);
	var cached = window._caCardDims;

	/* Outer box (border-box + margins) of one card, or null when the element is
	   missing or reports a zero box. An early first paint can briefly measure
	   a real card at 0 before layout settles. In that case, fall through to the
	   visibility:hidden temp probe instead of returning a bogus 0. */
	var measure = function(el) {
		if (!el) return null;
		var r = el.getBoundingClientRect();
		var cs = getComputedStyle(el);
		var w = r.width + (parseFloat(cs.marginLeft) || 0) + (parseFloat(cs.marginRight) || 0);
		var h = r.height + (parseFloat(cs.marginTop) || 0) + (parseFloat(cs.marginBottom) || 0);
		return (w > 0 && h > 0) ? { w: w, h: h, key: key } : null;
	};

	/* Prefer a real rendered card in the grid. */
	var dims = measure($("#templates_content .ca_holder").first()[0]);

	/* None usable (empty grid or zero-box card): measure a throwaway hidden
	   .ca_holder in the live grid host. */
	if (!dims) {
		var $host = $("#templates_content .ca_templatesDisplay").first();
		if (!$host.length) $host = $("#templates_content").first();
		if ($host.length) {
			var $temp = $("<div class='ca_holder'></div>").css("visibility", "hidden").appendTo($host);
			dims = measure($temp[0]);
			$temp.remove();
		}
	}

	if (dims) {
		window._caCardDims = dims;
		return dims;
	}
	return (cached && cached.key === key) ? cached : null;
}
/**
 * Cards to fetch per request: roughly one viewport's worth plus a row of
 * overscan (minimum 12). Sizing each page to the viewport means infinite scroll
 * and backfill pull a screenful per request instead of dribbling 12 at a time,
 * which also gives a fast fling more runway before it reaches a spacer.
 *
 * Stays stable across a session's fetches (the offset/backfill math and server
 * pagination are page-number based); it is only re-evaluated at fresh-query
 * start, and a viewport change forces a fresh re-render anyway.
 *
 * @returns {number}
 */
/**
 * Inner width of the card grid plus the main-area viewport height, or null when
 * the main area isn't present yet. Used by getMaxPerPage()
 * so the grid-width lookup (with the home/templates fallbacks) lives in one place.
 *
 * @returns {{gridW:number,viewH:number}|null}
 */
function caMeasureGrid() {
	var ma = $(".mainArea")[0];
	if (!ma) return null;
	var $grid = $("#templates_content .ca_templatesDisplay").first();
	if (!$grid.length) $grid = $("#templates_content").first();
	var gridW = ($grid.length ? $grid[0].clientWidth : 0) || ma.clientWidth;
	return { gridW: gridW, viewH: ma.clientHeight };
}

function getMaxPerPage() {
	var DEFAULT = 12;
	/* Upper bound so 4K / ultrawide viewports don't request hundreds of cards in
	   one fetch (server load + DOM bloat). ~6 viewports of a 12-card layout. */
	var MAX_PER_PAGE = 150;
	var grid = caMeasureGrid();
	if (!grid || grid.gridW <= 0 || grid.viewH <= 0) return DEFAULT;
	var dims = caMeasureCardDims();
	if (!dims || dims.w <= 0 || dims.h <= 0) return DEFAULT;
	var perRow = Math.max(1, Math.floor(grid.gridW / dims.w));
	var rows = Math.max(1, Math.ceil(grid.viewH / dims.h));
	/* ~2 viewports of cards per page (plus a row of overscan). A single fetch
	   then covers a thumb-drag / track-click that lands mid-page without a blank
	   gap, and gives forward/backward scroll extra runway before hitting a
	   spacer. Minimum 12. */
	return Math.min(MAX_PER_PAGE, Math.max(DEFAULT, perRow * (rows * 2 + 1)));
}

/**
 * Override Unraid GUI search hotkey (Cmd/Ctrl+K) while CA is present,
 * so it opens CA search modal instead of Dynamix GUI search.
 */
function caInitGlobalSearchHotkeyOverride() {
	if (window.ca_globalSearchHotkeyOverrideInit) return;
	window.ca_globalSearchHotkeyOverrideInit = true;

	/* Capture phase is required so this beats Dynamix's own GUI-search hotkey handler;
	   jQuery does not expose the capture flag, so this listener stays native. */
	window.addEventListener("keydown", function(e) {
		try {
			var k = e && (e.key || e.keyCode);
			var isK = (k === "k" || k === "K" || k === 75);
			if (!isK) return;
			if (e.shiftKey || e.altKey) return;

			var isMac = (navigator.appVersion || "").indexOf("Mac") !== -1;
			var wants = isMac ? e.metaKey : e.ctrlKey;
			if (!wants) return;

			/* Always block Cmd/Ctrl+K so Dynamix's GUI-search never opens, even when CA can't act on it. */
			e.preventDefault();
			if (typeof e.stopImmediatePropagation === "function") e.stopImmediatePropagation();
			if (typeof e.stopPropagation === "function") e.stopPropagation();

			/* Swallow whenever a CA modal scrim is up. ca_searchModalOpen is
			   exempted so it falls through to the refocus path below.
			   MagnificPopup (.mfp-bg) and SweetAlert (.showSweetAlert) paint
			   their own scrims — separate checks. */
			if (caIsModalOverlayUp() && !$("body").hasClass("ca_searchModalOpen")) return;
			if ($(".mfp-bg").length) return;
			if ($(".showSweetAlert").length) return;

			/* Only open CA search when it's actually present on the page. */
			if (!$("#searchBox").length || typeof caOpenSearchModal !== "function") return;

			if ($("body").hasClass("ca_searchModalOpen")) {
				try { $("#searchBox").trigger("focus"); } catch (err) { /* no-op */ }
			} else {
				try { caOpenSearchModal(); } catch (err) { /* no-op */ }
			}
		} catch (err) { /* no-op */ }
	}, true);
}

/* jQuery's $(fn) covers both not-ready (queues) and already-ready (runs immediately). */
try {
	$(caInitGlobalSearchHotkeyOverride);
} catch (err) { /* no-op */ }

/**
 * Browser-side mirror of PHP's caIsPublicHttpUrl (include/helpers.php). Rejects
 * non-http(s) schemes, malformed URLs, and any host that resolves to loopback /
 * RFC1918 / link-local / CGNAT / IPv6 ULA / IPv6 link-local — plus the
 * decimal / hex IPv4 bypasses (`http://2130706433/` for 127.0.0.1, etc.) that
 * some browsers still resolve. Used by caSanitizeReadme to drop README links
 * that would point a click at the user's own GUI or LAN.
 *
 * DNS-rebinding-style attacks (a public hostname that resolves to a LAN IP)
 * are out of scope here — same threat model as the PHP side.
 *
 * @param {string} url
 * @returns {boolean}
 */
function caIsPublicHttpUrlJs(url) {
	if (typeof url !== "string" || url === "") return false;
	var u;
	try { u = new URL(url); } catch (e) { return false; }
	if (u.protocol !== "http:" && u.protocol !== "https:") return false;
	var host = u.hostname.toLowerCase();
	if (host === "") return false;
	/* URL.hostname already strips the brackets from IPv6 literals, but be
	   defensive in case a non-spec input ever lands here. */
	if (host.charAt(0) === "[" && host.charAt(host.length - 1) === "]") {
		host = host.substring(1, host.length - 1);
	}
	/* A trailing dot is the same host: "tower.local." is "tower.local". */
	host = host.replace(/\.+$/, "");
	/* This server under any of its own names, including ones in public DNS.
	   caServerHosts comes from PHP's caServerHostnames via Apps.page. */
	if (host === window.location.hostname.toLowerCase() || (window.caServerHosts || []).indexOf(host) !== -1) return false;
	/* Any Unraid server ({ip}.{hash}.myunraid.net) or Tailscale machine. Not all
	   of myunraid.net: connect.myunraid.net is a public site. */
	if (/(^|\.)([0-9a-f]{40}\.(my)?unraid\.net|ts\.net)$/.test(host)) return false;
	if (host === "localhost" || host === "0" || host === "0.0.0.0" || host === "::" || host === "::1" || host === "0:0:0:0:0:0:0:1") return false;
	/* IPv4 private/loopback/link-local/CGNAT ranges. Lifted into a reusable
	   block so the IPv4-mapped IPv6 case below can re-run the same checks
	   against the embedded v4. */
	function isPrivateIPv4(v4) {
		if (/^127(?:\.\d{1,3}){3}$/.test(v4)) return true;
		if (/^10(?:\.\d{1,3}){3}$/.test(v4)) return true;
		if (/^172\.(?:1[6-9]|2\d|3[01])(?:\.\d{1,3}){2}$/.test(v4)) return true;
		if (/^192\.168(?:\.\d{1,3}){2}$/.test(v4)) return true;
		if (/^169\.254(?:\.\d{1,3}){2}$/.test(v4)) return true; // link-local
		if (/^100\.(?:6[4-9]|[7-9]\d|1[01]\d|12[0-7])(?:\.\d{1,3}){2}$/.test(v4)) return true; // CGNAT 100.64/10
		return false;
	}
	if (isPrivateIPv4(host)) return false;
	/* Decimal-encoded IPv4 — a single integer that resolves to the 127/8 range. */
	if (/^\d+$/.test(host)) {
		var n = parseInt(host, 10);
		if (n === 0) return false;
		if (n >= 2130706432 && n <= 2147483647) return false;
	}
	/* Hex-encoded IPv4 (0x7f000001 etc.) — same 127/8 range. */
	if (/^0x[0-9a-f]+$/i.test(host)) {
		var hn = parseInt(host, 16);
		if (hn >= 2130706432 && hn <= 2147483647) return false;
	}
	/* IPv4-mapped IPv6 — the URL constructor normalizes `::ffff:10.0.0.1` to the
	   hex form `::ffff:a00:1` before we ever see it, so we have to match that
	   shape and reconstruct the dotted v4 ourselves. Keep the dotted-form
	   regex as a fallback for hosts that arrived non-normalized (other engines,
	   manually-constructed strings, etc.). Both forms re-run isPrivateIPv4 so
	   a hostile `http://[::ffff:10.0.0.1]/` is treated the same as `http://10.0.0.1/`. */
	var v4mappedHex = host.match(/^::ffff(?::0)?:([0-9a-f]{1,4}):([0-9a-f]{1,4})$/i);
	if (v4mappedHex) {
		var hi = parseInt(v4mappedHex[1], 16);
		var lo = parseInt(v4mappedHex[2], 16);
		var v4 = [(hi >> 8) & 0xff, hi & 0xff, (lo >> 8) & 0xff, lo & 0xff].join(".");
		if (isPrivateIPv4(v4)) return false;
	}
	var v4mappedDotted = host.match(/^::ffff(?::0)?:((?:\d{1,3}\.){3}\d{1,3})$/i);
	if (v4mappedDotted && isPrivateIPv4(v4mappedDotted[1])) return false;
	/* IPv6 ULA (fc00::/7 — first byte 0xfc or 0xfd) and link-local (fe80::/10
	   — fe8x / fe9x / feax / febx). A `:` is required to distinguish from a
	   hostname like "fc-domain.com". */
	if (/^f[cd][0-9a-f]{0,2}:/i.test(host)) return false;
	if (/^fe[89ab][0-9a-f]{0,2}:/i.test(host)) return false;
	/* mDNS (.local) and the conventional "internal" pseudo-TLDs resolve to LAN
	   hosts without DNS — same threat surface as RFC1918 above. `(^|\.)name$`
	   anchors so both `foo.local` and the bare `local` / `internal` / etc.
	   are blocked. Matches PHP caIsPrivateOrLoopbackHost. */
	if (/(^|\.)local$/.test(host)) return false;
	if (/(^|\.)(internal|intranet|lan|home|corp|private)$/.test(host)) return false;
	/* A name without a dot ("tower") only ever resolves on the local network.
	   IPv6 literals have colons instead and were checked above. */
	if (host.indexOf(".") === -1 && host.indexOf(":") === -1) return false;
	return true;
}

/**
 * Keep markdown from splitting a `//URL:https://...\\` search marker: the
 * characters it would turn into a link or into formatting become entities. A
 * term that is bold as a whole, `//**term**\\`, loses its bold marks.
 *
 * Run this on the markdown source. Only these two forms are changed, so a "//"
 * in other text or in an address is left alone.
 *
 * @param {string} markdown
 * @returns {string}
 */
function caProtectSearchMarkers(markdown) {
	return markdown
		.replace(/(^|[^:])\/\/\*\*([^*\\\r\n]{1,200})\*\*(?=\\|&#92;)/g, "$1//$2")
		.replace(/(^|[^:])\/\/(URL:[^\\\s]{1,196}?)(?=\\|&#92;)/gi, function(match, before, term) {
			return before + "//" + term.replace(/[:._*~`@]/g, function(character) {
				return "&#" + character.charCodeAt(0) + ";";
			});
		});
}

/**
 * Turn CA's search markup, `//term\\` in the template, into links that search
 * for the term. Markdown leaves one of the two backslashes, or both when they
 * were written as `&#92;`.
 *
 * Only looks at text, and never inside a link. Replacing in the HTML itself
 * would also match the `//` of an address and break its tag open, which lets
 * the text after it add attributes such as event handlers.
 *
 * Run this AFTER caSanitizeReadme, which would remove the onclick.
 *
 * @param {string} html
 * @returns {string}
 */
function caApplySidebarSearchLinksJs(html) {
	if (typeof html !== "string" || html === "") return html;
	var doc = new DOMParser().parseFromString(html, "text/html");
	$(doc.body).find("*").addBack().contents().filter(function() {
		return this.nodeType === 3 && !$(this).closest("a").length;
	}).each(function() {
		var text = this.data;
		var marker = /\/\/([^\\\x00-\x1f\x7f]{1,200})\\{1,2}/g;
		var parts = [];
		var end = 0;
		var match;
		while ((match = marker.exec(text)) !== null) {
			/* The "//" of an address that did not become a link is not a marker. */
			if (text.charAt(match.index - 1) === ":") {
				marker.lastIndex = match.index + 2;
				continue;
			}
			/* Inside code, markdown shows the entities caProtectSearchMarkers added as text. */
			var term = match[1].replace(/&#(\d{2,3});/g, function(entity, code) {
				return String.fromCharCode(code);
			});
			var search = "doSidebarSearch(" + JSON.stringify(term) + ");";
			parts.push(doc.createTextNode(text.slice(end, match.index)));
			parts.push($(doc.createElement("a")).text(term).attr({
				style: "cursor:pointer;",
				role: "button",
				tabindex: "0",
				onclick: search,
				onkeydown: 'if(event.key==="Enter"||event.key===" "){event.preventDefault();' + search + '}'
			})[0]);
			end = marker.lastIndex;
		}
		if (end) $(this).before(parts, doc.createTextNode(text.slice(end))).remove();
	});
	return doc.body.innerHTML;
}

/**
 * Decode the five XML predefined entities plus numeric character references.
 * Custom DTD entities (e.g. `&name;` from a .plg DOCTYPE) are intentionally
 * left as-is — CHANGES blocks rarely reference them and a full DTD parse
 * would dwarf the win. If a real case shows up, mirror the dev-modal pipeline
 * in diff.js (caExtractXmlEntities) for the same handling.
 */
function caXmlEntityDecode(s) {
	if (typeof s !== "string" || s === "") return "";
	/* String.fromCodePoint throws RangeError for values outside [0, 0x10FFFF],
	   and malformed XML can carry `&#99999999;` or similar — one bad entity
	   inside a remote README/CHANGES would otherwise crash the whole render.
	   Filter to the valid Unicode codepoint range; out-of-band values drop
	   to "" rather than propagating the exception. */
	function safeFromCodePoint(n) {
		if (!isFinite(n) || n < 0 || n > 0x10FFFF) return "";
		try { return String.fromCodePoint(n); } catch (e) { return ""; }
	}
	return s
		.replace(/&amp;/g, "&")
		.replace(/&lt;/g, "<")
		.replace(/&gt;/g, ">")
		.replace(/&quot;/g, "\"")
		.replace(/&apos;/g, "'")
		.replace(/&#x([0-9a-f]+);/gi, function(_, h) { return safeFromCodePoint(parseInt(h, 16)); })
		.replace(/&#([0-9]+);/g, function(_, d) { return safeFromCodePoint(parseInt(d, 10)); });
}

/**
 * Parse `<!ENTITY name "value">` declarations out of an XML document's DOCTYPE.
 *
 * Direct port of PHP `caExtractXmlEntities` (include/exec.php) — predefined
 * entities are decoded inside the captured values, then cross-references
 * between entities (`<!ENTITY full "&name;-&version;">`) are resolved with a
 * 5-pass fixed-point loop so the returned table is already fully expanded by
 * the time the caller uses it. Returns `{}` when no DOCTYPE / no declarations.
 *
 * Regex-based on purpose: malformed DTDs in real-world .plg files would make
 * a strict DOMParser pass fail; we'd rather get whatever entities we can read.
 *
 * @param {string} xmlText
 * @returns {Object<string,string>}
 */
function caExtractXmlEntitiesJs(xmlText) {
	var entities = {};
	if (typeof xmlText !== "string" || xmlText === "") return entities;
	var dtMatch = xmlText.match(/<!DOCTYPE[^\[]*\[([\s\S]*?)\]\s*>/);
	if (!dtMatch) return entities;
	var dtd = dtMatch[1];
	var entRe = /<!ENTITY\s+([A-Za-z_][\w.-]*)\s+(?:"([^"]*)"|'([^']*)')\s*>/g;
	var m;
	while ((m = entRe.exec(dtd)) !== null) {
		var name = m[1];
		var value = m[2] !== undefined ? m[2] : (m[3] !== undefined ? m[3] : "");
		/* Predefined entities first — same as PHP strtr() on extraction. */
		entities[name] = value
			.replace(/&amp;/g, "&")
			.replace(/&lt;/g, "<")
			.replace(/&gt;/g, ">")
			.replace(/&quot;/g, "\"")
			.replace(/&apos;/g, "'");
	}
	/* Resolve entity-in-entity references with the same 5-pass fixed-point loop
	   the PHP side uses. Self-references and unresolved names are left as-is. */
	var refRe = /&([A-Za-z_][\w.-]*);/g;
	for (var pass = 0; pass < 5; pass++) {
		var changed = false;
		for (var n in entities) {
			if (!Object.prototype.hasOwnProperty.call(entities, n)) continue;
			var current = entities[n];
			var selfName = n;
			var expanded = current.replace(refRe, function(match, refName) {
				if (refName === selfName) return match;
				return Object.prototype.hasOwnProperty.call(entities, refName) ? entities[refName] : match;
			});
			if (expanded !== current) {
				entities[n] = expanded;
				changed = true;
			}
		}
		if (!changed) break;
	}
	return entities;
}

/**
 * Pull the markdown text out of a .plg / template-XML CHANGES element with
 * full DTD entity substitution — `&version;`, `&name;`, etc. get expanded
 * using the DOCTYPE entity table before the markdown is rendered.
 *
 * Pipeline:
 *   1. Build the entity table from the DOCTYPE (caExtractXmlEntitiesJs already
 *      cross-resolves entity-in-entity refs so the values are flat).
 *   2. Regex-extract the inner text of `<CHANGES>` / `<Changes>` — case-
 *      insensitive so plugin (uppercase per .plg convention) and container
 *      template (mixed-case) shapes both match.
 *   3. Substitute custom entity references against the table; unknown names
 *      survive verbatim so the user sees what was broken.
 *   4. Decode predefined entities (`&amp;` → `&` etc.) via caXmlEntityDecode.
 *      Done last so a value like `https://example.com/?a=1&amp;b=2` survives
 *      the custom-substitution pass intact and decodes cleanly here.
 *
 * Regex over DOMParser everywhere — real-world .plg files sometimes have
 * malformed DTDs that fail strict parsing, and we'd rather show *most* of a
 * changelog than nothing.
 *
 * @param {string} xmlText Raw .plg or .xml content
 * @returns {string} Inner markdown text of the CHANGES element, "" if missing
 */
function caExtractChangesFromXml(xmlText) {
	if (typeof xmlText !== "string" || xmlText === "") return "";
	var m = xmlText.match(/<CHANGES\b[^>]*>([\s\S]*?)<\/CHANGES>/i);
	if (!m) return "";
	var raw = m[1];
	/* Unwrap any CDATA sections — most .plg files wrap their CHANGES markdown
	   in `<![CDATA[...]]>` so `<`/`>`/`&` don't need entity-escaping. The
	   server-side path used to get this for free via SimpleXML's LIBXML_NOCDATA;
	   our regex extraction has to strip the markers explicitly or the literal
	   `]]>` ends up in the rendered output. `g` flag handles multiple blocks. */
	raw = raw.replace(/<!\[CDATA\[([\s\S]*?)\]\]>/g, "$1");
	var entities = caExtractXmlEntitiesJs(xmlText);
	if (Object.keys(entities).length > 0) {
		raw = raw.replace(/&([A-Za-z_][\w.-]*);/g, function(match, refName) {
			return Object.prototype.hasOwnProperty.call(entities, refName) ? entities[refName] : match;
		});
	}
	return caXmlEntityDecode(raw).trim();
}

/**
 * Point the relative links and images of a rendered README at its GitHub repo.
 * Resolution follows github.com: paths are relative to the README's own folder,
 * a leading slash means the repo root, and idioms such as `../../issues` reach
 * the repo's other pages. Images inside the repo are served from
 * raw.githubusercontent.com. Absolute URLs are left alone. A raw URL does not
 * say where a branch name containing a slash ends, so only its first segment is
 * taken as the branch; folder-relative paths still resolve correctly.
 *
 * Must run before DOMPurify, which drops any URL that isn't absolute http(s).
 *
 * @param {string} html      Output of marked()
 * @param {string} sourceUrl raw.githubusercontent.com URL the README came from
 * @param {boolean} [keepFragments] Leave "#section" links alone instead of sending them to GitHub
 * @returns {string}
 */
function caResolveReadmeUrls(html, sourceUrl, keepFragments) {
	var source;
	try { source = new URL(sourceUrl); } catch (e) { return html; }
	if (source.hostname !== "raw.githubusercontent.com") return html;

	var parts = source.pathname.split("/").slice(1);
	var repo = "/" + parts.splice(0, 2).join("/");
	if (parts[0] === "refs" && (parts[1] === "heads" || parts[1] === "tags")) parts.splice(0, 2);
	if (parts.length < 2) return html;
	var root = "https://github.com" + repo + "/blob/" + parts[0] + "/";
	var file = root + parts.slice(1).join("/");

	function resolve(value) {
		/* Anything with a scheme is already absolute. */
		if (!value || /^[a-z][a-z0-9+.-]*:/i.test(value)) return value;
		try {
			if (value.charAt(0) === "/" && value.charAt(1) !== "/") return new URL("." + value, root).href;
			return new URL(value, file).href;
		} catch (e) { return value; }
	}
	function toRaw(value) {
		var url = resolve(value);
		if (url === value) return value;
		var prefix = "https://github.com" + repo + "/";
		if (url.indexOf(prefix) !== 0) return url;
		return url.substring(prefix.length).match(/^(blob|raw)\//)
			? "https://raw.githubusercontent.com" + repo + "/" + url.substring(prefix.length).replace(/^(blob|raw)\//, "")
			: url;
	}

	/* DOMParser documents are inert, so nothing loads before sanitizing. */
	var doc = new DOMParser().parseFromString(html, "text/html");
	$(doc.body).find("a[href]").each(function() {
		if (keepFragments && $(this).attr("href").charAt(0) === "#") return;
		$(this).attr("href", resolve($(this).attr("href")));
	});
	$(doc.body).find("img[src]").each(function() {
		$(this).attr("src", toRaw($(this).attr("src")));
	});
	return doc.body.innerHTML;
}

/**
 * Final pass over DOMPurify output: enforce caIsPublicHttpUrlJs on every link
 * and image, and add target / rel / referrer hardening. Failed links are
 * unwrapped so their text survives; failed images are removed.
 *
 * Works in a DOMParser document, which is inert. A div made by the live
 * document would start loading its images on innerHTML, before this check
 * could remove them.
 *
 * @param {string} clean DOMPurify output
 * @returns {HTMLElement} Inert body element holding the result
 */
function caCheckReadmeUrls(clean) {
	var body = new DOMParser().parseFromString(clean, "text/html").body;

	$(body).find("a").each(function() {
		var $a = $(this);
		var href = $a.attr("href") || "";
		if (href.charAt(0) === "#") return;
		if (caIsPublicHttpUrlJs(href)) {
			$a.attr("target", "_blank").attr("rel", "noopener noreferrer");
		} else if ($a.attr("id")) {
			/* A jump target for links elsewhere in the README. */
			$a.removeAttr("href");
		} else {
			$a.replaceWith($a.contents());
		}
	});
	$(body).find("img").each(function() {
		if (!caIsPublicHttpUrlJs($(this).attr("src") || "")) {
			$(this).remove();
			return;
		}
		/* Privacy: these auto-load, and the user's Unraid URL must not leak to
		   whatever host the maintainer chose. */
		$(this).attr("referrerpolicy", "no-referrer");
	});
	/* Video, audio and their posters. Nothing else that loads gets this far:
	   callers have DOMPurify drop SVG, styles, srcset and background. */
	$(body).find("[src],[poster]").not("img").each(function() {
		var $media = $(this);
		["src", "poster"].forEach(function(name) {
			if ($media.attr(name) && !caIsPublicHttpUrlJs($media.attr(name))) $media.removeAttr(name);
		});
	});
	return body;
}

/**
 * Convert any CSS color to [r, g, b].
 *
 * @param {string} color
 * @param {string} fallback Used when the color is empty or invalid
 * @returns {number[]}
 */
function caColorToRgb(color, fallback) {
	var canvas = document.createElement("canvas").getContext("2d", { willReadFrequently: true });
	canvas.fillStyle = fallback;
	canvas.fillStyle = color;
	canvas.fillRect(0, 0, 1, 1);
	return Array.prototype.slice.call(canvas.getImageData(0, 0, 1, 1).data, 0, 3);
}

/**
 * Whether the active Unraid theme is dark, judged by the sidebar / popup background.
 *
 * @returns {boolean}
 */
function caIsDarkTheme() {
	var rgb = caColorToRgb(window.getComputedStyle(document.body).getPropertyValue("--mild-background-color").trim(), "#ffffff");
	return rgb[0] * 0.299 + rgb[1] * 0.587 + rgb[2] * 0.114 < 128;
}

/**
 * Render a README for the popup's sandboxed iframe, keeping its HTML: pictures,
 * layout and video. Scripts, event handlers, forms, styles, inline SVG, image
 * maps and nested frames are removed.
 *
 * ONLY for the iframe. The result keeps class and data attributes, which in the
 * CA page itself would trigger CA's delegated click handlers. Anything rendered
 * into the page goes through caSanitizeReadme instead.
 *
 * @param {string} rawMarkdown Raw README text
 * @param {string} sourceUrl   Where it came from; resolves relative URLs
 * @returns {HTMLElement|null} Inert body element, or null when there is nothing to show
 */
function caCleanReadmeForFrame(rawMarkdown, sourceUrl) {
	if (typeof rawMarkdown !== "string" || rawMarkdown.trim() === "") return null;
	if (typeof window.marked !== "function" || !window.DOMPurify || window.DOMPurify.isSupported !== true) {
		console.error("Community Applications: required Markdown renderer or DOMPurify sanitizer is unavailable or unsupported.");
		return null;
	}
	var rendered;
	try {
		rendered = window.marked(rawMarkdown, { gfm: true, breaks: false });
	} catch (e) {
		console.error("Community Applications: Markdown rendering failed.", e);
		return null;
	}

	var dark = caIsDarkTheme();
	var doc = new DOMParser().parseFromString(rendered, "text/html");
	/* Light / dark variants: pick the one for the Unraid theme. Left in place,
	   the browser would follow the operating system's setting instead. */
	$(doc.body).find("picture").each(function() {
		var $img = $(this).find("img").first();
		$(this).find("source[srcset]").each(function() {
			var scheme = ($(this).attr("media") || "").match(/prefers-color-scheme:\s*(dark|light)/i);
			if (!scheme || (scheme[1].toLowerCase() === "dark") !== dark) return;
			$img.attr("src", $(this).attr("srcset").trim().split(/\s+/)[0].replace(/,$/, ""));
			return false;
		});
		$(this).replaceWith($img);
	});
	/* Task lists: form controls are not allowed through. */
	$(doc.body).find("input[type=checkbox]").each(function() {
		$(this).replaceWith(doc.createTextNode(this.hasAttribute("checked") ? "\u2611 " : "\u2610 "));
	});

	var clean = window.DOMPurify.sanitize(caResolveReadmeUrls(doc.body.innerHTML, sourceUrl, true), {
		USE_PROFILES: { html: true },
		FORBID_TAGS: ["style", "map", "area", "form", "input", "button", "select", "textarea", "option", "optgroup", "datalist", "fieldset", "dialog"],
		FORBID_ATTR: ["style", "srcset", "background", "autoplay"],
		/* Keeps ids such as "links" that clash with document properties. They
		   only matter to scripts, and the frame has none. */
		SANITIZE_DOM: false
	});

	var body = caCheckReadmeUrls(clean);
	/* A github.com page about a picture is not the picture itself. */
	$(body).find("img").each(function() {
		$(this).attr("src", caGithubImageUrl($(this).attr("src")) || $(this).attr("src"));
	});
	return body.textContent.trim() || $(body).find("img,video").length ? body : null;
}

/**
 * Build the standalone HTML page shown in the README popup's sandboxed iframe.
 *
 * The frame has an opaque origin, so even markup that got past
 * caCleanReadmeForFrame could not reach CA's click handlers, cookies or CSRF token. The
 * page's own CSP also covers redirects: https pictures and video only. Its one
 * script is ours, which the CSP recognizes by a random nonce; any script in the
 * README would lack it and not run.
 *
 * @param {string} rawMarkdown Raw README text
 * @param {string} sourceUrl   Where it came from; resolves relative URLs
 * @param {{text:string,background:string,link:string,code:string,fontSize:string}} theme
 * @param {string} nonce       Random code that marks the page's own script and its messages
 * @returns {string} Complete HTML document, or "" when it cannot be rendered
 */
function caBuildReadmePage(rawMarkdown, sourceUrl, theme, nonce) {
	var body = caCleanReadmeForFrame(rawMarkdown, sourceUrl);
	if (!body) return "";
	/* The CSP below only allows https media; most hosts serve both. */
	$(body).find("[src]").each(function() {
		$(this).attr("src", $(this).attr("src").replace(/^http:/i, "https:"));
	});
	/* A bare "#section" resolves against the CA page's URL in a srcdoc frame and
	   would navigate away from the README. Name the frame's own document. */
	$(body).find("a[href^='#']").each(function() {
		$(this).attr("href", "about:srcdoc" + $(this).attr("href"));
	});

	/* Clicks and keys in a frame never reach the CA page, so pass on the two it
	   needs: link clicks, for the External Link warning, and ESC. */
	var script = "function link(e){" +
		"var a=e.target.closest('a[href]');" +
		"if(!a||a.href.indexOf('about:srcdoc#')===0)return;" +
		"e.preventDefault();" +
		"if(e.button<2)parent.postMessage({caReadme:'" + nonce + "',link:a.href},'*')}" +
		"addEventListener('click',link);addEventListener('auxclick',link);" +
		"addEventListener('keydown',function(e){if(e.key==='Escape')parent.postMessage({caReadme:'" + nonce + "',escape:true},'*')})";

	var border = "1px solid color-mix(in srgb, " + theme.text + " 20%, " + theme.background + ")";
	return "<!DOCTYPE html><html><head><meta charset='utf-8'>" +
		"<meta http-equiv='Content-Security-Policy' content=\"default-src 'none'; img-src https:; media-src https:; style-src 'unsafe-inline'; script-src 'nonce-" + nonce + "'; base-uri 'none'; form-action 'none'\">" +
		"<meta name='referrer' content='no-referrer'>" +
		"<style>" +
		":root{color-scheme:" + (caIsDarkTheme() ? "dark" : "light") + "}" +
		"body{margin:0;padding:0 1em 1em 0;background:" + theme.background + ";color:" + theme.text + ";font:" + theme.fontSize + "/1.6 clear-sans,sans-serif;overflow-wrap:anywhere}" +
		"a{color:" + theme.link + ";text-decoration:none}a:hover{text-decoration:underline}" +
		"img,video{max-width:100%;vertical-align:middle}img:not([height]){height:auto}" +
		"pre,code,kbd{font-family:monospace;background:" + theme.code + ";border-radius:.3em}" +
		"code,kbd{padding:.1em .3em}pre{padding:1em;overflow-x:auto;line-height:1.45;border:" + border + "}pre code{padding:0}" +
		"table{border-collapse:collapse;max-width:100%}th,td{border:" + border + ";padding:.4em .8em}" +
		"blockquote{margin:1em 0;padding:0 1em;border-left:.25em solid " + theme.link + "}" +
		"hr{border:0;border-top:" + border + "}summary{cursor:pointer}" +
		"</style><script nonce='" + nonce + "'>" + script + "</script></head><body>" + body.innerHTML + "</body></html>";
}

/**
 * Show a README in the popup, inside a sandboxed iframe.
 *
 * allow-same-origin must never be added: without it the frame is cross-site to
 * the server, so nothing in it carries the login cookie or can read the CA page.
 * allow-scripts is for the page's own script only, see caBuildReadmePage. The
 * frame cannot open tabs itself; this page does that after the usual warning.
 *
 * @param {jQuery} $section    The popup's .ReadmeSection
 * @param {string} rawMarkdown Raw README text
 * @param {string} sourceUrl   Where it came from
 * @returns {boolean} False when there was nothing to show
 */
function caShowReadmeFrame($section, rawMarkdown, sourceUrl) {
	function css(color, fallback) { return "rgb(" + caColorToRgb(color, fallback).join(",") + ")"; }

	var nonce = Array.prototype.map.call(window.crypto.getRandomValues(new Uint8Array(16)), function(byte) {
		return ("0" + byte.toString(16)).slice(-2);
	}).join("");
	var style = window.getComputedStyle($section.closest(".caReadmeView")[0] || $section[0]);
	var page = caBuildReadmePage(rawMarkdown, sourceUrl, {
		text: css(style.color, "#000000"),
		background: css(style.backgroundColor, "#ffffff"),
		link: css(style.getPropertyValue("--link-text-color").trim(), "#486dba"),
		code: css(style.getPropertyValue("--background-color").trim(), "#f2f2f2"),
		fontSize: window.getComputedStyle($section[0]).fontSize
	}, nonce);
	if (page === "") return false;

	var $frame = $("<iframe class='caReadmeFrame'></iframe>")
		.attr("sandbox", "allow-scripts")
		.attr("referrerpolicy", "no-referrer")
		.attr("title", tr("ReadMe"))
		.attr("srcdoc", page);
	/* Clicked on the README's behalf, so the External Link warning of the webGUI
	   or CA handles it. It has to stay in place until that warning is answered. */
	var $link = $("<a target='_blank' rel='noopener noreferrer' style='display:none'></a>");
	$section.find(".ca_readme_body").empty().append($frame, $link);

	$(window).off("message.caReadmeFrame").on("message.caReadmeFrame", function(e) {
		var message = e.originalEvent.data;
		/* The nonce proves it is our script, not another page loaded in the frame. */
		if (!message || message.caReadme !== nonce || e.originalEvent.source !== $frame[0].contentWindow || $(".showSweetAlert").length) return;
		if (message.escape === true) {
			$.magnificPopup.close();
		} else if (typeof message.link === "string" && caIsPublicHttpUrlJs(message.link)) {
			$link.attr("href", message.link)[0].click();
		}
	});
	return true;
}

/**
 * Return an image URL if GitHub itself serves the file, otherwise "".
 *
 * Address checks only see the first URL, not where it redirects. So sidebar
 * pictures are limited to hosts where the author cannot create a redirect. That
 * excludes github.io, which redirects to custom domains, and github.com in
 * general, where some pages redirect to other sites.
 *
 * @param {string} url
 * @returns {string}
 */
function caGithubImageUrl(url) {
	var u;
	try { u = new URL(url); } catch (e) { return ""; }
	if (u.protocol !== "https:" || u.port || u.username || u.password) return "";
	if (/^[a-z0-9-]+\.githubusercontent\.com$/.test(u.hostname)) return u.href;
	if (u.hostname !== "github.com" && u.hostname !== "www.github.com") return "";
	/* Pictures dropped into a GitHub editor, new and old address. */
	if (/^\/(user-attachments\/assets|[^\/]+\/[^\/]+\/assets\/[0-9]+)\/[0-9a-f-]+$/i.test(u.pathname)) return "https://github.com" + u.pathname;
	/* Repository files: go straight to the raw file, as github.com does. */
	var file = u.pathname.match(/^\/([^\/]+\/[^\/]+)\/(?:blob|raw)\/(.+)$/);
	return file ? "https://raw.githubusercontent.com/" + file[1] + "/" + file[2] : "";
}

/**
 * Client-side replacement for PHP's caDownloadAndRenderReadme sanitizer.
 *
 * Three-pass pipeline — each layer is independently sufficient against most
 * attacks; the chain exists so a bypass in one stage doesn't reach the user:
 *
 *   1. stripTags() — same regex-based tag remover the rest of CA uses. Wipes
 *      every `<...>` construct before markdown sees it, so script/iframe/on*
 *      attrs / javascript:-URL embeds in raw HTML never exist post-strip.
 *      Markdown syntax can't *produce* those constructs, so what comes out of
 *      step 2 is structurally safe.
 *   2. marked() — render markdown to HTML. Loaded as dockerMan's markdown.js.
 *   3. DOMPurify.sanitize() — final defense-in-depth pass via libraries.js's
 *      bundled DOMPurify (Cure53). Catches anything an exotic markdown corner
 *      case might've smuggled through.
 *
 * Then a DOM post-walk enforces caIsPublicHttpUrlJs on every `<a href>` and
 * `<img src>` — DOMPurify's URL filtering blocks `javascript:`/`data:`/etc.
 * but doesn't know about LAN / RFC1918 / loopback IPs, and we don't want a
 * README link or auto-loading image pointing at the user's router admin.
 *
 * @param {string} rawMarkdown Raw README.md text from the source URL
 * @param {string} [sourceUrl] Where it came from; enables relative URL rewriting
 * @returns {string} Sanitized HTML ready to drop into the sidebar
 */
function caSanitizeReadme(rawMarkdown, sourceUrl) {
	if (typeof rawMarkdown !== "string" || rawMarkdown === "") return "";
	if (typeof window.marked !== "function" || !window.DOMPurify || typeof window.DOMPurify.sanitize !== "function" || window.DOMPurify.isSupported !== true) {
		console.error("Community Applications: required Markdown renderer or DOMPurify sanitizer is unavailable or unsupported.");
		return "";
	}

	/* Strip-tags via the project's existing helper — wipes raw HTML before
	   markdown sees it. After this, what reaches marked() is pure markdown
	   text and can't carry script/iframe/on*= attributes through. */
	var stripped = stripTags(rawMarkdown);

	/* Compat shim for the old PHP Markdown() renderer (which we used to call
	   server-side). That library accepted ATX headings without the required
	   space — `###2023.04.15` rendered as an h3 — and a lot of existing .plg
	   CHANGES blocks rely on it. marked is strict CommonMark / GFM and would
	   show the leading `###` as literal text. Insert the missing space so
	   those headings render the way maintainers expected. Multi-line flag is
	   essential — the regex must anchor at every line start, not just BOF.

	   The `(?!#)` is load-bearing: without it, `(#{1,6})` backtracks on input
	   like `## 2023.04.15` (a valid h2 — already has a space) to match just
	   the first `#` and pair it with the second `#` as the `\S` group, then
	   replaces `##` with `# #`, breaking a valid heading into `# # 2023…`
	   which marked renders as h1 with `#` content. The lookahead forces the
	   run of `#`s to be exact so backtracking can't fire. */
	stripped = stripped.replace(/^(#{1,6})(?!#)(\S)/gm, "$1 $2");

	var rendered;
	try {
		rendered = window.marked(stripped, { gfm: true, breaks: false });
	} catch (e) {
		console.error("Community Applications: Markdown rendering failed.", e);
		return "";
	}

	if (sourceUrl) rendered = caResolveReadmeUrls(rendered, sourceUrl);

	return caSanitizeRenderedHtml(rendered);
}

/**
 * Last stage of caSanitizeReadme, also for text that is already HTML, such as
 * the release notes in a GitHub feed.
 *
 * @param {string} rendered Untrusted HTML
 * @returns {string} Sanitized HTML ready to drop into the sidebar
 */
function caSanitizeRenderedHtml(rendered) {
	if (!window.DOMPurify || typeof window.DOMPurify.sanitize !== "function" || window.DOMPurify.isSupported !== true) return "";

	/* Task lists, as in the popup: a stripped checkbox would be a text box. */
	rendered = rendered.replace(/<input\b[^>]*type="checkbox"[^>]*>/g, function(box) {
		return /\schecked/.test(box) ? "\u2611 " : "\u2610 ";
	});

	/* DOMPurify pass with its baseline html profile. ALLOWED_URI_REGEXP locks
	   schemes to http(s) — drops javascript:/data:/vbscript:/mailto:/etc.
	   before our post-walk even runs. The DOMPurify result is parseable HTML
	   (it builds a DOM internally), so we can walk it with the browser's own
	   parser for the public-IP enforcement below. */
	var clean = window.DOMPurify.sanitize(rendered, {
		USE_PROFILES: { html: true },
		/* This goes into the CA page itself. Release notes arrive as HTML, so a
		   style sheet or form in them would otherwise act on the whole page. */
		FORBID_TAGS: ["style", "picture", "map", "area", "form", "input", "button", "select", "textarea", "option", "optgroup", "datalist", "fieldset", "dialog"],
		/* CA's click handlers are delegated by class and read data attributes,
		   so nothing here may carry either, or an id that clashes with CA's.
		   srcset and background load pictures that skip the checks below. */
		FORBID_ATTR: ["class", "id", "name", "style", "srcset", "background", "autoplay", "popover"],
		ALLOW_DATA_ATTR: false,
		ALLOWED_URI_REGEXP: /^https?:\/\//i
	});

	var body = caCheckReadmeUrls(clean);
	$(body).find("img").each(function() {
		var src = caGithubImageUrl($(this).attr("src"));
		/* The class tells the page's image error handler to remove it on failure. */
		if (src) $(this).attr("src", src).addClass("caReadmeImage");
		else $(this).remove();
	});
	/* Video and audio load by themselves too, so the same hosts only. */
	$(body).find("[src]:not(img),[poster]").each(function() {
		var $media = $(this);
		["src", "poster"].forEach(function(name) {
			if (!$media.attr(name)) return;
			var url = caGithubImageUrl($media.attr(name));
			if (url) $media.attr(name, url);
			else $media.removeAttr(name);
		});
	});
	$(body).find("video,audio").each(function() {
		/* DOMPurify drops controls="controls", as it only allows web addresses as values. */
		if ($(this).attr("src") || $(this).find("source[src]").length) $(this).attr("controls", "");
		else $(this).remove();
	});
	/* Links and paragraphs that only held a removed picture, such as badges. */
	$(body).find("a,p").each(function() {
		if (!this.textContent.trim() && !$(this).find("img,video,audio").length) $(this).remove();
	});
	return body.innerHTML;
}

/**
 * Scroll the sidebar up to the top of a section, if that is out of view or
 * behind the fixed header.
 *
 * @param {jQuery} $box
 */
function caScrollToSectionTop($box) {
	var sidenav = $box.closest('.sidenav')[0];
	if (!sidenav) return;
	var hidden = caSidebarVisibleTop(sidenav) + 10 - $box[0].getBoundingClientRect().top;
	if (hidden > 0) sidenav.scrollTop -= hidden;
}

/**
 * Where the visible part of the sidebar starts, below its fixed header.
 *
 * @param {HTMLElement} sidenav
 * @returns {number} Pixels from the top of the window
 */
function caSidebarVisibleTop(sidenav) {
	var top = sidenav.getBoundingClientRect().top;
	var header = $('.popupCloseArea:visible')[0];
	return header ? Math.max(top, header.getBoundingClientRect().bottom) : top;
}

/**
 * Make the links from one part of a sidebar README to another scroll there.
 * caResolveReadmeUrls has pointed them at the README's page on GitHub, and the
 * headings have no ids, so match them by the names GitHub gives headings.
 * A link to something that is not in the sidebar becomes plain text.
 *
 * @param {jQuery} $section  The .ReadmeSection, with its README in place
 * @param {string} sourceUrl Where the README came from
 */
function caLinkReadmeHeadings($section, sourceUrl) {
	var page = $(caResolveReadmeUrls("<a href='#'></a>", sourceUrl)).attr("href");
	var $body = $section.find(".ca_readme_body");
	var headings = Object.create(null);
	$body.find("h1,h2,h3,h4,h5,h6").each(function() {
		var name = $(this).text().toLowerCase().replace(/[^\p{L}\p{M}\p{N}\p{Pc} -]/gu, "").replace(/ /g, "-");
		var unique = name;
		for (var i = 1; headings[unique]; i++) unique = name + "-" + i;
		headings[unique] = this;
	});
	$body.find("a[href]").each(function() {
		var $link = $(this);
		var href = $link.attr("href");
		if (href.indexOf(page) !== 0) return;
		var name = href.substring(page.length);
		try { name = decodeURIComponent(name); } catch (e) { /* Not encoded, use it as it is. */ }
		name = name.toLowerCase();
		/* GitHub's name starts with a dash when a picture comes before the text.
		   A picture written in HTML is not in the sidebar, nor is its dash. */
		var heading = headings[name] || headings[name.replace(/^-+/, "")];
		if (!heading) {
			$link.replaceWith($link.contents());
			return;
		}
		$link.removeAttr("href target rel").on("click", function() { caScrollToReadmeHeading($section, heading); });
	});
}

/**
 * Scroll the sidebar to a heading of its README, opening the README first when
 * it is collapsed.
 *
 * @param {jQuery} $section      The .ReadmeSection
 * @param {HTMLElement} heading
 */
function caScrollToReadmeHeading($section, heading) {
	var $content = $section.children(".caReadmoreContent");
	if ($content.hasClass("readmore-js-collapsed")) $section.children(".readmore-js-toggle").first().trigger("click");
	/* Before Unraid 7.2 the section opens with an animation. */
	$content.promise().done(function() {
		var sidenav = $section.closest(".sidenav")[0];
		if (!sidenav) return;
		/* The row with Show Less stays in view above the README. */
		var row = $section.children(".popupSectionHeader").outerHeight() || 0;
		sidenav.scrollTop += heading.getBoundingClientRect().top - caSidebarVisibleTop(sidenav) - row - 10;
	});
}

/**
 * Switch a plugin's change log to the commits of its repository, or back.
 * They are only downloaded the first time the button is used.
 *
 * @param {jQuery} $button The .caCommitsButton
 */
function caToggleCommits($button) {
	var $box = $button.closest(".popup_readmore");
	var $content = $box.children(".caReadmoreContent");
	var $list = $content.children(".caCommitList");
	var showing = !$box.hasClass("caShowCommits");

	function show() {
		caInitSidebarReadmore($box);
		caScrollToSectionTop($box);
	}
	$box.toggleClass("caShowCommits", showing);
	$button.text(showing ? tr("Change Log") : tr("Commits"));
	$box.find("> .popupSectionHeader > .popupSectionTitle").text(showing ? tr("Commits") : tr("Change Log"));
	/* Without a change log there is nothing to switch back to. */
	if (showing && !$content.children().not(".caCommitList").length) $button.hide();
	if ($list.length) {
		show();
		return;
	}

	$list = $("<div class='caCommitList'></div>").text(tr("Loading commits...")).appendTo($content);
	show();
	function link(url, text) {
		if (!caIsPublicHttpUrlJs(url)) return $("<span></span>").text(text);
		return $("<a target='_blank' rel='noopener noreferrer'></a>").attr("href", url).text(text);
	}
	function failed() {
		$list.text(tr("Commits can't be loaded"));
	}
	$.post(execURL, {
		action: "caFetchPluginCommits",
		url: $button.attr("data-plugin-url"),
		noSpinner: true,
		tabId: (typeof data !== "undefined" && data.tabId) ? data.tabId : ""
	})
	.done(function(result) {
		if (!result || !result.ok || !$.isArray(result.commits)) {
			failed();
			return;
		}
		$list.empty().append($("<div class='changelogMessage'></div>").text(tr("Latest commits from") + " ").append(link(result.url, result.source)));
		$.each(result.commits, function(i, commit) {
			var sha = (/\/commit\/([0-9a-f]{7})/.exec(commit.url) || ["", ""])[1];
			var $commit = $("<div class='caCommit'></div>").append(link(commit.url, commit.title));
			$("<div class='caCommitInfo'></div>").text([commit.author, commit.date, sha].filter(Boolean).join(" - ")).appendTo($commit);
			if (commit.body) $("<div class='caCommitBody'></div>").text(commit.body).appendTo($commit);
			$list.append($commit);
		});
		/* The sidebar may have moved on, or the change log may be back. */
		if ($list.closest("html").length && $box.hasClass("caShowCommits")) caInitSidebarReadmore($box);
	})
	.fail(failed);
}

/* Sort controls */

/**
 * Hide sort controls (flows such as startup views where the user should not change sort).
 */
function disableSort() {
	hideSortIcons();
}

/**
 * Hide the sort-by control row (`#sortIconArea`).
 */
function hideSortIcons() {
	$("#sortIconArea").hide();
}

/**
 * Show the sort-by control row (`#sortIconArea`).
 */
function showSortIcons() {
	$("#sortIconArea").show();
}

/**
 * Map the active sort to its indicator glyph class + label, for the icon shown
 * inside the Sort button. Returns {cls, title} for name asc/desc, downloads, or
 * date added; null when nothing concrete is selected (eg. a home "Show More"
 * view tags every sort icon `startupMore`).
 *
 * @returns {{cls:string,title:string}|null}
 */
function caSortIndicatorClass() {
	var $active = $(".sortIcons.enabledIcon").not(".startupMore").first();
	if (!$active.length) return null;
	return { cls: caSortGlyphClass($active.attr("data-sortBy"), $active.attr("data-sortDir")), title: $.trim($active.text()) };
}

/**
 * Map a sortBy/sortDir pair to its indicator glyph class (shared by the Sort
 * button indicator and the dropdown rows): name asc/desc, downloads, date.
 *
 * @param {string} by  data-sortBy (Name / downloads / FirstSeen)
 * @param {string} dir data-sortDir (Up / Down)
 * @returns {string}
 */
function caSortGlyphClass(by, dir) {
	by  = (by  || "").toLowerCase();
	dir = (dir || "").toLowerCase();
	if (by === "previousmonthdownloads" || by === "downloads")
		return (dir === "down") ? "ca_sortInd_numDesc" : "ca_sortInd_numAsc";
	if (by === "firstseen") return "ca_sortInd_date";
	return (dir === "down") ? "ca_sortInd_nameDesc" : "ca_sortInd_nameAsc";
}

/**
 * Build context-menu descriptor objects for each `.sortIcons` row (checkmark + click triggers native sort icon).
 *
 * @returns {Array<object>} Items for `context.attach`
 */
function getSortOpts() {
	var sortOpts = [];
	$(".sortIcons").each(function() {
		var sortOption = this;
		var $sortOption = $(sortOption);
		var sortText = $.trim($sortOption.text());
		var isSelected = $sortOption.hasClass("enabledIcon") && !$sortOption.hasClass("startupMore");
		/* Lead each row with the same order glyph used on the Sort button, before
		   the description, so the menu reads the icons and the labels together. */
		var glyph = "<span class='caSortIndIcon caSortMenuIcon " + caSortGlyphClass($sortOption.attr("data-sortBy"), $sortOption.attr("data-sortDir")) + "'></span>";
		var label = isSelected ? "<span class='ca_green'>" + sortText + "</span>" : sortText;
		sortOpts.push({
			icon: isSelected ? "ca_fa-checkmark" : " ",
			text: glyph + label,
			action: function() {
				$(sortOption).trigger("click");
			}
		});
	});
	return sortOpts;
}


/* List state and selection */

/**
 * Reset pagination to the first page before category or list switches.
 */
function setPageOne() {
	data.currentpage = 1;
}

/**
 * Clear the persisted category title cookie (UI category line is driven elsewhere).
 */
function clearCategory() {
	// $(".category").html("&nbsp;");
	caSessRemove("ca_categoryText");
}

/**
 * Check every `.ca_multiselect` on Installed/Previous/Action views and sync {@link getSelectedApps}.
 */
function selectAllPrevious() {
	$(".ca_multiselect").prop("checked",true);
	getSelectedApps();
}

/**
 * Merge checkbox state into `data.selected` JSON (plugin, docker, language, deletePaths, uninstallDocker, uninstallPlugin, uninstallLanguage, uninstallNames) and return the parsed object.
 * The uninstall lists hold the Installed Apps, and the Action Centre apps that have no update. An app is only ever in the list its checkbox is for.
 * uninstallNames keeps the names to show, because the card of a selected app is not always on the page.
 *
 * @returns {object} Selected ids grouped by type
 */
function getSelectedApps() {
	if ( data.selected ) {
		try {
			var selected = JSON.parse(data.selected);
		} catch(e) {
			var selected = new Object();
			var deletePaths = new Array();
			var docker = new Array();
			var plugin = new Array();
			var language = new Array();
		}
		var deletePaths = selected.deletePaths;
		var docker = selected.docker;
		var plugin = selected.plugin;
		var language = selected.language;
	} else {
		var selected = new Object();
		var deletePaths = new Array();
		var docker = new Array();
		var plugin = new Array();
		var language = new Array();
	}
	var uninstall = {docker: selected.uninstallDocker || [], plugin: selected.uninstallPlugin || [], language: selected.uninstallLanguage || []};
	var uninstallNames = selected.uninstallNames || {};
	$(".ca_multiselect").each(function() {
		var name = $(this).attr("data-name");
		var type = $(this).attr("data-type");
		var forUninstall = $(this).attr("data-uninstall") === "true";
		if ( uninstall[type] ) {
			uninstall[type] = uninstall[type].filter(function(app) { return app !== name; });
		}
		if ( forUninstall && $(this).is(":checked") ) {
			uninstall[type].push(name);
			uninstallNames[type + ":" + name] = $(this).attr("data-humanName");
		}
		var lingo = $(this).attr("data-language");
		var deletechecked = $(this).attr("data-deletepath");
		if ( $(this).is(':checked') && ! forUninstall ) {
			deletePaths.push(deletechecked);
			switch ( type ) {
				case 'plugin':
					plugin.push(name);
					break;
				case 'docker':
					docker.push(name);
					break;
				case 'language':
					language.push(lingo);
					break;
			}
		} else {
			var index= deletePaths.indexOf(deletechecked);
			if ( index > -1 ) {
				deletePaths.splice(index,1);
			}
			var index = plugin.indexOf(name);
			if ( index > -1 ) {
				plugin.splice(index,1);
			}
			var index = docker.indexOf(name);
			if (index > -1 ) {
				docker.splice(index,1);
			}
			var index = language.indexOf(lingo);
			if (index > -1) {
				language.splice(index,1);
			}
		}
	});
	selected.uninstallDocker = uninstall.docker;
	selected.uninstallPlugin = uninstall.plugin;
	selected.uninstallLanguage = uninstall.language;
	selected.uninstallNames = uninstallNames;
	selected.docker = docker.uniqueArrayElements();
	selected.plugin = plugin.uniqueArrayElements();
	selected.language = language.uniqueArrayElements();
	selected.deletePaths = deletePaths.uniqueArrayElements();
	data.selected = JSON.stringify(selected);
	return selected;
}

/**
 * Tick the cards on the page that are selected, and no others.
 * Cards that were scrolled out of view come back as the server first drew them, with the ticks of that moment.
 */
function caSyncSelection() {
	var selected = {};
	try {
		selected = JSON.parse(data.selected || "{}");
	} catch(e) { /* Nothing is selected */ }
	var lists = {
		update: {docker: selected.docker, plugin: selected.plugin, language: selected.language},
		uninstall: {docker: selected.uninstallDocker, plugin: selected.uninstallPlugin, language: selected.uninstallLanguage}
	};
	$(".ca_multiselect").each(function() {
		var type = $(this).attr("data-type");
		var forUninstall = $(this).attr("data-uninstall") === "true";
		var id = $(this).attr(type === "language" && ! forUninstall ? "data-language" : "data-name");
		var list = lists[forUninstall ? "uninstall" : "update"][type] || [];
		/* Two saved templates in Previous Apps can have the same name, so go by the file. */
		var path = $(this).attr("data-deletepath");
		if ( path ) {
			id = path;
			list = selected.deletePaths || [];
		}
		$(this).prop("checked",list.indexOf(id) > -1);
	});
}

/**
 * The favourites that were ticked and unticked on the repository cards, and not saved yet.
 *
 * @returns {{add: string[], remove: string[]}} Repository names
 */
function caFavouriteChanges() {
	var changes = {add:[], remove:[]};
	$.each(data.favouriteChanges,function(repository,ticked) {
		if ( ticked !== ((data.favourites || []).indexOf(repository) > -1) ) changes[ticked ? "add" : "remove"].push(repository);
	});
	return changes;
}

/**
 * Show the favourites of now on the cards, the open sidebar and the button at the bottom.
 * Cards that were scrolled out of view come back as the server first drew them.
 */
function caSyncFavourites() {
	if ( data.favourites ) {
		$(".favouriteCardBackground").each(function() {
			$(this).toggle(data.favourites.indexOf($(this).attr("data-repository")) > -1);
		});
		$(".ca_favouriteCheck").each(function() {
			var repository = $(this).attr("data-repository");
			var changed = Object.prototype.hasOwnProperty.call(data.favouriteChanges,repository);
			$(this).prop("checked",changed ? data.favouriteChanges[repository] : data.favourites.indexOf(repository) > -1);
		});
	}
	caUpdateAllResults();
}

/**
 * Remember the favourites that the server has saved, and show them.
 *
 * @param {string[]} favourites Repository names
 */
function caSetFavourites(favourites) {
	data.favourites = favourites;
	/* A box that now matches the saved list is no longer a change. */
	$.each(data.favouriteChanges,function(repository,ticked) {
		if ( ticked === (favourites.indexOf(repository) > -1) ) delete data.favouriteChanges[repository];
	});
	/* A sidebar that was opened during a save can have the button of before. */
	$(".ca_favouriteRepo").each(function() {
		var favourite = favourites.indexOf($(this).attr("data-repository")) > -1;
		$(this).toggleClass("fav",favourite).toggleClass("nonfav",!favourite);
	});
	$(".favouriteRepo").toggleClass("caMenuEnabled",favourites.length > 0).toggleClass("caMenuDisabled",favourites.length === 0);
	caSyncFavourites();
}

/**
 * Save favourites that were added or removed. All others stay as they are.
 *
 * @param {{add: string[], remove: string[]}} change Repository names
 * @param {function} [done] Called with whether it was saved, before the page shows it
 * @param {boolean} [sort] Also sort the repositories on screen, which then have to be loaded again
 */
function caPostFavourites(change,done,sort) {
	var request = {action:"changeFavourites",add:change.add,remove:change.remove};
	if ( sort ) request.sort = true;
	post(request,function(result) {
		if ( done ) done(!!result.saved);
		if ( result.favourites ) caSetFavourites(result.favourites);
	});
}

/**
 * Give every card of the same installed app the tick of the card that was clicked.
 * A container with two saved templates has two cards, and both stand for that one container.
 *
 * @param {HTMLElement} box Checkbox that was clicked
 */
function caTickSameApp(box) {
	if ( $(box).attr("data-uninstall") !== "true" ) return;
	$(".ca_multiselect").each(function() {
		if ( $(this).attr("data-uninstall") === "true" && $(this).attr("data-type") === $(box).attr("data-type") && $(this).attr("data-name") === $(box).attr("data-name") )
			$(this).prop("checked",$(box).is(":checked"));
	});
}

/**
 * Take apps off the uninstall selection once their uninstall starts. The rest stays selected.
 *
 * @param {string} type "docker", "plugin" or "language"
 * @param {string[]} names Container names, plugin file names or language codes
 */
function caDropUninstallSelection(type,names) {
	var list = {docker:"uninstallDocker",plugin:"uninstallPlugin",language:"uninstallLanguage"}[type];
	var selected = getSelectedApps();
	selected[list] = selected[list].filter(function(app) {
		return names.indexOf(type === "plugin" ? app.basename() : app) === -1;
	});
	data.selected = JSON.stringify(selected);
	caSyncSelection();
	enableMultiInstall();
}

/**
 * Uncheck all `.ca_multiselect` rows and clear `data.selected`.
 */
function clearMultiInstall() {
	data.selected = "";
	$(".ca_multiselect").each(function() {
		$(this).prop("checked",false);
	});
	$(".multi_install,.multi_installClear").attr("disabled",true);
	enableMultiInstall();
}

/**
 * Number the view that is opened. An answer with an older number belongs to a
 * view that was left, and is ignored.
 * Not data.searchEpoch: changing that during a live search would never end it.
 *
 * @returns {number} The number of the new view
 */
function caNextListRequest() {
	data.listRequest = (data.listRequest || 0) + 1;
	return data.listRequest;
}

/**
 * Start a search with a real sort order. Without one, for example on a Home section,
 * the server is asked for the default order first. When another view or a newer search
 * was opened before that answer, the search is given up.
 *
 * @param {function} search Starts the search
 * @param {function} [left] Called when the search was given up for something newer that did not clear it
 * @returns {?object} The request for the sort order, or null when none was needed
 */
function caSearchWithSortOrder(search, left) {
	var sorted = false;
	$(".sortIcons").each(function() {
		if ($(this).hasClass("enabledIcon") && !$(this).hasClass("startupMore")) sorted = true;
	});
	if (sorted) {
		search();
		return null;
	}
	$(".sortIcons").removeClass("enabledIcon").removeClass("startupMore");
	var epoch = data.searchEpoch;
	/* A new number, so that a view or search that still waits for its own sort order is given up for this one.
	   A running search keeps its number. If it still runs at the answer, doSearch refuses this one. */
	var request = data.searchInProgress ? data.listRequest : caNextListRequest();
	return post({action:"defaultSortOrder"}, function() {
		$("#defaultSort").addClass("enabledIcon");
		if (data.searchEpoch !== epoch) return; // the search was left, or a newer one was started
		if (data.listRequest === request) search();
		else if (left) left();
	});
}

/**
 * Hide the multi-install chrome and drop any remembered selection, also of favourites.
 *
 * The multi-install row is only ever shown for the Installed Apps and
 * Previous Apps subs and Action Centre, so hiding it means we are leaving
 * that context. Selection is intentionally kept while moving between the
 * All/Docker/Plugins subs of one of them (that path shows the row again
 * without hiding it first), so clearing here only fires when the user
 * navigates to any other view.
 */
function hideMultiInstall() {
	caNextListRequest();
	$(".multi_installDiv").hide();
	clearMultiInstall();
	data.favouriteChanges = {};
	caSyncFavourites();
}


/* Menu and sidebar layout */

/**
 * Hide every `.subCategory` wrapper that doesn't contain `.selectedMenu`.
 * Wrappers with an active selection stay fully expanded — clicking another
 * parent never collapses the branch holding the current pick.
 *
 * @param {jQuery} [$keepOpen] Optional wrapper to leave visible regardless
 */
function caHideUnselectedSubs($keepOpen) {
	$(".subCategory").each(function() {
		var $sub = $(this);
		if ($keepOpen && $keepOpen.is && $keepOpen.is($sub)) return;
		if ($sub.find(".selectedMenu").length) return;
		/* The Home sections submenu sits adjacent to the Home button, so its
		   active marker (.selectedMenu) lives on the preceding .startupButton,
		   not inside the sub — the .find() test above misses it. Keep it open
		   while Home is the active view; it collapses (with the same slide)
		   only once Home loses .selectedMenu. */
		if ($sub.hasClass("caHomeSectionsMenu") && $sub.prev(".startupButton").hasClass("selectedMenu")) return;
		if ($sub.is(":visible")) $sub.hide("fast");
	});
}

/* Back-compat alias for older call sites. */
function caCollapseUnselectedSubs($keepOpen) { caHideUnselectedSubs($keepOpen); }

function caNormalizeSubs($keepOpen) { caHideUnselectedSubs($keepOpen); }

/**
 * Collapse mobile menu when the close control is in the expanded state.
 */
function closeMenu() {
	if ( ! $(".closeMenuButton").hasClass("menuShowing") ) {
		return;
	}
	$(".menuAdjust,.mobileMenu").addClass("menuHidden").removeClass("menuShowing");
	caFitBanner();
}

/**
 * Toggle a single sidebar menu item between enabled/disabled state by adding/
 * removing caMenuEnabled and caMenuDisabled. caMenuDisabled is what the
 * .sectionMenu click handler checks to swallow clicks on empty submenus.
 *
 * @param {string} category Value of the menu item's `data-category` attribute
 * @param {boolean} enabled True to enable, false to grey out and swallow clicks
 */
function caToggleMenuItem(category, enabled) {
	var $item = $(".caMenuItem[data-category='" + category + "']");
	if ( ! $item.length) return;
	if (enabled) {
		$item.removeClass("caMenuDisabled").addClass("caMenuEnabled");
	} else {
		$item.removeClass("caMenuEnabled").addClass("caMenuDisabled");
	}
}

/**
 * Detach the per-app action + support button strip from the freshly-rendered
 * sidebar content and append it into the fixed-bottom .popupActionsAreaInner
 * container. Server keeps emitting the strip inline with the popup body (so
 * it ships with the right per-app actions for the template); this just
 * relocates it after each render so the buttons stay glued to the bottom
 * edge of the viewport while the user scrolls the popup content above.
 * The app's or repository's name moves the same way into the fixed top bar
 * (.popupCloseAreaButtons), to the left of CLOSE.
 */
function caRelocatePopupActions() {
	$(".popupActionsAreaInner .popupStickyActions").remove();   // clear any stragglers
	var $strip = $("#sidenavContent .popupStickyActions").first();
	if ($strip.length) $strip.detach().appendTo(".popupActionsAreaInner");
	$(".popupCloseAreaButtons .popupHeaderName").remove();
	var $name = $("#sidenavContent .popupHeaderName").first();
	/* Long names are cut off with an ellipsis; the tooltip has all of it. */
	if ($name.length) $name.detach().attr("title", $name.text()).prependTo(".popupCloseAreaButtons");
	caSyncSidenavBottomPadding();
}

/**
 * Measure the rendered .popupActionsArea height and stamp it into the
 * --ca-sidenav-bottom CSS variable so #sidenavContent's bottom padding always
 * clears the action bar — even when buttons wrap to multiple rows on narrow
 * sidebars. CSS keeps a 9rem fallback for the pre-measure paint. We re-run on
 * every relocation and on resize (caRelocatePopupActions itself is also bound
 * to viewport changes elsewhere).
 */
function caSyncSidenavBottomPadding() {
	caSyncSidenavTop();
	var $bar = $(".popupActionsArea").first();
	if (!$bar.length || !$bar.is(":visible")) {
		document.documentElement.style.removeProperty("--ca-sidenav-bottom");
		return;
	}
	/* outerHeight(true) includes margin so any future spacing change on the
	   action bar carries straight into the padding. Add a 1rem breathing gap
	   below the last row so content doesn't kiss the buttons. */
	var h = $bar.outerHeight(true) + 16;
	document.documentElement.style.setProperty("--ca-sidenav-bottom", h + "px");
}

/**
 * Stamp how far the top bar reaches down over the scrolling part of the sidebar
 * into --ca-sidenav-top, so the Show More / Show Less rows stick just below it.
 */
function caSyncSidenavTop() {
	var $bar = $(".popupCloseArea:visible").first();
	var sidenav = $(".sidenav")[0];
	if (!$bar.length || !sidenav || $bar.css("position") !== "fixed") return;
	var covered = $bar[0].getBoundingClientRect().bottom - sidenav.getBoundingClientRect().top;
	document.documentElement.style.setProperty("--ca-sidenav-top", Math.max(0, covered) + "px");
}


/* Formatting and card measurements */

/**
 * Format a byte-rate (bytes/sec) into human-readable form for the summary
 * panel and disk/network chart axes. Picks B/s → KB/s → MB/s based on
 * magnitude.
 *
 * @param {number} bps Bytes per second
 * @returns {string}
 */
function caFmtRate(bps) {
	if (!isFinite(bps) || bps < 0) bps = 0;
	if (bps < 1024)        return bps.toFixed(0) + " B/s";
	if (bps < 1024 * 1024) return (bps / 1024).toFixed(1) + " KB/s";
	return (bps / 1048576).toFixed(2) + " MB/s";
}

/**
 * Format a memory value (in MB) into MB or GB depending on magnitude. Used
 * for both the memory chart's axis labels and the donut's center text.
 *
 * @param {number} mb Megabytes
 * @returns {string}
 */
function caFmtMB(mb) {
	if (!isFinite(mb) || mb < 0) mb = 0;
	if (mb < 1024) return mb.toFixed(0) + " MB";
	return (mb / 1024).toFixed(2) + " GB";
}

function caAlphaEntryFor(list, globalIndex) {
	if (!$.isArray(list) || !list.length) return null;
	var active = list[0];
	for (var k = 0; k < list.length; k++) {
		if (list[k].i <= globalIndex) active = list[k];
		else break;
	}
	return active;
}

/**
 * Count how many `.ca_holder` cards share the first row’s `offsetTop` (cards per row for float layout).
 *
 * @param {jQuery} $cards Card collection
 * @returns {number}
 */
function caVirtCardsPerRow($cards) {
	if (!$cards.length) return 0;
	var firstTop = $cards[0].offsetTop;
	for (var i = 1; i < $cards.length; i++) {
		if ($cards[i].offsetTop !== firstTop) return i;
	}
	return $cards.length;
}

/**
 * Vertical distance between the first card in row 0 and the first card in row 1.
 *
 * @param {jQuery} $cards Card collection
 * @param {number} perRow From {@link caVirtCardsPerRow}
 * @returns {number}
 */
function caVirtRowHeight($cards, perRow) {
	if (perRow < 1 || $cards.length <= perRow) return 0;
	return $cards[perRow].offsetTop - $cards[0].offsetTop;
}

/**
 * Single source of truth for "which global card row sits at the top of the
 * viewport", derived from the scrollbar fraction across the FULL scroll height
 * (spacers included). The display-count label AND the random-access jump both
 * read this, so the position the user sees and the page that gets fetched can
 * never disagree (a drift there lands you on blank cards). Also returns the
 * measured per-row / row-height so callers can map the row back to a pixel
 * scrollTop in the same layout. Null when the grid is not measurable.
 *
 * @param {HTMLElement} el Scroll container (.mainArea)
 * @param {jQuery} $cards Rendered .ca_holder cards
 * @param {number} total data.totalApps
 * @returns {{perRow:number,rowHeight:number,rowsVisible:number,totalRows:number,topRow:number}|null}
 */
function caVirtScrollRow(el, $cards, total) {
	if (!el || !$cards || !$cards.length) return null;
	var perRow = caVirtCardsPerRow($cards);
	if (perRow < 1) return null;
	var rowHeight = caVirtRowHeight($cards, perRow);
	if (rowHeight <= 0) {
		var rc = $cards[0].getBoundingClientRect();
		var rs = getComputedStyle($cards[0]);
		rowHeight = rc.height + (parseFloat(rs.marginTop) || 0) + (parseFloat(rs.marginBottom) || 0);
	}
	if (rowHeight <= 0) return null;
	var t = parseInt(total, 10) || 0;
	var rowsVisible = Math.max(1, Math.ceil(el.clientHeight / rowHeight));
	var totalRows = Math.ceil(t / perRow);
	var maxScroll = Math.max(1, el.scrollHeight - el.clientHeight);
	var frac = Math.max(0, Math.min(1, el.scrollTop / maxScroll));
	var topRow = Math.round(frac * Math.max(0, totalRows - rowsVisible));
	return { perRow: perRow, rowHeight: rowHeight, rowsVisible: rowsVisible, totalRows: totalRows, topRow: topRow };
}


/* Pending actions and dialogs */

/**
 * Close SweetAlert and spinner chrome and call {@link enableSearch}.
 *
 * @param {boolean} [force=false] When true, `swal.close` bypasses some guard paths (legacy)
 */
function myCloseAlert(force=false) {

	/* Display refreshes also call this with no dialog open. SweetAlert
	   restores its previous focus target on close, interrupting live search. */
	if ($(".sweet-alert:visible").length) swal.close();
	$("div.spinner, .sweet-alert").hide();
	enableSearch();
}

/**
 * Hide Action Centre rows for a plugin whose install is now underway (match full URL or basename).
 *
 * @param {string} pluginURL
 */
function hidePluginPending(pluginURL) {
	if ( pluginURL.includes("/") ) {
		$(".actionsButton").each(function() {
			if ( $(this).data("pluginurl") == pluginURL || $(this).data("pluginurl")+"&deprecated" == pluginURL ) {
				$(this).hide();
			}
		});
	} else {
		$(".actionsButton").each(function() {
			if ( $(this).data("pluginurl").basename() == pluginURL ) {
				$(this).hide();
			}
		});
	}
}

/**
 * Hide Action Centre rows for a language pack about to be installed/updated/removed.
 *
 * @param {string} language Pack id or filename (`lang-` prefix / `.xml` stripped)
 */
function hideLanguagePending(language) {
	language = language.replace("lang-","");
	language = language.replace(".xml","");
	if ( ! language )
		return;

	$(".actionsButton").each(function() {
		if ( $(this).data("languagepack") == language ) {
			$(this).hide();
		}
	});
}

/** Keep at most twelve Home cards per row; spacers preserve the full scroll range. */
function caInitHomeScroll() {
	if (caInitHomeScroll.cleanup) caInitHomeScroll.cleanup();
	var $rows = $("#templates_content .ca_homeApps[data-home-section]");
	var active = true;
	var observer = typeof ResizeObserver !== "undefined" ? new ResizeObserver(function() {
		$rows.each(function() { update(this); });
	}) : null;
	function positionLoading(row, state) {
		var viewport = row.getBoundingClientRect();
		var left = viewport.left + row.clientLeft;
		var right = left + row.clientWidth;
		[state.before, state.after].forEach(function(spacer) {
			var rect = spacer.getBoundingClientRect();
			var visibleLeft = Math.max(left, rect.left);
			var visibleRight = Math.min(right, rect.right);
			var visibleWidth = Math.max(0, visibleRight - visibleLeft);
			/* Anchor in the visible blank area, even during an in-flight jump. */
			spacer.style.setProperty("--ca-loading-x", (visibleLeft + visibleWidth / 2 - rect.left) + "px");
			spacer.style.setProperty("--ca-loading-width", visibleWidth + "px");
		});
	}
	function measure(row, state) {
		var $card = $(row).children(".ca_holder").first();
		var width = $card.outerWidth(true);
		if (!(width > 0)) return false;
		state.width = width;
		/* Leave room for at most six complete cards, including their margins. */
		row.style.maxWidth = (width * 6) + "px";
		state.before.style.flex = "0 0 " + (state.start * width) + "px";
		state.after.style.flex = "0 0 " + (Math.max(0, state.total - state.start - state.count) * width) + "px";
		return true;
	}
	function range(row, state) {
		var first = Math.floor(Math.abs(row.scrollLeft) / state.width);
		var end = Math.min(state.total, Math.ceil((Math.abs(row.scrollLeft) + row.clientWidth) / state.width));
		return {first: first, end: end, start: Math.max(0, Math.min(state.total - 12, first - 3))};
	}
	function update(row) {
		var $row = $(row), state = $row.data("homeWindow");
		if (!active || !state || state.stale || !document.documentElement.contains(row) || !row.clientWidth) return;
		if (!measure(row, state)) return;
		positionLoading(row, state);
		if (state.loading) return;
		var view = range(row, state);
		if (view.first >= state.start + (state.start > 0 ? 1 : 0) &&
			view.end <= state.start + state.count - (state.start + state.count < state.total ? 1 : 0)) return;
		var start = view.start;
		state.loading = true;
		$row.attr("aria-busy", "true");
		var succeeded = false;
		postNoSpin({action: "home_section", section: $row.attr("data-home-section"),
			generation: $row.attr("data-home-generation"), offset: start, limit: 12}, function(result) {
			if (!active || !document.documentElement.contains(row)) return;
			if (result.stale) {
				state.stale = true;
				caHandleForeignFeedUpdate();
				return;
			}
			if (!result.display || result.offset <= start) return;
			succeeded = true;
			/* Installing or removing an app in another tab can change the length of the row. */
			state.total = result.total;
			/* A scrollbar jump during the request must not paint the old window. */
			var latest = range(row, state);
			if (latest.first < start || latest.end > result.offset) return;
			var scroll = row.scrollLeft;
			/* Remove first: neither the DOM nor an HTML cache grows past twelve. */
			$row.children(".ca_holder").remove();
			$(state.after).before(result.display);
			state.start = start;
			state.count = result.offset - start;
			measure(row, state);
			row.scrollLeft = scroll;
			$row.find(".betaPopupText,.upgradePopupText,.LTOfficialPopupText").fitText(true);
		}).always(function() {
			state.loading = false;
			$row.removeAttr("aria-busy");
			if (succeeded && active) setTimeout(function() { update(row); }, 0);
		});
	}
	$rows.each(function() {
		var row = this, $row = $(row);
		if (!$row.data("homeWindow")) {
			var before = document.createElement("div"), after = document.createElement("div");
			before.className = "ca_homeSpacer ca_homeSpacerBefore";
			after.className = "ca_homeSpacer ca_homeSpacerAfter";
			before.setAttribute("data-loading-label", tr("Loading") + "....");
			after.setAttribute("data-loading-label", tr("Loading") + "....");
			before.setAttribute("aria-hidden", "true");
			after.setAttribute("aria-hidden", "true");
			row.insertBefore(before, row.firstChild);
			row.appendChild(after);
			$row.data("homeWindow", {start: 0, count: $row.children(".ca_holder").length,
				total: Number($row.attr("data-home-total")), before: before, after: after});
		}
		$row.off("scroll.caHome").on("scroll.caHome", function() { update(row); });
		if (observer) observer.observe(row);
		update(row);
	});
	$(window).off("resize.caHome").on("resize.caHome", function() {
		$rows.each(function() { update(this); });
	});
	caInitHomeScroll.cleanup = function() {
		active = false;
		if (observer) observer.disconnect();
		$rows.off("scroll.caHome");
		$(window).off("resize.caHome");
	};
}

/**
 * Whole-number axis values that cover min to max in at most about `limit` even steps.
 *
 * @param {number} min
 * @param {number} max
 * @param {number} limit
 * @returns {number[]}
 */
function caChartTicks(min, max, limit) {
	function nice(value, round) {
		var power = Math.pow(10, Math.floor(Math.log10(value))), part = value / power;
		if (round) return (part < 1.5 ? 1 : part < 3 ? 2 : part < 7 ? 5 : 10) * power;
		return (part <= 1 ? 1 : part <= 2 ? 2 : part <= 5 ? 5 : 10) * power;
	}
	if (min === max) {
		max++;
		if (min > 0) min--;
	}
	var step = Math.max(1, Math.ceil(nice(nice(max - min) / (Math.max(2, limit) - 1), true)));
	var ticks = [];
	for (var i = Math.floor(min / step); i <= Math.ceil(max / step); i++) ticks.push(i * step);
	return ticks;
}

/**
 * Points along a smooth curve through the values, as x (in steps between values) and value.
 * The curve never goes above or below the values on either side of it.
 *
 * @param {number[]} values
 * @returns {Array<{x:number,value:number}>}
 */
function caChartCurve(values) {
	var last = values.length - 1, SAMPLES = 16;
	var slopes = values.map(function(value, i) {
		var before = value - values[i - 1], after = values[i + 1] - value;
		if (i === 0) return after;
		if (i === last) return before;
		return before * after <= 0 ? 0 : 2 * before * after / (before + after);
	});
	var points = [{x: 0, value: values[0]}];
	for (var i = 0; i < last; i++) {
		for (var s = 1; s <= SAMPLES; s++) {
			var t = s / SAMPLES, u = 1 - t;
			points.push({x: i + t, value: u*u*u * values[i] + 3*u*u*t * (values[i] + slopes[i] / 3)
				+ 3*u*t*t * (values[i + 1] - slopes[i + 1] / 3) + t*t*t * values[i + 1]});
		}
	}
	return points;
}

/**
 * Least squares line through the values. Returns a function from position to value.
 *
 * @param {number[]} values
 * @returns {function(number):number}
 */
function caChartTrend(values) {
	var middle = (values.length - 1) / 2, mean = values.reduce(function(a, b) { return a + b; }, 0) / values.length;
	var top = 0, bottom = 0;
	values.forEach(function(value, i) {
		top += (i - middle) * (value - mean);
		bottom += (i - middle) * (i - middle);
	});
	return function(i) { return mean + (bottom ? top / bottom : 0) * (i - middle); };
}

/**
 * Draw one of the sidebar's monthly charts. SmoothieChart draws the grid, line and fill. It has
 * no axis labels for months, point markers, dashed lines or centered title, so those are added here.
 * The chart is drawn again when the sidebar changes width.
 *
 * @param {string} selector Canvas to draw on. Nothing happens if it does not exist.
 * @param {{title:string,values:number[],labels:string[],unit?:string,trendline?:boolean}} options
 */
function caSidebarChart(selector, options) {
	var $canvas = $(selector);
	var values = $.map(options.values || [], Number), labels = options.labels || [];
	if (!$canvas.length || !values.length || typeof SmoothieChart !== "function") return;

	var LINE = "#FF8C2F", SCALE = 4, EDGE = 1;
	var canvas = $canvas[0], ctx = canvas.getContext("2d"), last = values.length - 1;
	var curve = caChartCurve(values), trend = caChartTrend(values);
	var $tip = $("<div class='caChartTip ca_hide'></div>").appendTo($canvas.parent().addClass("caChartBox"));
	var hover = -1, frame = 0, view;
	var format = function(value) { return value.toLocaleString() + (options.unit || ""); };

	/* Work out the sizes and prepare the SmoothieChart. */
	function layout() {
		var rem = parseFloat($("html").css("font-size")) || 10, density = Math.max(1, window.devicePixelRatio || 1);
		var width = $canvas.parent().width();
		if (!width) return false;
		var v = {width: width, height: Math.round(Math.max(width / 3, rem * 16)), density: density, rem: rem,
			text: cssVar("--tooltipster-content"), grid: cssVar("--chart-grid"), family: $canvas.css("font-family")};
		canvas.width = Math.round(width * density);
		canvas.height = Math.round(v.height * density);
		$canvas.css({width: width, height: v.height});

		v.top = rem * 4.3;
		v.bottom = v.height - rem * 2.8;
		v.ticks = caChartTicks(Math.min.apply(null, values), Math.max.apply(null, values), Math.min(11, Math.ceil(v.height / 50)));
		v.low = v.ticks[0];
		v.high = v.ticks[v.ticks.length - 1];

		ctx.font = (rem * 1.2) + "px " + v.family;
		var wide = function(texts) { return Math.max.apply(null, texts.map(function(text) { return ctx.measureText(text).width; })); };
		var labelWidth = wide(labels.concat(""));
		v.left = Math.ceil(Math.max(wide(v.ticks.map(format)) + rem * 1.5, labelWidth / 2));
		v.right = width - Math.ceil(labelWidth / 2) - 2;
		v.step = last ? (v.right - v.left) / last : 0;
		v.every = v.step ? Math.max(1, Math.ceil((labelWidth + rem * 0.6) / v.step)) : 1;
		v.x = function(i) { return last ? v.left + i * v.step : (v.left + v.right) / 2; };
		v.y = function(value) { return v.bottom - (value - v.low) / (v.high - v.low) * (v.bottom - v.top); };

		/* Smoothie moves every point to a whole pixel, which would put steps in the line.
		   Draw it larger and shrink it. Its time axis is used as plain pixels. */
		v.plot = document.createElement("canvas");
		v.plot.width = Math.round((v.right - v.left + EDGE * 2) * SCALE);
		v.plot.height = Math.round((v.bottom - v.top + EDGE * 2) * SCALE);
		var edgeValue = (v.high - v.low) / (v.bottom - v.top) * EDGE;
		v.series = new TimeSeries({resetBounds: false});
		v.smoothie = new SmoothieChart({
			millisPerPixel: 1, enableDpiScaling: false, scaleSmoothing: 1, interpolation: "linear", maxDataSetLength: Infinity,
			minValue: v.low - edgeValue, maxValue: v.high + edgeValue,
			grid: {fillStyle: "transparent", millisPerLine: 0, verticalSections: 0, borderVisible: false},
			labels: {disabled: true},
			horizontalLines: v.ticks.map(function(tick) { return {value: tick, color: v.grid, lineWidth: SCALE}; })
		});
		v.smoothie.canvas = v.plot;
		/* Two series, because Smoothie fills over its own line. It copies options, which
		   would break a gradient, so that one is set afterwards. */
		v.smoothie.addTimeSeries(v.series, {strokeStyle: "none"});
		v.smoothie.addTimeSeries(v.series, {lineWidth: 2.5 * SCALE, strokeStyle: LINE});
		var fill = v.plot.getContext("2d").createLinearGradient(0, 0, 0, v.plot.height);
		fill.addColorStop(0, "rgba(255,140,47,0.38)");
		fill.addColorStop(1, "rgba(255,140,47,0.02)");
		v.smoothie.seriesSet[0].options.fillStyle = fill;
		view = v;
		return true;
	}

	/* `grown` runs from 0 to 1 while the line rises from the bottom. */
	function plot(grown) {
		view.grown = grown;
		view.series.clear();
		curve.forEach(function(point) {
			view.series.append(point.x * view.step * SCALE, view.low + (point.value - view.low) * grown);
		});
		view.smoothie.lastChartTimestamp = -1; // or Smoothie skips a second draw at the same time
		view.smoothie.render(view.plot, view.plot.width - EDGE * SCALE);
	}

	function paint() {
		var v = view, size = v.rem * 1.2;
		ctx.setTransform(v.density, 0, 0, v.density, 0, 0);
		ctx.clearRect(0, 0, v.width, v.height);
		ctx.fillStyle = v.text;
		ctx.textBaseline = "middle";
		ctx.textAlign = "center";
		ctx.font = "bold " + (v.rem * 1.6) + "px " + v.family;
		ctx.fillText(options.title, v.width / 2, v.rem * 2.1);
		ctx.font = size + "px " + v.family;
		labels.forEach(function(label, i) {
			if ((last - i) % v.every === 0) ctx.fillText(label, v.x(i), v.bottom + v.rem + size / 2);
		});
		ctx.textAlign = "right";
		v.ticks.forEach(function(tick) { ctx.fillText(format(tick), v.left - v.rem, v.y(tick)); });

		ctx.imageSmoothingQuality = "high";
		ctx.drawImage(v.plot, v.left - EDGE, v.top - EDGE, v.right - v.left + EDGE * 2, v.bottom - v.top + EDGE * 2);

		if (options.trendline && last) {
			ctx.save();
			ctx.beginPath();
			ctx.rect(v.left, v.top, v.right - v.left, v.bottom - v.top);
			ctx.clip();
			ctx.beginPath();
			ctx.setLineDash([5, 5]);
			ctx.lineWidth = 1.5;
			ctx.globalAlpha = 0.55;
			ctx.strokeStyle = v.text;
			ctx.moveTo(v.x(0), v.y(trend(0)));
			ctx.lineTo(v.x(last), v.y(trend(last)));
			ctx.stroke();
			ctx.restore();
		}
		if (hover >= 0) {
			ctx.save();
			ctx.globalAlpha = 0.35;
			ctx.lineWidth = 1;
			ctx.strokeStyle = v.text;
			ctx.beginPath();
			ctx.moveTo(v.x(hover), v.top);
			ctx.lineTo(v.x(hover), v.bottom);
			ctx.stroke();
			ctx.restore();
		}
		values.forEach(function(value, i) {
			ctx.beginPath();
			ctx.arc(v.x(i), v.y(v.low + (value - v.low) * v.grown), i === hover ? 5 : 3.5, 0, Math.PI * 2);
			ctx.save();
			if (i !== hover) ctx.globalCompositeOperation = "destination-out"; // an open ring shows the page behind it
			ctx.fillStyle = LINE;
			ctx.fill();
			ctx.restore();
			ctx.lineWidth = 2;
			ctx.strokeStyle = LINE;
			ctx.stroke();
		});
	}

	function leave() {
		hover = -1;
		$tip.addClass("ca_hide");
	}

	$canvas.off(".caChart").on("mousemove.caChart", function(event) {
		if (!view) return;
		var i = view.step ? Math.max(0, Math.min(last, Math.round((event.offsetX - view.left) / view.step))) : 0;
		if (i === hover) return;
		hover = i;
		$tip.empty().append($("<b>").text(labels[i] || ""), $("<div>").text(format(values[i]))).removeClass("ca_hide");
		var width = $tip.outerWidth(), height = $tip.outerHeight(), x = view.x(i) + 12;
		if (x + width > view.width) x = Math.max(0, view.x(i) - width - 12);
		$tip.css({left: x, top: Math.max(0, Math.min(view.height - height, view.y(values[i]) - height / 2))});
		paint();
	}).on("mouseleave.caChart", function() {
		leave();
		if (view) paint();
	});

	/* The sidebar gets narrower with the viewport, so follow the width of the box around the chart.
	   Zooming can change only the pixel density, which the observer does not notice. */
	function follow() {
		var density = Math.max(1, window.devicePixelRatio || 1);
		if (view && view.density === density && Math.abs($canvas.parent().width() - view.width) < 1) return;
		cancelAnimationFrame(frame);
		leave();
		if (!layout()) return;
		plot(1);
		paint();
	}
	if (typeof ResizeObserver === "function") new ResizeObserver(follow).observe($canvas.parent()[0]);
	var resize = "resize.caChart" + selector.replace(/\W/g, "");
	$(window).off(resize).on(resize, follow);

	if (!layout()) return;
	var started = performance.now();
	(function grow(now) {
		var part = Math.min(1, Math.max(0, (now - started) / 700));
		plot(1 - Math.pow(1 - part, 4));
		paint();
		if (part < 1) frame = requestAnimationFrame(grow);
	})(started);
}
