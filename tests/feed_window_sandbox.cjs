/* Runs the real CA backend (include/exec.php) in a throwaway directory, one PHP
   process per request, so requests overlap the way they do under php-fpm.

   Only the appliance is faked: absolute paths point into the sandbox, the webGUI
   includes are stubs, and download_url() serves fixtures. The full feed does not
   finish downloading until the test opens the gate. Nothing touches the network. */
const {spawn} = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

const PLUGIN = 'usr/local/emhttp/plugins/community.applications';
const SOURCE = path.join(__dirname, '../source/community.applications', PLUGIN);
const TIMESTAMP = 1700000000;

const apps = [
	{Name: 'SampleDocker', Repository: 'example/sample:latest', Network: 'bridge', CategoryList: ['Tools-Utilities'],
		TemplateURL: 'https://example.com/sample.xml',
		full: {Config: [{'@attributes': {Name: 'Web Port', Target: '8080', Default: '18080', Mode: 'tcp', Type: 'Port', Display: 'always', Required: 'true', Mask: 'false', Description: ''}, value: '18080'}]}},
	{Name: 'SamplePlugin', Plugin: true, PluginURL: 'https://example.com/sample.plg', Repository: 'https://example.com/sample.plg',
		PluginAuthor: 'Example', pluginVersion: '2026.01.01', CategoryList: ['Plugins']},
	{Name: 'PreviousDocker', Repository: 'example/previous:latest', Network: 'bridge', CategoryList: ['Tools-Utilities']},
	{Name: 'PreviousPlugin', Plugin: true, PluginURL: 'https://example.com/previous.plg', Repository: 'https://example.com/previous.plg',
		PluginAuthor: 'Example', pluginVersion: '2026.01.01', CategoryList: ['Plugins']},
	/* Home only builds its rows when the feed holds more than 200 apps. */
	...Array.from({length: 220}, (_, i) => ({Name: `Filler${String(i).padStart(3, '0')}`, Repository: `example/filler${i}:latest`, Network: 'bridge', CategoryList: ['Backup']})),
];

function feed(full) {
	return JSON.stringify({
		apps: apps.length, last_updated_timestamp: TIMESTAMP, last_updated: 'fixture',
		categories: [{Cat: 'Backup:', Des: 'Backup'}, {Cat: 'Plugins:', Des: 'Plugins'}, {Cat: 'Tools:', Des: 'Tools', Sub: [{Cat: 'Tools:Utilities', Des: 'Utilities'}]}],
		repositories: {'Example Repository': {url: 'https://example.com', bio: 'Fixture repository'}},
		blacklisted: {}, deprecated: {},
		applist: apps.map(({full: extra, ...app}) => ({Repo: 'Example Repository', Overview: `${app.Name} overview`, FirstSeen: 1600000000, ...app, ...(full ? extra : {})})),
	});
}

const DOWNLOAD_STUB = `function download_url($url, $path = "", $timeout = 0, $userAgent = "") {
	$name = basename((string)parse_url($url, PHP_URL_PATH));
	if ($name === "applicationFeed.json") {
		touch("@ROOT@/gate/started");
		$deadline = microtime(true) + 120;
		while (!is_file("@ROOT@/gate/open")) {
			if (microtime(true) > $deadline) return false;
			usleep(10000);
			clearstatcache();
		}
	}
	if (strpos($url, "https://hub.docker.com/v2/search/") === 0) $name = "dockerhub.json";
	$body = is_file("@ROOT@/downloads/$name") ? file_get_contents("@ROOT@/downloads/$name") : false;
	if ($body !== false && $path) ca_file_put_contents($path, $body);
	return $body;
}`;

