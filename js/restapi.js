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

(function ($) {
	'use strict';

	if (!$ || $(document).data('restapiBound')) {
		return;
	}

	$(document).data('restapiBound', true);

	/* confirm single button forms in a modal jQuery UI dialog; once confirmed, the form submits for real */
	$(document).on('submit', 'form.restapiInline[data-confirm]', function (event) {
		var form = $(this);

		if (form.data('restapiConfirmed')) {
			form.removeData('restapiConfirmed');
			return;
		}

		event.preventDefault();
		event.stopImmediatePropagation();

		restapiConfirm(form, function () {
			form.data('restapiConfirmed', true).trigger('submit');
		});
	});

	/* copy a freshly created key */
	$(document).on('click', 'button.restapiCopy', function () {
		var input  = $('#' + $(this).attr('data-target'));
		var button = $(this);

		if (!input.length) {
			return;
		}

		var done = function () {
			var label = button.text();
			button.text('\u2713');
			setTimeout(function () { button.text(label); }, 1500);
		};

		if (navigator.clipboard && window.isSecureContext) {
			navigator.clipboard.writeText(input.val()).then(done);
		} else {
			input.trigger('select');
			document.execCommand('copy');
			done();
		}
	});

	/* download a freshly created key as a .env file, built in the browser so the key is not sent again */
	$(document).on('click', 'button.restapiDownload', function () {
		var button = $(this);
		var blob   = new Blob([button.attr('data-content')], { type: 'text/plain;charset=utf-8' });
		var url    = URL.createObjectURL(blob);
		var link   = $('<a>').attr({ href: url, download: button.attr('data-filename') }).css('display', 'none').appendTo('body');

		// native click: jQuery's trigger does not follow an anchor's href
		link[0].click();
		link.remove();

		setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
	});

	/* "All resources" and individual scopes are mutually exclusive */
	$(document).on('change', 'input.restapiScopeAll', function () {
		if (this.checked) {
			$(this).closest('form').find('input.restapiScope').prop('checked', false);
		}
	});

	$(document).on('change', 'input.restapiScope', function () {
		var form = $(this).closest('form');
		var any  = form.find('input.restapiScope:checked').length > 0;

		form.find('input.restapiScopeAll').prop('checked', !any);
	});

	/* filter selects submit their form */
	$(document).on('change', 'select.restapiAutoSubmit', function () {
		$(this.form).trigger('submit');
	});

	/* card toolbar pickers reload the page body with their value, like apcupsd's */
	$(document).on('change', 'select.restapiCardsReload', function () {
		var url = $(this).attr('data-url') + '&' + encodeURIComponent($(this).attr('data-param')) + '=' + encodeURIComponent(this.value);

		if (typeof window.loadPageNoHeader === 'function') {
			window.loadPageNoHeader(url + '&header=false');
		} else {
			window.location.href = url;
		}
	});

	/* filter forms reload only the page body, like Cacti's own applyFilter() */
	$(document).on('submit', 'form.restapiFilter', function (event) {
		var form = $(this);
		var url  = form.attr('action') + '?' + form.serialize() + '&header=false';

		event.preventDefault();

		if (typeof window.loadPageNoHeader === 'function') {
			window.loadPageNoHeader(url);
		} else {
			window.location.href = url.replace(/&header=false$/, '');
		}
	});

	/* help boxes fold away; the choice is remembered per box, like the syslog filters */
	$(document).on('click', '.restapiHelpBox .cactiTableTitleRow', function (event) {
		var box = $(this).closest('.restapiHelpBox');

		event.preventDefault();
		restapiHelpShow(box, box.hasClass('restapiFolded'), true);
	});

	/* the toggle is a link with role=button: Space activates it like Enter */
	$(document).on('keydown', '.restapiHelpBox a[role="button"]', function (event) {
		if (event.key === ' ' || event.key === 'Spacebar') {
			event.preventDefault();
			$(this).trigger('click');
		}
	});
})($);

/**
 * Ask for confirmation of a single button form in a modal jQuery UI
 * dialog titled and labelled after the form's button. A destructive
 * button (restapiDanger) gives the dialog's confirm button the same style.
 *
 * @param {jQuery}   form      The form with data-confirm.
 * @param {Function} onConfirm Called when the user confirms.
 */
