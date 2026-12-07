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

	/* confirm destructive single button forms */
	$(document).on('submit', 'form.restapiInline[data-confirm]', function (event) {
		if (!window.confirm($(this).attr('data-confirm'))) {
			event.preventDefault();
			event.stopImmediatePropagation();
		}
	});

	/* copy a freshly created key */
	$(document).on('click', 'button.restapiCopy', function () {
		var input = document.getElementById($(this).attr('data-target'));
		var button = $(this);

		if (!input) {
			return;
		}

		var done = function () {
			var label = button.text();
			button.text('\u2713');
			setTimeout(function () { button.text(label); }, 1500);
		};

		if (navigator.clipboard && window.isSecureContext) {
			navigator.clipboard.writeText(input.value).then(done);
		} else {
			input.select();
			document.execCommand('copy');
			done();
		}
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
})(window.jQuery);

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
 */
function restapiCardsInit() {
	var grid = document.getElementById('restapi_cards');

	if (!grid || !window.CactiCards || grid.__ccInit) {
		return;
	}

	var params  = {};
	var catalog = {};

	try {
		params  = JSON.parse(grid.getAttribute('data-params') || '{}');
		catalog = JSON.parse(grid.getAttribute('data-catalog') || '{}');
	} catch (error) {
		return;
	}

	var post = function (extra) {
		var data = $.extend({ __csrf_magic: window.csrfMagicToken, dash: grid.getAttribute('data-dash') }, params, extra);

		return $.post('restapi.php', data, null, 'json');
	};

	var fetchCard = function (id) {
		return post({ action: 'card', card: id }).then(function (data) {
			return data && data.html ? data.html : null;
		});
	};

	/* the "add card" list offers exactly the cards that are not on the grid */
	var syncAdd = function () {
		var add = document.getElementById('restapi_cards_add');
		var present = {};

		if (!add) {
			return;
		}

		grid.querySelectorAll('.ccCard').forEach(function (card) {
			present[card.getAttribute('data-card')] = true;
		});

		while (add.options.length > 1) {
			add.remove(1);
		}

		Object.keys(catalog).forEach(function (key) {
			if (!present[key]) {
				var option = document.createElement('option');

				option.value = key;
				option.textContent = catalog[key];
				add.appendChild(option);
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
			var dialog = document.getElementById('restapi_cards_dialog');
			var title  = card.querySelector('.ccTitle');
			var body   = card.querySelector('.ccCardBody');

			if (!dialog) {
				return;
			}

			dialog.innerHTML = '<div class="ccDialogBody">' + (body ? body.innerHTML : '') + '</div>';
			dialog.hidden = false;

			$(dialog).dialog({
				modal: true,
				appendTo: 'body',
				width: Math.min(900, $(window).width() - 40),
				title: title ? title.textContent : ''
			});
		}
	};

	CactiCards.init(grid, adapter);
	syncAdd();

	/* refresh every card in place; the button icon spins until all are back */
	var refreshNow = document.getElementById('restapi_cards_refresh_now');

	var refreshAll = function () {
		var icon  = refreshNow ? refreshNow.querySelector('.fas') : null;
		var cards = Array.prototype.slice.call(grid.querySelectorAll('.ccCard'));
		var pending = cards.length;

		if (!pending || grid.__restapiRefreshing) {
			return;
		}

		grid.__restapiRefreshing = true;

		if (icon) {
			icon.classList.add('fa-spin');
		}

		cards.forEach(function (card) {
			var expanded = card.classList.contains('ccCardExpanded');

			fetchCard(card.getAttribute('data-card')).then(function (html) {
				if (html && card.parentNode) {
					CactiCards.replaceCard(grid, adapter, card, html, expanded);
				}
			}).always(function () {
				if (--pending <= 0) {
					grid.__restapiRefreshing = false;

					if (icon) {
						icon.classList.remove('fa-spin');
					}
				}
			});
		});
	};

	if (refreshNow) {
		$(refreshNow).off('click.restapi').on('click.restapi', refreshAll);
	}

	/* auto-refresh runs while this grid is on the page, at the saved interval */
	var arm = function (seconds) {
		if (window.restapiCardsTimer) {
			clearInterval(window.restapiCardsTimer);
			window.restapiCardsTimer = null;
		}

		if (seconds > 0) {
			window.restapiCardsTimer = setInterval(function () {
				if (!document.body.contains(grid)) {
					clearInterval(window.restapiCardsTimer);
					window.restapiCardsTimer = null;
				} else if (!document.hidden) {
					refreshAll();
				}
			}, seconds * 1000);
		}
	};

	arm(parseInt(grid.getAttribute('data-refresh') || '0', 10));

	var interval = document.getElementById('restapi_cards_refresh');

	if (interval) {
		$(interval).off('change.restapi').on('change.restapi', function () {
			var seconds = parseInt(interval.value || '0', 10);

			post({ action: 'cards_refresh', refresh: interval.value }).done(function () {
				grid.setAttribute('data-refresh', String(seconds));
				arm(seconds);
			});
		});
	}

	/* Cacti turns the select into Select2, which fires a jQuery change but not
	 * the native event cards.js listens for; forward it once. */
	var add = document.getElementById('restapi_cards_add');

	if (add) {
		$(add).off('change.restapi').on('change.restapi', function () {
			if (add.__restapiBridging || !add.value) {
				return;
			}

			add.__restapiBridging = true;
			add.dispatchEvent(new Event('change', { bubbles: true }));
			add.__restapiBridging = false;
		});
	}
}

/**
 * Point Cacti's page timer back at its default for these pages: log out
 * after the session lifetime. Cacti keeps refreshPage, refreshMSeconds and
 * refreshIsLogout as globals across ajax navigation, so a dashboard that
 * armed an auto-refresh (apcupsd, flowview) would otherwise reload its own
 * page into #main while the API tab is selected. The cards here refresh
 * through their own timer.
 */
function restapiResetPageTimeout() {
	var marker = document.getElementById('restapi_page_timeout');

	if (!marker) {
		return;
	}

	if (typeof window.myRefresh !== 'undefined') {
		clearTimeout(window.myRefresh);
	}

	window.refreshIsLogout = true;
	window.refreshPage     = (window.urlPath || '/') + 'logout.php?action=timeout';
	window.refreshMSeconds = (parseInt(marker.getAttribute('data-seconds'), 10) || 1440) * 1000;
	window.previousPage    = '';

	if (typeof window.setupPageTimeout === 'function') {
		window.setupPageTimeout();
	}
}

/* runs on every page load, including Cacti's ajax navigation */
window.jQuery(function () {
	restapiResetPageTimeout();

	window.jQuery('.restapiHelpBox').each(function () {
		var box = window.jQuery(this);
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