const STUBS = {
	'dynamix/include/Wrappers.php': `<?php
function parse_plugin_cfg($plugin, $sections = false, $scanner = INI_SCANNER_NORMAL) {
	$cfg = [];
	foreach (["@ROOT@/usr/local/emhttp/plugins/$plugin/default.cfg", "@ROOT@/boot/config/plugins/$plugin/$plugin.cfg"] as $file)
		if (is_file($file)) $cfg = array_replace($cfg, parse_ini_file($file, $sections, $scanner) ?: []);
	return $cfg;
}
function autov($path) { return $path; }
`,
	'dynamix/include/Translations.php': `<?php
$language = [];
if (!function_exists("_")) { function _($text, $options = -1) { return $text; } }
function parse_lang_file($file) { return []; }
`,
	'dynamix/include/publish.php': '<?php function publish(...$args) {} ',
	'dynamix.docker.manager/include/DockerClient.php': `<?php
class DockerClient { function getDockerContainers() { return []; } }
class DockerTemplates { function getAllInfo(...$args) { return []; } }
`,
	'dynamix.plugin.manager/include/PluginHelpers.php': `<?php
function plugin($method, $file = "") { $xml = @simplexml_load_file($file); return $xml && isset($xml[$method]) ? (string)$xml[$method] : false; }
`,
};

/* The webGUI supplies its own two-argument _(), so request() disables the gettext one. */
/* paths.php is loaded and checked first: exec.php runs rm -rf on these paths. */
const RUNNER = `<?php
$_SERVER['DOCUMENT_ROOT'] = "@ROOT@/usr/local/emhttp";
$_POST = json_decode(file_get_contents("php://stdin"), true);
require_once "@ROOT@/${PLUGIN}/include/paths.php";
foreach (["tempFiles", "templates-community", "haveTemplates", "gettingTemplates", "flashDrive", "dockerManTemplates", "pluginPending", "logging"] as $key)
	if (strpos(CA_PATHS[$key], "@ROOT@/") !== 0) { fwrite(STDERR, "Refusing to run: $key is outside the sandbox"); exit(3); }
require "@ROOT@/${PLUGIN}/include/exec.php";
`;

