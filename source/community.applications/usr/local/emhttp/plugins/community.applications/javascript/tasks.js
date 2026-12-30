/*
 * Community Applications
 * Copyright 2020-2026, Lime Technology
 * Copyright 2015-2026, Andrew Zawadzki
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * The tasks this tab started, on Unraid 7.4 and newer.
 *
 * Unraid runs one task of each type at a time and queues the rest. The window of a task can be
 * minimized, so several tasks of CA can exist at once and each needs its own record:
 *   id         Unraid's id, null until the task is created
 *   from       the id of the task before this one in the same batch, which stands in until this one has its own
 *   after      when that task was created, by the clock of the server
 *   sent       Unraid can have been asked to create it
 *   type, cmd, title, plg, func   what was started, and the callback for its end
 *   apps       every app it involves, including those of the next task of the same batch
 *   next       a second task follows this one, for example the plugins after the containers
 *   batch      install or update list that the next step needs
 *   auto       its window closes itself
 *   view       what was on screen when it started, see caTaskView()
 *   minimized  it ended without its window
 *   inWindow   it ended in its window
 *   restored   it is from before a reload, or copied from another tab, see caRestoreTasks()
 *
 * Older versions have no task system. Nothing in here runs there.
 */
var caTasks = [];
var caTasksRestored = false;
const CA_TASKS_KEY = "ca_tasks";
/* Every task this tab started, also when its record is gone. */
var caOwnTasks = {};
/* Tells tabs whose tasks are whose. Older browsers do without. */
var caTaskChannel = null;
/* Still waiting for the other tabs to say which of the restored tasks are theirs. */
var caTasksAsking = false;
var caTaskTab = String(Math.random());
/* A task was started, but its window is not open yet. */
var caTaskStarting = false;
/* Goes along with a task when plugins follow it, so that other tabs and browsers know about them. */
const CA_TASK_NEXT = "caNext:";

/* These callbacks do more than refresh the page, so they always run. They get the record of the task. */
const caTaskSteps = ["installMultiPlugins","verifyMultiInstall","multiUpdatePlugins","multiUninstallPlugins"];

function caHasTaskSystem() {
	return typeof taskById === "function" && typeof foregroundTask === "function";
}

function caTaskRecord(id) {
	return caTasks.filter(function(task) { return id && task.id == id; })[0] || null;
}

/** What tabs call a task. Between two tasks of a batch it has no id of its own. */
function caTaskKey(task) {
	return task.id || task.from;
}

function caTaskIsActive(task) {
	return task.status == "queued" || task.status == "running" || task.status == "aborting";
}

/** Keep the records over a reload, and follow what depends on them. */
function caTasksChanged() {
	if ( ! caTasksRestored ) caRestoreTasks();
	if ( caTasks.length ) {
		caSessSet(CA_TASKS_KEY,JSON.stringify(caTasks));
	} else {
		caSessRemove(CA_TASKS_KEY);
	}
	/* The list of Unraid is only shown when it is the way back to a task of CA. */
	$("body").toggleClass("caTasksMinimized",caTasks.some(function(task) { return task.id && task.id != foregroundTaskId; }));
	/* The page starts the next task of a batch. This listener slows down the back button, so it only exists when it is needed. */
	$(window).off("beforeunload.caTasks");
	if ( caTasks.some(function(task) { return task.next || (task.from && ! task.id); }) ) {
		$(window).on("beforeunload.caTasks",function(event) {
			event.preventDefault();
			return "";
		});
	}
}

function caEndTask(task) {
	if ( ! task ) return;
	caTasks = caTasks.filter(function(other) { return other !== task; });
	caTasksChanged();
}

/* Which apps a task involves */

/**
 * The containers, plugins and language packs in the command of a task, started by CA or by any other page.
 *
 * @param {string} type Task type of Unraid
 * @param {string} cmd Task command
 * @returns {string[]} Keys such as docker:plex, plugin:foo.plg and language:fr_FR
 */
