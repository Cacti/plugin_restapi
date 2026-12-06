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
		this.form.submit();
	});
})(window.jQuery);
