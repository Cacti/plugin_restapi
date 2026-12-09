/*
 * Replays what js/restapi.js finds in Cacti's page timer globals when an API
 * page loads: the timer Cacti's footer set for the page is left alone, and
 * one left by another page, such as a dashboard's auto-refresh, is put back
 * to the timer Cacti's footer arms for these pages.  Exits non-zero on failure.
 */
'use strict';

const fs     = require('fs');
const os     = require('os');
const path   = require('path');
const assert = require('assert');

const LOGOUT = {seconds: 1440, page: '/cacti/logout.php?action=timeout', logout: true};
const NEVER  = {seconds: 99999999, page: '', logout: false};

let marker = null;
let armed  = 0;
let clear  = [];

global.window   = global;
global.document = {};
global.urlPath  = '/cacti/';

global.$ = function (selector) {
	if (typeof selector === 'function') {
		return undefined;
	}

	// the handlers the script binds on the document once
	if (selector === global.document) {
		return {data: () => undefined, on: function () { return this; }};
	}

	return selector === '#restapi_page_timeout' && marker !== null
		? {length: 1, data: (key) => (key === 'coreTimer' ? marker : undefined)}
		: {length: 0, data: () => undefined};
};

global.setupPageTimeout = () => armed++;
global.clearTimeout     = (id) => clear.push(id);

// the plugin's package.json makes .js files modules, so the script is required as CommonJS from a copy
const copy = path.join(os.tmpdir(), 'restapi-page-timer-' + process.pid + '.cjs');

fs.copyFileSync(path.join(__dirname, '..', '..', 'js', 'restapi.js'), copy);

const {restapiResetPageTimeout} = require(copy);

fs.unlinkSync(copy);

function scenario(name, timer, globals, check) {
	marker = timer;
	armed  = 0;
	clear  = [];

	Object.assign(global, {refreshIsLogout: true, refreshMSeconds: 1, previousPage: 'x', myRefresh: 7}, globals);

	restapiResetPageTimeout();
	check();

	console.log('ok - ' + name);
}

const dashboard = {refreshPage: '/cacti/plugins/flowview/flowview.php?action=dashboard&header=false', refreshMSeconds: 60000, refreshIsLogout: false};

scenario('the logout timer Cacti set for the page is left alone', LOGOUT, {refreshPage: '/cacti/logout.php?action=timeout', refreshMSeconds: 3600000}, () => {
	assert.strictEqual(global.refreshMSeconds, 3600000);
	assert.strictEqual(armed, 0);
	assert.deepStrictEqual(clear, []);
});

scenario('a timer Cacti pointed at this page, as for a remembered session, is left alone', NEVER, {refreshPage: '/cacti/plugins/restapi/restapi.php?action=keys', refreshMSeconds: 99999999000, refreshIsLogout: false}, () => {
	assert.strictEqual(global.refreshPage, '/cacti/plugins/restapi/restapi.php?action=keys');
	assert.strictEqual(global.refreshMSeconds, 99999999000);
	assert.strictEqual(armed, 0);
});

scenario('a dashboard\'s refresh left behind is put back to the logout timer', LOGOUT, dashboard, () => {
	assert.strictEqual(global.refreshPage, '/cacti/logout.php?action=timeout');
	assert.strictEqual(global.refreshMSeconds, 1440000);
	assert.strictEqual(global.refreshIsLogout, true);
	assert.strictEqual(global.previousPage, '');
	assert.deepStrictEqual(clear, [7]);
	assert.strictEqual(armed, 1);
});

scenario('a dashboard\'s refresh left behind where Cacti never times out arms nothing', NEVER, dashboard, () => {
	assert.strictEqual(global.refreshPage, '/cacti/index.php');
	assert.strictEqual(global.refreshMSeconds, undefined);
	assert.strictEqual(global.refreshIsLogout, false);
	assert.deepStrictEqual(clear, [7]);
	assert.strictEqual(armed, 0);
});

scenario('a page without the marker is left alone', null, dashboard, () => {
	assert.strictEqual(global.refreshMSeconds, 60000);
	assert.strictEqual(armed, 0);
});

console.log('page timer reset: all scenarios passed');