function caTaskApps(type,cmd) {
	/* The Plugins page puts quotes around its arguments. */
	var words = $.trim(String(cmd).replace(/['"]/g,"")).split(/\s+/);
	var list = "";
	if ( type == "docker" ) {
		if ( words[0] == "update_container" ) {
			list = words[1] || "";
		} else if ( words[0] == "uninstallDocker.php" ) {
			if ( words[words.length-1] == "nchan" ) words.pop();
			list = words.slice(1).join("*");
		}
		return list.split("*").filter(Boolean).map(function(name) {
			try { name = decodeURIComponent(name); } catch (e) { /* not encoded */ }
			return "docker:"+name;
		});
	}
	if ( type != "plugins" ) return [];
	if ( words[0] == "downloadPlugin" ) words.shift();
	if ( ! /^(plugin|multiplugin|language)$/.test(words[0]) || ! /^(install|update|remove)$/.test(words[1]) ) return [];
	return (words[2] || "").split("*").map(function(app) {
		return app.replace(/[?#].*$/,"").split("/").pop();
	}).filter(Boolean).map(function(name) {
		return /\.plg$/i.test(name) ? "plugin:"+name : "language:"+name.replace(/^lang-/,"").replace(/\.xml$/i,"");
	});
}

/** The name of an app as people know it. */
function caTaskAppName(app) {
	return app.replace(/^[a-z]+:/,"").replace(/\.plg$/i,"");
}

/**
 * The title of a task, with the names of its apps.
 *
 * @param {string} action Installing, Updating or Uninstalling
 * @param {string} type Task type of Unraid
 * @param {string} cmd Task command
 * @param {string} plain Title before Unraid 7.4, which also shows it as HTML
 */
function caTaskTitle(action,type,cmd,plain) {
	var apps = caHasTaskSystem() ? caTaskApps(type,cmd) : [];
	return apps.length ? sprintf(tr(action+": %s"),caJoinNames(apps.map(caTaskAppName))) : plain;
}

/** Ten names, and how many more there are. */
function caJoinNames(names) {
	return names.slice(0,10).join(", ")+(names.length > 10 ? " "+sprintf(tr("(and %s more)"),names.length-10) : "");
}

/**
 * Whether another tab or browser started this task from CA. A task of another page of Unraid does not count.
 *
 * @param {object} task Task of Unraid
 */
function caFromOtherTab(task) {
	if ( caOwnTasks[task.id] || ! task.func || /^(ca_)?refresh$/.test(task.func) ) return false;
	return typeof window[task.func] === "function";
}

/**
 * The title of a task of Unraid, and whether it is from another tab.
 *
 * @param {object} task Task of Unraid
 * @param {boolean} [narrow=false] Say so first, for a place that cuts off long titles
 */
function caTaskLabel(task,narrow=false) {
	if ( ! caFromOtherTab(task) ) return task.title;
	return narrow ? tr("Another tab")+": "+task.title : task.title+" ("+tr("another tab")+")";
}

/**
 * Find a task that already involves one of these apps.
 *
 * @param {string[]} apps Keys from caTaskApps
 * @param {object[]} tasks Task list of Unraid
 * @param {object} [self] Record to leave out
 * @returns {?object} The app and the title of the task it is in
 */
function caFindTaskConflict(apps,tasks,self) {
	var found = null;
	function look(others,title) {
		var app = found ? null : apps.filter(function(name) { return others.indexOf(name) !== -1; })[0];
		if ( app ) found = {app:app,title:title};
	}
	tasks.filter(caTaskIsActive).forEach(function(task) {
		var plg = String(task.plg || "");
		/* The plugins that follow do not have a task yet. */
		var next = plg.indexOf(CA_TASK_NEXT) === 0 ? caTaskApps("plugins",plg.slice(CA_TASK_NEXT.length)) : [];
		look(caTaskApps(task.type,task.cmd).concat(next),caTaskLabel(task));
	});
	/* Between two tasks of a batch, only its record knows what follows. */
	caTasks.forEach(function(task) {
		if ( task !== self ) look(task.apps,task.title);
	});
	return found;
}

/**
 * Ask the server what is running and queued, then say whether these apps are free.
 * Without the task system, or without an answer, they are.
 *
 * @param {string[]} apps Keys from caTaskApps
 * @param {object} [self] Record to leave out
 * @param {Function} allowed Called when nothing else involves them
 * @param {Function} denied Called with the conflict and the task list it was found in
 */
function caCheckTaskConflict(apps,self,allowed,denied) {
	if ( ! caHasTaskSystem() ) {
		allowed();
		return;
	}
	function check(tasks) {
		if ( ! Array.isArray(tasks) ) tasks = taskList;
		var conflict = caFindTaskConflict(apps,tasks,self);
		if ( conflict ) denied(conflict,tasks);
		else allowed();
	}
	$.getJSON(TASK_ENDPOINT,{action:"list"}).done(check).fail(function() {
		/* Leaving the page also ends the request. The next task of a batch must not be sent then, see caResumeTasks(). */
		if ( self && self.from ) setTimeout(check,1000);
		else check();
	});
}

/** Tell the user that an app is busy. */
function caShowTaskConflict(conflict,callback) {
	swal({
		title: tr("Already in progress"),
		text: sprintf(tr("%s is already part of another task:"),caTaskAppName(conflict.app))+"\n"+conflict.title+"\n\n"+tr("Wait until it has finished and try again."),
		type: "warning",
		html: false,
		showConfirmButton: true
	},callback);
}

/* Starting a task */

/**
 * Start a task when none of its apps is busy.
 *
 * @param {string} type plugins or docker
 * @param {object} [options] `task` continues that record, `next` is the plugin command that follows, `batch` is for the next step
 */
function caStartTask(type,cmd,title,plg,func,start,button,options) {
	options = options || {};
	var task = options.task || {minimized: false};
	var quiet = !! options.task && task.minimized;
	$.extend(task,{
		id: null, type: type, cmd: cmd, title: title, plg: plg || "", func: func || "",
		apps: caTaskApps(type,cmd).concat(caTaskApps("plugins",options.next || "")),
		next: !! options.next,
		sent: false,
		batch: options.batch || null,
		auto: quiet || $("body").hasClass("ca_done_override"),
		inWindow: false
	});
	if ( caTasks.indexOf(task) === -1 ) caTasks.push(task);
	/* A reload goes on from here, see caResumeTasks(). */
	if ( task.from ) caTasksChanged();
	/* The callback gets plg from the record, so Unraid can keep what follows in its place. */
	var sent = options.next ? CA_TASK_NEXT+options.next : task.plg;

	caCheckTaskConflict(task.apps,task,function() {
		/* Saved before the request, so that a reload never starts it twice. */
		task.sent = true;
		if ( task.from ) caTasksChanged();
		if ( ! quiet ) {
			(type == "docker" ? openDocker : openPlugin)(cmd,title,sent,func,start,button);
			return;
		}
		/* The same request as Unraid makes, but without opening a window. */
		$.post(TASK_ENDPOINT,{
			action: "create", type: type, cmd: encodeURIComponent(cmd), title: encodeURIComponent(title),
			plg: sent, func: func || "", start: start || 0, button: button || 0
		},null,"json");
	},function(conflict,tasks) {
		/* The window of another task can have opened by now. It only closes itself when it is one that does. */
		var other = caTaskRecord(foregroundTaskId);
		if ( ! quiet ) {
			caTaskStarting = false;
			if ( ! other || ! other.auto ) restoreSweetAlertConfirm();
		}
		if ( quiet || foregroundTaskId ) {
			caToast(title,sprintf(tr("Not started. %s is already part of another task."),caTaskAppName(conflict.app)),true,false);
			caTaskCanceled(task,tasks);
			return;
		}
		/* The dialog can stay open for long. The refused task must not count as busy, or start after a reload. */
		caEndTask(task);
		caClearPendingPlugins(task,tasks);
		caShowTaskConflict(conflict,function() { caTaskCanceled(task); });
	});
}

/** The command in a request that creates a task. Unraid encodes it twice. */
function caCreatedCommand(requestData) {
	try {
		return decodeURIComponent(new URLSearchParams(requestData).get("cmd") || "");
	} catch (e) {
		return "";
	}
}

/** Every request to create a task ends here, with the id or without one. */
function caTaskCreated(requestData,id) {
	var cmd = caCreatedCommand(requestData);
	var task = caTasks.filter(function(other) { return ! other.id && other.cmd == cmd; })[0];
	if ( ! task || ! task.minimized ) caTaskStarting = false;
	if ( ! task ) {
		/* The banner updates CA itself. Without a record there is no way back to its window. */
		if ( id ) $(".sweet-alert .nchan-close").remove();
		return;
	}
	if ( ! id ) {
		var failed = function() {
			if ( task.minimized ) caToast(task.title,tr("The task could not be started."),true,false);
			caTaskCanceled(task);
		};
		/* Leaving the page also ends the request, and the record is needed on return. This does not run then. */
		if ( task.from ) setTimeout(failed,1000);
		else failed();
		return;
	}
	task.id = id;
	caOwnTasks[id] = true;
	if ( typeof trayRender === "function" ) trayRender();
	if ( ! task.minimized ) task.view = caTaskView();
	caTasksChanged();
}

/* While a task runs */

/**
 * What is on screen, to tell whether the user went somewhere else since a task started.
 * Text in the search box and checked apps count too, because a refresh could clear them.
 */
function caTaskView() {
	return JSON.stringify([
		$(".selectedMenu").map(function() { return [$(this).data("category"),$(this).data("des")].join("|"); }).get(),
		data.section || "", data.docker || "", data.committedSearchFilter || "", $("#searchBox").val() || "",
		data.selected || "", data.sidebarapppath || "", caSessGet("sidebarAppPath") || ""
	]);
}

/** Whether the window of a task is open or about to open. */
function caTaskWindowOpen() {
	return caHasTaskSystem() && ( !! foregroundTaskId || caTaskStarting || $("body").hasClass("ca_done_override") );
}

/** Whether the callback of a task may change the page. */
function caTaskMayRefresh(task) {
	if ( ! task ) return true;
	/* Its window just closed. The user can already have opened the window of another task, and there is only one dialog. */
	if ( ! task.minimized ) return ! foregroundTaskId && ! caTaskStarting;
	/* A sidebar that is not about an app, such as the settings. */
	if ( $(".sidenavShow").length && ! window.caSidebarIsApp ) return false;
	return task.view === caTaskView() && ! caTaskWindowOpen() && ! $(".sweet-alert:visible").length;
}

/**
 * Unraid 7.4 runs one task of each type at a time, but its window says In Progress even
 * while the task is still queued. Name the task it waits for, and offer to cancel.
 * Unraid puts its own status back when the task starts.
 */
function caShowTaskWait() {
	var id = foregroundTaskId;
	var task = id ? taskById(id) : null;
	$(".caTaskWait").remove();
	if ( ! task || task.status != "queued" ) return;
	var ahead = taskList.filter(function(other) {
		return other.type == task.type && other.id != id && (other.status == "running" || other.status == "aborting");
	})[0];
	var text = ahead ? sprintf(tr("Waiting for %s to finish"),'"'+caTaskLabel(ahead)+'"') : tr("Waiting to start");
	var cancel = $("<button type='button' class='caTaskWaitCancel'></button>").text(tr("Cancel")).on("click",function() {
		caCancelQueuedTask(id);
	});
	$("#pluginProgressTitle").html("<i class='fa fa-clock-o fa-fw'></i> "+tr("Waiting"));
	$("#swaltext").before($("<div class='caTaskWait'></div>").append(
		$("<div class='caTaskWaitText'></div>").text(text),
		cancel
	));
}

/**
 * The task can start just before the click, and Unraid would then stop it halfway.
 * So this has its own request, which only cancels a task that still waits.
 * The window closes when the task is gone from the list, see caTaskListChanged().
 */
function caCancelQueuedTask(id) {
	$(".caTaskWaitCancel").hide();
	$.post("/plugins/community.applications/include/cancel_task.php",{id:id},null,"json").done(function(result) {
		if ( ! result || ! result.canceled ) caShowTaskWait();
	}).fail(caShowTaskWait);
}

/** Unraid calls this after every update of its task list. */
function caTaskListChanged() {
	if ( ! caTasksRestored ) caRestoreTasks();
	var open = foregroundTaskId;
	if ( open && taskById(open) ) caShowTaskWait();

	var gone = open && ! taskById(open) ? [open] : [];
	caTasks.slice().forEach(function(task) {
		if ( ! task.id || task.id == open || (caTasksAsking && task.restored) ) return;
		var current = taskById(task.id);
		if ( ! current ) gone.push(task.id);
		else if ( task.inWindow ) return;
		else if ( ! caTaskIsActive(current) ) caMinimizedTaskEnded(task,current);
	});
	caTasksChanged();
	if ( ! gone.length ) return;

	/* The list can be older than a task that was just created, so ask the server. */
	$.getJSON(TASK_ENDPOINT,{action:"list"},function(tasks) {
		if ( ! Array.isArray(tasks) ) return;
		gone.forEach(function(id) {
			if ( tasks.some(function(task) { return task.id == id; }) ) return;
			var task = caTaskRecord(id);
			if ( foregroundTaskId == id ) {
				/* A canceled task just disappears, which would leave its window open with no button. */
				if ( ! $("#swaltext").length || ! $("#pluginProgressTitle").hasClass("nchan-running") ) return;
				restoreSweetAlertConfirm();
				minimizeForegroundTask();
				if ( ! task ) enableSearch();
			} else if ( task && task.restored && task.next ) {
				/* It was dismissed or canceled on another page, so nobody knows how it ended. */
				caToast(task.title,tr("The plugins that should follow were not started."),true);
			}
			if ( task ) caTaskCanceled(task);
		});
	});
}

/**
 * Records from before a reload. Their view is gone, so they only do what does not need it.
 * A duplicated tab starts with a copy of them, and both tabs would then go on with the same batch.
 * So ask the other tabs, and leave a task to the tab that already has it.
 */
function caRestoreTasks() {
	caTasksRestored = true;
	var saved = [];
	try { saved = JSON.parse(caSessGet(CA_TASKS_KEY)) || []; } catch (e) { /* no-op */ }
	saved.forEach(function(task) {
		if ( ! caTaskKey(task) || caTaskRecord(task.id) ) return;
		task.minimized = true;
		task.inWindow = false;
		task.view = null;
		task.restored = true;
		caOwnTasks[caTaskKey(task)] = true;
		/* A copy from before this task still knows it by the one before. */
		if ( task.from ) caOwnTasks[task.from] = true;
		caTasks.push(task);
	});
	var restored = caTasks.filter(function(task) { return task.restored; });
	var between = restored.filter(function(task) { return ! task.id; });
	caOpenTaskChannel();
	if ( ! restored.length ) return;
	if ( caTaskChannel ) {
		caTaskChannel.postMessage({ask: restored.map(caTaskKey), tab: caTaskTab});
		caTasksAsking = true;
	}
	setTimeout(function() {
		caTasksAsking = false;
		caTaskListChanged();
		caResumeTasks(between);
	},500);
}

/**
 * The page was reloaded between two tasks of a batch: the first one is over, and the next one had no id yet.
 * Go on where the page was left. A task that was already sent is only looked for, because nothing may run twice.
 */
function caResumeTasks(between) {
	/* Another tab can have it. */
	between = between.filter(function(task) { return caTasks.indexOf(task) !== -1; });
	if ( ! between.length ) return;
	$.getJSON(TASK_ENDPOINT,{action:"list"}).done(function(tasks) {
		between.forEach(function(task) {
			if ( task.next ) {
				caRunTaskCallback(task);
				return;
			}
			var created = tasks.filter(function(other) {
				return other.type == task.type && other.cmd == task.cmd && other.created >= task.after;
			})[0];
			if ( ! created && ! task.sent ) {
				caStartTask(task.type,task.cmd,task.title,task.plg,task.func,0,0,{task:task,batch:task.batch});
				return;
			}
			/* Without being sent from here it is of another tab, or this record is an old copy. */
			if ( ! created || ! task.sent ) {
				caToast(task.title,tr("The page was left before this was started, or while it ran. Check whether it is complete."),true);
				caTaskCanceled(task,tasks);
				return;
			}
			task.id = created.id;
			caOwnTasks[task.id] = true;
			caTaskListChanged();
		});
	}).fail(function() {
		setTimeout(function() { caResumeTasks(between); },3000);
	});
}

/** Listen to the other tabs, from the first time this is needed. */
function caOpenTaskChannel() {
	if ( caTaskChannel || typeof BroadcastChannel !== "function" ) return;
	caTaskChannel = new BroadcastChannel("ca_tasks");
	caTaskChannel.onmessage = function(event) {
		var message = event.data || {};
		if ( message.ask ) {
			/* A task that was already handled here is claimed too, or the copy would go on with its batch again.
			   When two tabs ask at the same time, the lowest number keeps the task. */
			var leave = caTasksAsking && caTaskTab > message.tab;
			var mine = message.ask.filter(function(id) {
				var task = caTasks.filter(function(other) { return caTaskKey(other) == id; })[0];
				return caOwnTasks[id] && ! (leave && task && task.restored);
			});
			if ( mine.length ) caTaskChannel.postMessage({mine: mine});
			if ( leave ) caLeaveTasks(message.ask);
		} else if ( message.mine ) {
			caLeaveTasks(message.mine);
		}
	};
}

/** Leave restored tasks to another tab. */
function caLeaveTasks(ids) {
	var before = caTasks.length;
	caTasks = caTasks.filter(function(task) {
		if ( ! task.restored || ids.indexOf(caTaskKey(task)) === -1 ) return true;
		delete caOwnTasks[caTaskKey(task)];
		return false;
	});
	if ( caTasks.length != before ) caTasksChanged();
}

/* The end of a task */

/** Run the callback of a task. It only gets to change the page when that is still what the user looks at. */
function caRunTaskCallback(task) {
	if ( caTaskSteps.indexOf(task.func) !== -1 ) {
		window[task.func](task.plg,task);
		return;
	}
	caFinishTask(task,function() {
		if ( typeof window[task.func] === "function" ) window[task.func](task.plg);
	});
}

/** The last step of a task or batch: refresh the page, or only the menu when the user went somewhere else. */
function caFinishTask(task,refresh) {
	caEndTask(task);
	if ( caTaskMayRefresh(task) ) refresh();
	else caRefreshCounts();
}

/** What can be updated without touching the page that is open. */
function caRefreshCounts() {
	enableSearch();
	caRefreshInstalledMenuStates(true);
	setupActionCentre();
}

/** The record goes on without the task. Only a batch that was not stopped has something left to do after a reload. */
function caTaskIsOver(task,current) {
	task.from = task.next && ! current.abort_requested ? task.id : null;
	task.after = current.created;
	task.id = null;
}

/** A task ended without its window: say so, clear it from the list of Unraid, and go on as if its window had closed. */
function caMinimizedTaskEnded(task,current) {
	var stopped = current.status == "error" && current.abort_requested;
	var names = caTaskApps(task.type,task.cmd).map(caTaskAppName);
	var text = names.length && task.title.indexOf(names[0]) === -1 ? caJoinNames(names) : "";
	/* The record can be about the next task of the batch by the time the log is saved. */
	var title = task.title;
	task.minimized = true;
	caSaveEndedTask(current.id,function(failed) {
		if ( stopped ) caToast(sprintf(tr("%s was stopped"),title),text,true);
		else if ( failed || current.status == "error" ) caToast(sprintf(tr("%s failed"),title),text,true);
		else if ( failed === null ) caToast(sprintf(tr("%s ended, but its log could not be checked"),title),text,true);
		else caToast(sprintf(tr("%s finished"),title),text);
	});
	caTaskIsOver(task,current);
	if ( stopped ) caTaskCanceled(task);
	else caRunTaskCallback(task);
}

/**
 * Save the log of a task, then clear the task from the list of Unraid. That deletes its log there.
 *
 * @param {Function} report Called with whether the log shows a failure, or null when nobody knows. Unraid calls a task done when only some of its apps failed.
 * @param {number} [tries=5] The log can still be incomplete, or the request can fail
 */
function caSaveEndedTask(id,report,tries=5) {
	function has(list) { return Array.isArray(list) && list.indexOf(id) !== -1; }
	function again() {
		if ( tries > 1 ) setTimeout(function() { caSaveEndedTask(id,report,tries-1); },1000);
		else report(null);
	}
	$.post("/plugins/community.applications/include/save_install_logs.php",{tasks: [id], result: 1},null,"json").done(function(result) {
		if ( result && has(result.saved) ) {
			report(has(result.failed));
			dismissTask(id);
		} else if ( result && has(result.pending) ) again();
		else report(null);
	}).fail(again);
}

/**
 * The plugins of a batch that does not go on are not pending any more.
 *
 * @param {object} task Record that has been removed
 * @param {object[]} tasks Task list of Unraid
 * @param {Function} [done] Called afterwards
 */
function caClearPendingPlugins(task,tasks,done) {
	/* Another task can be about the same plugin, which then stays marked. */
	var plugins = task.batch && task.batch.pluginCount > 1 ? task.batch.plugin.split("*").filter(function(plugin) {
		return plugin && ! caFindTaskConflict(caTaskApps("plugins","plugin install "+plugin),tasks);
	}) : [];
	task.batch = null;
	if ( plugins.length ) post({action:"clearMultiPluginPending",plugin:plugins.join("*"),noSpinner:true},done);
	else if ( done ) done();
}

/**
 * A task that was canceled, stopped or never started has no callback. Undo what was prepared for it.
 *
 * @param {object} task Record
 * @param {object[]} [tasks] Task list of Unraid, when there is a newer one than that of the page
 */
function caTaskCanceled(task,tasks) {
	caEndTask(task);
	enableSearch();
	function refresh() {
		if ( ! caTaskMayRefresh(task) ) {
			caRefreshCounts();
			return;
		}
		setupActionCentre();
		if ( caOnActionCentre() ) actionCentre();
		else refreshDisplay();
	}
	caClearPendingPlugins(task,tasks || taskList,refresh);
}

/**
 * A message in the corner that does not get in the way. An error stays until it is clicked or closed.
 *
 * @param {string} title First line
 * @param {string} [text] Second line
 * @param {boolean} [error=false]
 * @param {boolean} [logs=error] A click opens the Install Logs. Not for a task that never ran, because it has no log.
 */
function caToast(title,text,error=false,logs=error) {
	if ( ! $("#caToasts").length ) $("<div id='caToasts'></div>").appendTo("body");
	var toast = $("<div class='caToast'></div>").toggleClass("caToastError",error);
	var lines = $("<div class='caToastText'></div>").append($("<div class='caToastTitle'></div>").text(title),$("<div></div>").text(text || ""));
	toast.append($("<i class='fa fa-fw'></i>").addClass(error ? "fa-warning" : "fa-check"),lines);
	if ( logs && caHasInstallLogs ) {
		lines.append($("<div class='caToastHint'></div>").text(tr("Click to open the Install Logs")));
		toast.append($("<i class='fa fa-times fa-fw caToastClose'></i>").on("click",function(event) {
			event.stopPropagation();
			toast.remove();
		}));
	}
	toast.on("click",function() {
		if ( ! logs || caShowLogsOfToast() ) toast.remove();
	}).appendTo("#caToasts");
	if ( ! error ) setTimeout(function() { toast.fadeOut(400,function() { toast.remove(); }); },6000);
}

/**
 * Open the Install Logs. There is only one dialog, so a task window is minimized first.
 * A question that waits for an answer stays, and so does the message.
 *
 * @returns {boolean} Whether the logs open
 */
function caShowLogsOfToast() {
	var open = $(".sweet-alert:visible");
	if ( ! open.length ) {
		caShowInstallLogs();
		return true;
	}
	var close = open.find(".nchan-close");
	if ( ! close.length ) return false;
	close[0].click();
	/* Unraid cleans up the dialog after it has closed, and that would also strip the next one. It runs this list after that. */
	if ( typeof taskModalClosing !== "undefined" && taskModalClosing ) taskModalCloseQueue.push(caShowInstallLogs);
	else setTimeout(caShowInstallLogs,1000);
	return true;
}

/* Unraid defines these after the content of the page. */
$(function() {
	if ( ! caHasTaskSystem() ) return;
	$("body").addClass("caCanMinimize");
	caOpenTaskChannel();

	/* Two tabs can run a task with the same title. The list has the newest task first. */
	if ( typeof trayRender === "function" ) {
		var renderTray = trayRender;
		trayRender = function() {
			var result = renderTray.apply(this,arguments);
			$("#opTray .op-title").each(function(index) {
				var task = taskList[taskList.length-1-index];
				if ( task ) $(this).text(caTaskLabel(task,true));
			});
			return result;
		};
	}

	/* The way back to a minimized task. A new task opens before its id is known, so its record has none yet. */
	var openTaskWindow = foregroundTask;
	foregroundTask = function(id) {
		var task = caTaskRecord(id);
		var current = taskById(id);
		var replaced = foregroundTaskId != id ? caTaskRecord(foregroundTaskId) : null;
		if ( task || ! caTasks.some(function(other) { return ! other.id && ! other.minimized; }) ) {
			donePending = null;
			if ( task && task.auto && current && caTaskIsActive(current) ) overrideSweetAlertConfirm();
			else restoreSweetAlertConfirm();
		}
		var result = openTaskWindow.apply(this,arguments);
		if ( current && ! caTaskIsActive(current) ) $(".sweet-alert .nchan-close").remove();
		caShowTaskWait();
		caTasksChanged();
		/* The window of a task that is over never got to close, so go on as if it was minimized. */
		if ( replaced && replaced.inWindow ) {
			replaced.inWindow = false;
			caTaskListChanged();
		}
		return result;
	};

	/* Unraid calls this when a window of an ended task closes, and when a task ends without a window.
	   caTaskListChanged() does the second for the tasks of CA. */
	var runTaskCallback = fireTaskCallback;
	fireTaskCallback = function(current) {
		var task = current ? caTaskRecord(current.id) : null;
		if ( ! task ) {
			/* It can be opened once more before it is dismissed. Its callback already ran. */
			if ( current && caOwnTasks[current.id] ) return;
			return runTaskCallback.apply(this,arguments);
		}
		if ( ! task.inWindow ) return;
		caTaskIsOver(task,current);
		task.minimized = false;
		caTasksChanged();
		/* Stopping a task also stops what would follow it. A bulk uninstall does that itself, and explains it. */
		var stopped = task.next && current.abort_requested && task.func != "multiUninstallPlugins";
		setTimeout(function() { (stopped ? caTaskCanceled : caRunTaskCallback)(task); },250);
	};
});
