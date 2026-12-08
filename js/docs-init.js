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
					paramHelp($doc.get(0));
				});
			}).fail(fail);
		}, fail);
	}

	var HELP_PREFIX = 'restapi.help.param.';

	var HELP_CSS = [
		/* the allowed values and limits move under the input, with the help */
		'li.param > .param-constraint { grid-column: 2 / -1; margin: 2px 0 0; }',
		'li.param.restapi-help-folded > .param-constraint, li.param.restapi-help-folded > .param-details { display: none; }',
		'.restapi-help-toggle { all: unset; cursor: pointer; display: inline-flex; align-items: center; justify-content: center;',
		'  width: 18px; height: 18px; margin-left: 4px; border-radius: 3px; color: var(--primary-color, currentColor); vertical-align: middle; }',
		'.restapi-help-toggle:hover, .restapi-help-toggle:focus-visible { outline: 1px solid var(--primary-color, currentColor); }',
		'.restapi-help-toggle svg { width: 12px; height: 12px; transition: transform .15s; }',
		'li.param.restapi-help-folded .restapi-help-toggle svg { transform: rotate(180deg); }'
	].join('\n');

	var CHEVRON_UP = '<svg viewBox="0 0 16 16" aria-hidden="true"><path fill="currentColor" d="M8 4.5 14 10.5 12.6 11.9 8 7.3 3.4 11.9 2 10.5z"/></svg>';

	function helpState(name) {
		try {
			return localStorage.getItem(HELP_PREFIX + name) === 'open';
		} catch (error) {
			/* storage may be disabled */
			return false;
		}
	}

	function helpRemember(name, open) {
		try {
			localStorage.setItem(HELP_PREFIX + name, open ? 'open' : 'folded');
		} catch (error) {
			/* storage may be disabled */
		}
	}

	/* Open or fold the help of one parameter row and describe the toggle. */
	function helpShow($li, open) {
		var name = $li.attr('data-restapi-help');
		var text = (open ? 'Hide help for ' : 'Show help for ') + name;

		$li.toggleClass('restapi-help-folded', !open);
		$li.find('.restapi-help-toggle').attr({
			'aria-expanded': open ? 'true' : 'false',
			'aria-label': text,
			'title': text
		});
	}

	/* Give a parameter row a caret when it has help or allowed values. RapiDoc
	 * reuses rows when it renders another operation, so a row is re-keyed
	 * whenever the parameter it shows changes. */
	function helpRow($li) {
		var $label  = $li.children('.param-label');
		var $nameEl = $label.children('.param-name');

		if (!$nameEl.length || (!$li.children('.param-details').length && !$li.children('.param-constraint').length)) {
			return;
		}

		var name    = $nameEl.text().replace(/\*/g, '').trim();
		var $toggle = $nameEl.children('.restapi-help-toggle');

		if ($li.attr('data-restapi-help') === name && $toggle.length) {
			return;
		}

		$li.attr('data-restapi-help', name);

		if (!$toggle.length) {
			$toggle = $('<button type="button" class="restapi-help-toggle">').html(CHEVRON_UP);

			$toggle.on('click.restapi', function (event) {
				var $row = $(this).closest('li.param');
				var open = $row.hasClass('restapi-help-folded');

				event.preventDefault();
				event.stopPropagation();
				helpShow($row, open);
				helpRemember($row.attr('data-restapi-help'), open);
			});

			$nameEl.append($toggle);
		}

		helpShow($li, helpState(name));
	}

	/* Style and enhance one api-request shadow root, and watch it so rows
	 * RapiDoc renders later are enhanced too. */
	function helpRoot(root, sheet) {
		if (!root || $(root).data('restapiHelp')) {
			return;
		}

		$(root).data('restapiHelp', true);

		/* a stylesheet must be adopted by the shadow root itself; page CSS cannot reach it */
		if (sheet && root.adoptedStyleSheets) {
			root.adoptedStyleSheets = root.adoptedStyleSheets.concat([sheet]);
		} else {
			$(root).append($('<style>').text(HELP_CSS));
		}

		var scan = function () {
			$(root).find('li.param').each(function () {
				helpRow($(this));
			});
		};

		scan();

		/* RapiDoc re-renders inside its shadow roots, which jQuery events cannot observe */
		new MutationObserver(scan).observe(root, { childList: true, subtree: true, characterData: true });
	}

	function paramHelp(doc) {
		var sheet = null;

		try {
			/* constructable stylesheet, shared by every api-request shadow root */
			sheet = new CSSStyleSheet();
			sheet.replaceSync(HELP_CSS);
		} catch (error) {
			/* older browsers fall back to a style element per root */
			sheet = null;
		}

		var find = function () {
			if (!doc.shadowRoot) {
				return;
			}

			$(doc.shadowRoot).find('api-request').each(function () {
				helpRoot(this.shadowRoot, sheet);
			});
		};

		var pending = false;

		var observer = new MutationObserver(function () {
			if (!pending) {
				pending = true;

				window.requestAnimationFrame(function () {
					pending = false;
					find();
				});
			}
		});

		var start = function () {
			if (doc.shadowRoot) {
				observer.observe(doc.shadowRoot, { childList: true, subtree: true });
				find();
			} else {
				window.setTimeout(start, 100);
			}
		};

		start();
	}
	$(mount);

	$(document).off('ajaxComplete.restapi').on('ajaxComplete.restapi', mount);
})($);