function restapiConfirm(form, onConfirm) {
	var label     = form.attr('data-confirm-title') || form.find('button').first().text();
	var danger    = form.find('button.restapiDanger').length > 0;
	var confirmed = false;
	var $dialog   = $('<div class="restapiConfirm">').append($('<p>').text(form.attr('data-confirm')));

	$dialog.dialog({
		modal: true,
		appendTo: 'body',
		title: label,
		width: Math.min(460, $(window).width() - 40),
		resizable: false,
		close: function () {
			$dialog.dialog('destroy').remove();

			/* Cacti's submit debounce (layout.js) already disabled every submit button */
			if (!confirmed) {
				$('input[type="submit"], button[type="submit"]').each(function () {
					if ($(this).is(':data(ui-button)')) {
						$(this).button('enable');
					} else {
						$(this).prop('disabled', false);
					}
				});
			}
		},
		buttons: [
			{
				text: form.attr('data-cancel') || 'Cancel',
				click: function () {
					$dialog.dialog('close');
				}
			},
			{
				text: label,
				'class': danger ? 'restapiDanger' : '',
				click: function () {
					confirmed = true;
					$dialog.dialog('close');
					onConfirm();
				}
			}
		]
	});
}

/**
 * Open or fold a help box, update its chevron and keep its toggle
 * accessible: named after the section, with aria-expanded and
 * aria-controls describing the folded content.
 *
 * @param {jQuery}  box      The .restapiHelpBox.
 * @param {boolean} open     Whether to open it.
 * @param {boolean} remember Whether to store the choice.
 */
function restapiHelpShow(box, open, remember) {
	var icon    = box.find('.restapiHelpIcon');
	var toggle  = icon.closest('a');
	var content = box.find('table.cactiTable').first();

	box.toggleClass('restapiFolded', !open);
	icon.toggleClass('fa-chevron-down', !open).toggleClass('fa-chevron-up', open).attr('aria-hidden', 'true');

	toggle.attr({
		'role': 'button',
		'aria-label': box.attr('data-label') || '',
		'aria-expanded': open ? 'true' : 'false'
	});

	if (content.attr('id')) {
		toggle.attr('aria-controls', content.attr('id'));
	}

	if (remember) {
		try {
			localStorage.setItem('restapi.help.' + box.attr('data-help'), open ? 'open' : 'folded');
		} catch (error) {
			/* storage may be disabled */
		}
	}
}

/**
 * Connect the card dashboard (Usage, Status) to Cacti's shared card
 * controller, include/js/cards.js: refresh, maximize, remove, re-add and
 * drag to reorder, with the layout saved per user, plus refresh-all and an
 * auto-refresh interval saved per user, as apcupsd's dashboards have.
 * cards.js works on DOM elements, so the grid and cards are passed to it
 * unwrapped.
 */
