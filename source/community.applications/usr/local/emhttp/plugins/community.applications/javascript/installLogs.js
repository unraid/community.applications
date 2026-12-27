// Copyright 2020-2026, Lime Technology; 2015-2026, Andrew Zawadzki.
// SPDX-License-Identifier: GPL-2.0-or-later

/*
 * The Install Logs popup. ca_captureInstallLogs.page loads this on the Apps page, and on any other
 * page of Unraid 7.4 and newer once there is a log. So it may only use what every page has:
 * jQuery, openChanges() and SweetAlert.
 * The header button and the Install Logs buttons in CA both open it. Its styles are in
 * installLogs.css.
 */

/**
 * Open the list of saved logs.
 *
 * @param {string} title Dialog title, already translated
 */
function caInstallLogsOpenPopup(title) {
	openChanges("showInstallLog", title, "", 1);
}

$(function() {
	// A click on a row opens its log.
	$("body").on("click", ".caInstallLogRow", function() {
		// Do not open the log at the end of selecting text.
		if (String(window.getSelection())) return;
		var dialog = $(this).closest(".caInstallLogDialog");
		var row = $(this);
		// Only the last click counts, and none after going back to the list.
		var opening = {};
		dialog.data("caInstallLogsOpening", opening);
		$.post("/plugins/community.applications/include/get_install_log.php", {taskId: String(row.data("task"))}, null, "json").always(function(result, status) {
			if (dialog.data("caInstallLogsOpening") !== opening) return;
			var output = dialog.find(".caInstallLogOutput");
			// Without an answer the first argument is the request.
			var html = status === "success" && result ? result.html : null;
			var heading = $("<div class='caInstallLogHeading'>").toggleClass("caInstallLogFailed", row.hasClass("caInstallLogFailed"));
			row.children().each(function() { heading.append($("<div>").addClass(this.className).html($(this).html())); });
			dialog.find(".caInstallLogHeading").remove();
			output.before(heading).html(html || "");
			if (!html) output.text(output.data(html === "" ? "empty" : "failed"));
			dialog.data("caInstallLogsListScroll", dialog.parent().scrollTop());
			dialog.find(".caInstallLogList").addClass("caInstallLogHidden");
			dialog.find(".caInstallLogView").removeClass("caInstallLogHidden");
			dialog.parent().scrollTop(0);
		});
	});
	// Done goes back to the list while a log is open, and closes the dialog from the list.
	// The dialog closes in its button's own click handler. Only a capturing listener runs
	// before that one, and jQuery cannot add those.
	document.addEventListener("click", function(e) {
		try {
			var button = $(e.target).closest(".sweet-alert button.confirm");
			var view = button.closest(".sweet-alert").find(".caInstallLogView").not(".caInstallLogHidden");
			if (!view.length) return;
			var dialog = view.closest(".caInstallLogDialog");
			dialog.removeData("caInstallLogsOpening");
			view.addClass("caInstallLogHidden").find(".caInstallLogOutput").empty();
			dialog.find(".caInstallLogList").removeClass("caInstallLogHidden");
			dialog.parent().scrollTop(dialog.data("caInstallLogsListScroll") || 0);
			e.preventDefault();
			e.stopImmediatePropagation();
		} catch (error) { /* no-op */ }
	}, true);
});
