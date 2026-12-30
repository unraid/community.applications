/* The code of javascript/tasks.js for a test context, without the part that replaces functions of Unraid once
   the page is ready. A context without taskById() and foregroundTask() acts like Unraid before 7.4. */
const fs = require('node:fs');
const path = require('node:path');

const source = fs.readFileSync(path.join(__dirname,
	'../source/community.applications/usr/local/emhttp/plugins/community.applications/javascript/tasks.js'), 'utf8');
const ready = source.indexOf('/* Unraid defines these after');
if (ready < 0) throw new Error('The ready part of tasks.js was not found');

module.exports = { tasksSource: source.slice(0, ready), tasksReady: source.slice(ready) };