function createSandbox() {
	const root = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'ca-feed-window-')));
	const at = (...parts) => path.join(root, ...parts);
	const write = (file, text) => {
		fs.mkdirSync(path.dirname(at(file)), {recursive: true});
		fs.writeFileSync(at(file), text.replaceAll('@ROOT@', root));
	};

	for (const dir of ['include', 'skins/Narrow']) {
		for (const file of fs.readdirSync(path.join(SOURCE, dir))) {
			if (!file.endsWith('.php')) continue;
			let code = fs.readFileSync(path.join(SOURCE, dir, file), 'utf8')
				.replace(/(["'])\/(tmp|var|etc|boot|proc|usr\/local\/emhttp)(?=[\/"'])/g, `$1${root}/$2`);
			if (dir === 'include' && file === 'helpers.php') {
				const swap = (name, stub) => {
					const pattern = new RegExp(`^function ${name}\\([^]*?^}`, 'm');
					if (!pattern.test(code)) throw new Error(`Missing production function: ${name}`);
					code = code.replace(pattern, () => stub.replaceAll('@ROOT@', root));
				};
				swap('download_url', DOWNLOAD_STUB);
				swap('caFetchDockerImageConfig', 'function caFetchDockerImageConfig(string $repo, string $tag = "latest", string $arch = "", string &$resolvedTag = ""): ?array { return null; }');
				swap('getPortsInUse', 'function getPortsInUse() { return []; }');
			}
			write(`${PLUGIN}/${dir}/${file}`, code);
		}
	}
	write(`${PLUGIN}/default.cfg`, fs.readFileSync(path.join(SOURCE, 'default.cfg'), 'utf8'));
	for (const [file, code] of Object.entries(STUBS)) write(`usr/local/emhttp/plugins/${file}`, code);
	write('usr/local/emhttp/webGui/include/Markdown.php', '<?php function markdown($text) { return (string)$text; } ');
	write('request.php', RUNNER);

	for (const dir of ['usr/local/emhttp/languages/en_US', 'var/log/plugins', 'proc/1', 'gate', 'tmp/plugins']) fs.mkdirSync(at(dir), {recursive: true});
	write('etc/unraid-version', 'version="7.2.0"\n');
	write('var/run/dockerd.pid', '1');
	write('var/local/emhttp/var.ini', 'BIND_MGT="no"\nshareUser="e"\n');
	write('var/local/emhttp/disks.ini', '["disk1"]\nname="disk1"\nstatus="DISK_OK"\n');
	write('boot/config/docker.cfg', 'DOCKER_APP_CONFIG_PATH="/mnt/user/appdata/"\n');
	write('boot/config/plugins/community.applications/accepted', 'yes');
	write('boot/config/plugins/dockerMan/templates-user/my-PreviousDocker.xml',
		'<?xml version="1.0"?><Container version="2"><Name>PreviousDocker</Name><Repository>example/previous:latest</Repository><Network>bridge</Network></Container>');
	write('boot/config/plugins-removed/previous.plg', '<?xml version="1.0"?><PLUGIN name="previous" version="2026.01.01" pluginURL="https://example.com/previous.plg"></PLUGIN>');
	write('downloads/applicationFeed-lastUpdated.json', JSON.stringify({last_updated_timestamp: TIMESTAMP}));
	write('downloads/applicationFeed-small.json', feed(false));
	write('downloads/applicationFeed.json', feed(true));
	write('downloads/dockerhub.json', JSON.stringify({count: 1, results: [{repo_name: 'hubuser/hubapp', short_description: 'Hub app', star_count: 1}]}));

	const running = new Set();
	const closed = [];
	/** POST to exec.php. The promise carries .settled so a test can ask whether it is still waiting. */
	function request(options) {
		const child = spawn('php', ['-d', 'short_open_tag=1', '-d', 'disable_functions=_', '-d', 'log_errors=1', '-d', 'error_log=', '-d', 'error_reporting=E_ALL & ~E_DEPRECATED', at('request.php')], {cwd: root});
		running.add(child);
		let out = '', err = '';
		child.stdout.on('data', chunk => out += chunk);
		child.stderr.on('data', chunk => err += chunk);
		/* jQuery posts every value as a string. */
		child.stdin.end(JSON.stringify(Object.fromEntries(Object.entries(options).filter(([, v]) => v !== undefined).map(([k, v]) => [k, String(v)]))));
		const promise = new Promise((resolve, reject) => {
			child.on('error', reject);
			child.on('close', code => {
				running.delete(child);
				promise.settled = true;
				try { resolve(JSON.parse(out)); }
				catch { reject(new Error(`${options.action} returned no JSON (exit ${code}): ${(out + err).slice(0, 800)}`)); }
			});
		});
		closed.push(promise.catch(() => {}));
		promise.settled = false;
		return promise;
	}
	/** Wait for an event on disk. The limit only turns a hang into a failure. */
	async function until(condition, what) {
		const deadline = Date.now() + 30000;
		while (!condition()) {
			if (Date.now() > deadline) throw new Error(`Timed out waiting for ${what}`);
			await new Promise(resolve => setTimeout(resolve, 10));
		}
	}
	const has = file => fs.existsSync(at(file));
	return {
		root, at, request, until, has,
		read: file => fs.readFileSync(at(file), 'utf8'),
		fullFeedRequested: () => has('gate/started'),
		fullFeedReady: () => has('tmp/community.applications/tempFiles/templates_full.json'),
		openGate() { fs.writeFileSync(at('gate/open'), ''); },
		/** Hold the feed lock the way a force_update does. Resolves to a release function once it is held. */
		async holdFeedLock() {
			const child = spawn('php', ['-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "held"; fgets(STDIN);', at('tmp/ca_gettingTemplates.lock')]);
			running.add(child);
			closed.push(new Promise(resolve => child.on('close', () => { running.delete(child); resolve(); })));
			await new Promise(resolve => child.stdout.once('data', resolve));
			return () => child.stdin.end();
		},
		repairFullFeed() { write('downloads/applicationFeed.json', feed(true)); },
		breakFullFeed() { fs.writeFileSync(at('downloads/applicationFeed.json'), '{"applist":'); },
		async destroy() {
			for (const child of running) child.kill();
			await Promise.all(closed);
			fs.rmSync(root, {recursive: true, force: true});
		},
	};
}

module.exports = {createSandbox, SOURCE};
