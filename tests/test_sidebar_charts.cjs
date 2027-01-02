// The sidebar charts are drawn with SmoothieChart. This checks their numbers and that both the
// Unraid copy of Smoothie and the one that the CA installer adds can be used.
const { assert, test } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const plugin = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const read = name => fs.readFileSync(path.join(plugin, name), 'utf8');
const helpers = read('javascript/helpers.js');
const start = helpers.indexOf('/**\n * Whole-number axis values');
assert.ok(start > 0, 'the chart code exists in the source');

function load() {
	const page = { performance: { now: () => 0 }, window: {}, document: {} };
	vm.runInNewContext(helpers.slice(start), page);
	return page;
}
const plain = value => JSON.parse(JSON.stringify(value));

test('the axis has whole numbers that cover every value', () => {
	const { caChartTicks } = load();
	assert.deepEqual(plain(caChartTicks(4774252, 19587677, 5)), [0, 5000000, 10000000, 15000000, 20000000]);
	assert.deepEqual(plain(caChartTicks(6.159, 6.997, 5)), [6, 7], 'small percentages do not get decimals');
	assert.deepEqual(plain(caChartTicks(0, 0, 5)), [0, 1], 'an app without downloads still has an axis');
	const same = plain(caChartTicks(7, 7, 5));
	assert.ok(same[0] <= 7 && same.at(-1) >= 7 && same.length > 1, 'equal values still have an axis around them');
	const negative = plain(caChartTicks(-30, 80, 5));
	assert.ok(negative[0] <= -30 && negative.at(-1) >= 80, 'a month with fewer total downloads fits');
});

test('the line goes through every value and never past its neighbours', () => {
	const { caChartCurve } = load();
	const values = [14, 12, 11, 12, 6, 7, 2, 3, 3, 6, 5];
	const points = caChartCurve(values);
	values.forEach((value, i) => assert.ok(Math.abs(points.find(p => p.x === i).value - value) < 1e-9, `month ${i} has its own value`));
	const outside = points.filter(p => {
		const a = values[Math.floor(p.x)], b = values[Math.ceil(p.x)];
		return p.value < Math.min(a, b) - 1e-9 || p.value > Math.max(a, b) + 1e-9;
	});
	assert.equal(outside.length, 0, 'no point is above or below the months next to it');
	assert.equal(caChartCurve([5]).length, 1, 'one month is one point');
});

test('the trendline is the least squares line', () => {
	const { caChartTrend } = load();
	const line = caChartTrend([1, 3, 5, 7]);
	assert.ok(Math.abs(line(0) - 1) < 1e-9 && Math.abs(line(3) - 7) < 1e-9, 'a straight rise is followed exactly');
	assert.equal(caChartTrend([4])(0), 4, 'one month does not divide by zero');
});

test('Smoothie comes from Unraid from 7.2 on, and from the CA installer before that', () => {
	const page = read('Apps.page').replace(/\s+/g, ' ');
	const script = (condition, url) => `<? if ( ${condition} ): ?> <script src='<?autov("${url}");?>'></script> <? endif; ?>`;
	assert.ok(page.includes(script('$responsiveOS', '/webGui/javascript/smoothie.js')), 'the copy in Unraid');
	assert.ok(page.includes(script('! $responsiveOS', '/plugins/community.applications.smoothie/javascript/smoothie.js')), 'the copy from the installer');
	const library = /function SmoothieChart\s*\(/;
	const copies = fs.readdirSync(plugin, { recursive: true }).filter(name => fs.statSync(path.join(plugin, name)).isFile()
		&& (/smoothie/i.test(name) || library.test(read(name))));
	assert.deepEqual(copies, [], 'CA itself does not contain it, under any name');
	const context = {};
	const source = fs.readFileSync(path.join(__dirname, '../source/ca.smoothie/usr/local/emhttp/plugins/community.applications.smoothie/javascript/smoothie.js'), 'utf8');
	assert.match(source, library, 'the search above would find the library');
	vm.runInNewContext(source, context);
	assert.equal(typeof context.SmoothieChart, 'function', 'the copy from the installer defines SmoothieChart');
	assert.equal(typeof context.TimeSeries, 'function', 'the copy from the installer defines TimeSeries');
});

test('Chart.js and its trendline plugin are gone', () => {
	assert.doesNotMatch(read('javascript/libraries.js'), /Chart\.js|trendline/i);
	assert.doesNotMatch(read('Apps.page'), /new Chart\(|Chart\.js|trendlineLinear/);
	assert.doesNotMatch(read('skins/Narrow/skin.html'), /Chart\.js|chartjs/);
	assert.match(read('skins/Narrow/skin.html'), /Smoothie Charts .* MIT licence/);
});
