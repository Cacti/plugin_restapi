/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
*/

/*
 * Mounts RapiDoc inside the Cacti page. RapiDoc renders in a shadow DOM, so
 * Cacti's styles cannot break it; its colours are copied from the Cacti
 * elements already on the page, so any theme (including custom ones) is
 * followed without per-theme configuration.
 */
(function () {
	'use strict';

	function css(el, prop) {
		if (!el) {
			return '';
		}

		var value = window.getComputedStyle(el).getPropertyValue(prop);

		if (!value || value === 'transparent' || value === 'rgba(0, 0, 0, 0)') {
			return '';
		}

		return value.trim();
	}

	function isDark(color) {
		var m = (color || '').match(/\d+(\.\d+)?/g);

		if (!m || m.length < 3) {
			return false;
		}

		return (0.299 * m[0] + 0.587 * m[1] + 0.114 * m[2]) < 128;
	}

	function firstColor() {
		for (var i = 0; i < arguments.length; i++) {
			if (arguments[i]) {
				return arguments[i];
			}
		}

		return '';
	}

	function toHex(color) {
		var m = (color || '').match(/\d+(\.\d+)?/g);

		if (!m || m.length < 3) {
			return '';
		}

		return '#' + [0, 1, 2].map(function (i) {
			return ('0' + Math.round(Number(m[i])).toString(16)).slice(-2);
		}).join('');
	}

	function luminance(color) {
		var m = (color || '').match(/\d+(\.\d+)?/g);

		if (!m || m.length < 3) {
			return null;
		}

		var c = [0, 1, 2].map(function (i) {
			var v = Number(m[i]) / 255;

			return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
		});

		return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
	}

	function contrast(a, b) {
		var la = luminance(a);
		var lb = luminance(b);

		if (la === null || lb === null) {
			return 0;
		}

		return (Math.max(la, lb) + 0.05) / (Math.min(la, lb) + 0.05);
	}

	/* Background of an element, including the first colour of a gradient. */
	function background(el) {
		var color = css(el, 'background-color');

		if (color) {
			return color;
		}

		var image = css(el, 'background-image');
		var match = image ? image.match(/rgba?\([^)]+\)|#[0-9a-f]{3,8}\b/i) : null;

		return match ? match[0] : '';
	}

	/* Background and text colour taken together from one element, so the
	 * pair stays readable; the first readable candidate wins. */
	function pair(elements, fallback) {
		for (var i = 0; i < elements.length; i++) {
			var bg = background(elements[i]);
			var fg = css(elements[i], 'color');

			if (bg && fg && contrast(bg, fg) >= 3) {
				return { bg: bg, fg: fg };
			}
		}

		return fallback;
	}

	function theme() {
		var body   = document.body;
		var row    = document.querySelector('#restapi_docs_row');
		var title  = document.querySelector('.cactiTable .cactiTableTitle');
		var header = document.querySelector('.tableHeader th');
		var link   = document.querySelector('#restapi_docs_row a.linkEditMain') || document.querySelector('a.linkEditMain');
		var main   = document.getElementById('main') || body;

		var page = pair([row, main, body], { bg: 'rgb(255, 255, 255)', fg: 'rgb(34, 34, 34)' });
		var nav  = pair([title ? title.parentNode : null, title, header, header ? header.parentNode : null], page);

		var accent = toHex(css(link, 'color')) || '#1a73e8';
		var font   = firstColor(css(body, 'font-family'), 'sans-serif');
		var bg     = page.bg;
		var text   = page.fg;

		return {
			attributes: {
				'theme': accent,
				'color-scheme': isDark(bg) ? 'dark' : 'light',
				'radius': 'sm',
				'scale': 'default',
				'render-style': 'focused',
				'schema-style': 'table',
				'default-schema-tab': 'schema',
				'show-header': 'false',
				'show-info': 'true',
				'allow-search': 'true',
				'allow-authentication': 'true',
				'allow-server-selection': 'false',
				'allow-spec-url-load': 'false',
				'allow-spec-file-load': 'false',
				'allow-spec-file-download': 'false',
				'allow-try': 'true',
				'show-curl-before-try': 'true',
				'persist-auth': 'false',
				'fetch-credentials': 'omit',
				'update-route': 'false',
				'use-path-in-nav-bar': 'true',
				'mcp': 'false',
				'mock-server': 'false'
			},
			properties: {
				'--background': bg,
				'--foreground': text,
				'--card': bg,
				'--card-foreground': text,
				'--input-background': bg,
				'--sidebar': nav.bg,
				'--sidebar-foreground': nav.fg,
				'--sidebar-primary': nav.fg,
				'--sidebar-accent-foreground': nav.fg,
				'--sidebar-label-foreground': nav.fg,
				'--sidebar-border': 'rgba(128, 128, 128, 0.35)',
				'--border': 'rgba(128, 128, 128, 0.35)',
				'--font-sans': font
			}
		};
	}

	function loadScript(src, done, fail) {
		if (window.customElements && window.customElements.get('rapi-doc')) {
			done();

			return;
		}

		var existing = document.querySelector('script[data-restapi-rapidoc]');

		if (existing) {
			existing.addEventListener('load', done);
			existing.addEventListener('error', fail);

			return;
		}

		var s = document.createElement('script');
		s.type = 'module';
		s.src = src;
		s.setAttribute('data-restapi-rapidoc', '1');
		s.addEventListener('load', done);
		s.addEventListener('error', fail);
		document.head.appendChild(s);
	}

	function mount() {
		var host = document.getElementById('restapi-docs');

		if (!host || host.getAttribute('data-mounted') === '1') {
			return;
		}

		host.setAttribute('data-mounted', '1');
		host.textContent = host.getAttribute('data-loading') || '';

		var fail = function () {
			host.textContent = host.getAttribute('data-failed') || 'Error';
		};

		loadScript(host.getAttribute('data-rapidoc'), function () {
			fetch(host.getAttribute('data-spec'), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
				.then(function (response) {
					if (!response.ok) {
						throw new Error('HTTP ' + response.status);
					}

					return response.json();
				})
				.then(function (spec) {
					var doc   = document.createElement('rapi-doc');
					var look  = theme();

					Object.keys(look.attributes).forEach(function (name) {
						if (look.attributes[name] !== '') {
							doc.setAttribute(name, look.attributes[name]);
						}
					});

					Object.keys(look.properties).forEach(function (name) {
						if (look.properties[name] !== '') {
							doc.style.setProperty(name, look.properties[name]);
						}
					});

					host.textContent = '';
					host.appendChild(doc);

					var top = host.getBoundingClientRect().top + window.scrollY;
					doc.style.height = 'calc(100vh - ' + Math.max(120, Math.round(top) + 20) + 'px)';
					doc.style.width = '100%';
					doc.style.display = 'block';

					window.customElements.whenDefined('rapi-doc').then(function () {
						doc.loadSpec(spec);
					});
				})
				.catch(fail);
		}, fail);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', mount);
	} else {
		mount();
	}

	if (window.jQuery) {
		window.jQuery(document).on('ajaxComplete.restapi', mount);
	}
})();
