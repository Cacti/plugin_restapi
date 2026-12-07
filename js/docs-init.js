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
(function ($) {
	'use strict';

	function css(el, prop) {
		if (!el || !$(el).length) {
			return '';
		}

		var value = $(el).css(prop);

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
		var body   = $('body').get(0);
		var row    = $('#restapi_docs_row').get(0);
		var title  = $('.cactiTable .cactiTableTitle').get(0);
		var header = $('.tableHeader th').get(0);
		var link   = $('#restapi_docs_row a.linkEditMain').get(0) || $('a.linkEditMain').get(0);
		var main   = $('#main').get(0) || body;
		var page = pair([row, main, body], { bg: 'rgb(255, 255, 255)', fg: 'rgb(34, 34, 34)' });
		var nav  = pair([$(title).parent().get(0), title, header, $(header).parent().get(0)], page);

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

		var $existing = $('script[data-restapi-rapidoc]');

		if ($existing.length) {
			$existing.on('load', done).on('error', fail);

			return;
		}

		// A bare tag is built with createElement; markup with attributes goes
		// through innerHTML, and the browser never runs scripts made that way.
		var $script = $('<script>').attr({ type: 'module', src: src, 'data-restapi-rapidoc': '1' }).on('load', done).on('error', fail);

		/* jQuery's append() runs scripts itself and never loads the src of a
		 * module script, so the element is handed to the browser directly. */
		$('head').get(0).appendChild($script.get(0));
	}

	function mount() {
		var $host = $('#restapi-docs');

		if (!$host.length || $host.attr('data-mounted') === '1') {
			return;
		}

		$host.attr('data-mounted', '1').text($host.attr('data-loading') || '');

		var fail = function () {
			$host.text($host.attr('data-failed') || 'Error');
		};

		loadScript($host.attr('data-rapidoc'), function () {
			$.ajax({
				url: $host.attr('data-spec'),
				dataType: 'json',
				headers: { 'Accept': 'application/json' }
			}).done(function (spec) {
				var $doc = $('<rapi-doc>');
				var look = theme();

				$.each(look.attributes, function (name, value) {
					if (value !== '') {
						$doc.attr(name, value);
					}
				});

				$.each(look.properties, function (name, value) {
					if (value !== '') {
						$doc.css(name, value);
					}
				});

				$host.empty().append($doc);

				$doc.css({
					height: 'calc(100vh - ' + Math.max(120, Math.round($host.offset().top) + 20) + 'px)',
					width: '100%',
					display: 'block'
				});

				window.customElements.whenDefined('rapi-doc').then(function () {
					$doc.get(0).loadSpec(spec);
				});
			}).fail(fail);
		}, fail);
	}

	$(mount);

	$(document).off('ajaxComplete.restapi').on('ajaxComplete.restapi', mount);
})($);