function restapiCardsInit() {
	var $grid = $('#restapi_cards');
	var grid  = $grid.get(0);

	if (!grid || !window.CactiCards || $grid.data('restapiInit')) {
		return;
	}

	var params  = $grid.data('params') || {};
	var catalog = $grid.data('catalog') || {};

	if (typeof params !== 'object' || typeof catalog !== 'object') {
		return;
	}

	$grid.data('restapiInit', true);

	var post = function (extra) {
		var data = $.extend({ __csrf_magic: window.csrfMagicToken, dash: $grid.attr('data-dash') }, params, extra);

		return $.post('restapi.php', data, null, 'json');
	};

	var fetchCard = function (id) {
		return post({ action: 'card', card: id }).then(function (data) {
			return data && data.html ? data.html : null;
		});
	};

	/* the "add card" list offers exactly the cards that are not on the grid */
	var syncAdd = function () {
		var $add    = $('#restapi_cards_add');
		var present = {};

		if (!$add.length) {
			return;
		}

		$grid.find('.ccCard').each(function () {
			present[$(this).attr('data-card')] = true;
		});

		$add.find('option').slice(1).remove();

		$.each(catalog, function (key, title) {
			if (!present[key]) {
				$add.append($('<option>').val(key).text(title));
			}
		});
	};

	var adapter = {
		addControl: 'restapi_cards_add',
		fetchCard: function (id) {
			return fetchCard(id);
		},
		onAddCard: function (id) {
			return fetchCard(id);
		},
		onLayoutChange: function (state) {
			post({ action: 'cards_layout', layout: JSON.stringify({ order: state.order }) });
			syncAdd();
		},
		maximize: function (id, mode, card) {
			var $dialog = $('#restapi_cards_dialog');
			var $card   = $(card);

			if (!$dialog.length) {
				return;
			}

			$dialog.empty().append($('<div class="ccDialogBody">').html($card.find('.ccCardBody').html() || '')).prop('hidden', false);

			$dialog.dialog({
				modal: true,
				appendTo: 'body',
				width: Math.min(900, $(window).width() - 40),
				title: $card.find('.ccTitle').text()
			});
		}
	};

	CactiCards.init(grid, adapter);
	syncAdd();

	/* refresh every card in place; the button icon spins until all are back */
	var $refreshNow = $('#restapi_cards_refresh_now');

	var refreshAll = function () {
		var $icon   = $refreshNow.find('.fas');
		var $cards  = $grid.find('.ccCard');
		var pending = $cards.length;

		if (!pending || $grid.data('restapiRefreshing')) {
			return;
		}

		$grid.data('restapiRefreshing', true);
		$icon.addClass('fa-spin');

		$cards.each(function () {
			var card     = this;
			var expanded = $(card).hasClass('ccCardExpanded');

			fetchCard($(card).attr('data-card')).then(function (html) {
				if (html && $(card).closest('body').length) {
					CactiCards.replaceCard(grid, adapter, card, html, expanded);
				}
			}).always(function () {
				if (--pending <= 0) {
					$grid.data('restapiRefreshing', false);
					$icon.removeClass('fa-spin');
				}
			});
		});
	};

	$refreshNow.off('click.restapi').on('click.restapi', refreshAll);

	/* auto-refresh runs while this grid is on the page, at the saved interval */
	var arm = function (seconds) {
		if (window.restapiCardsTimer) {
			clearInterval(window.restapiCardsTimer);
			window.restapiCardsTimer = null;
		}

		if (seconds > 0) {
			window.restapiCardsTimer = setInterval(function () {
				if (!$grid.closest('body').length) {
					clearInterval(window.restapiCardsTimer);
					window.restapiCardsTimer = null;
				} else if (!document.hidden) {
					refreshAll();
				}
			}, seconds * 1000);
		}
	};

	arm(parseInt($grid.attr('data-refresh') || '0', 10));

	$('#restapi_cards_refresh').off('change.restapi').on('change.restapi', function () {
		var value   = $(this).val();
		var seconds = parseInt(value || '0', 10);

		post({ action: 'cards_refresh', refresh: value }).done(function () {
			$grid.attr('data-refresh', String(seconds));
			arm(seconds);
		});
	});

	/* Cacti turns the select into Select2, which fires a jQuery change but not
	 * the native event cards.js listens for (trigger() does not reach native
	 * listeners); forward it once. */
	$('#restapi_cards_add').off('change.restapi').on('change.restapi', function () {
		var $add = $(this);

		if ($add.data('restapiBridging') || !$add.val()) {
			return;
		}

		$add.data('restapiBridging', true);
		this.dispatchEvent(new Event('change', { bubbles: true }));
		$add.data('restapiBridging', false);
	});
}

/**
 * Put back the page timer Cacti's footer arms for these pages, only when the
 * one in place is another page's. Cacti's footer sets refreshPage,
 * refreshMSeconds and refreshIsLogout for every page it renders, and keeps
 * them as globals across ajax navigation, so on an API page they point at
 * Cacti's logout or at this page. Pointing anywhere else, they were left by a
 * page no longer shown, such as a dashboard with an auto-refresh, which would
 * otherwise reload its own page into #main while the API tab is selected.
 * What Cacti set for this page is never overwritten. The cards here refresh
 * through their own timer.
 */
function restapiResetPageTimeout() {
	var $marker = $('#restapi_page_timeout');
	var page    = typeof window.refreshPage === 'string' ? window.refreshPage : '';

	if (!$marker.length || page === '' || page.indexOf('logout.php?action=timeout') !== -1 || page.indexOf('plugins/restapi/') !== -1) {
		return;
	}

	var timer = $marker.data('coreTimer') || {};

	if (typeof window.myRefresh !== 'undefined') {
		clearTimeout(window.myRefresh);
	}

	window.refreshIsLogout = timer.logout === true;
	window.refreshPage     = timer.page || ((window.urlPath || '/') + 'index.php');
	window.previousPage    = '';

	// Cacti's never (99999999 seconds) is more than setTimeout() takes, which would fire at once; nothing is armed then
	window.refreshMSeconds = timer.seconds * 1000 <= 2147483647 ? timer.seconds * 1000 : undefined;

	if (typeof window.refreshMSeconds !== 'undefined' && typeof window.setupPageTimeout === 'function') {
		window.setupPageTimeout();
	}
}

/* runs on every page load, including Cacti's ajax navigation */
$(function () {
	restapiResetPageTimeout();

	$('.restapiHelpBox').each(function () {
		var box   = $(this);
		var state = null;

		try {
			state = localStorage.getItem('restapi.help.' + box.attr('data-help'));
		} catch (error) {
			/* storage may be disabled */
		}

		restapiHelpShow(box, state === 'open', false);
	});

	restapiCardsInit();
});

/* Lets the Node test (tests/js/page_timer_reset.cjs) load the reset. */
if (typeof module !== 'undefined' && module.exports) {
	module.exports = { restapiResetPageTimeout: restapiResetPageTimeout };
}
