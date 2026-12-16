(function () {
	'use strict';

	function syncModeSelect(selectEl) {
		var selector = selectEl.getAttribute('data-target');
		if (!selector) {
			return;
		}
		var target = document.querySelector(selector);
		if (!target) {
			return;
		}
		var show = selectEl.value === 'hide' || selectEl.value === 'show';
		target.style.display = show ? '' : 'none';
	}

	function syncRedirectSelect(selectEl) {
		var selector = selectEl.getAttribute('data-target');
		var target = selector ? document.querySelector(selector) : null;
		if (!target) {
			return;
		}
		target.style.display = selectEl.value === 'custom' ? '' : 'none';
	}

	function syncBulkType(selectEl) {
		var prodRow = document.getElementById('crvw-bulk-products-row');
		var catRow = document.getElementById('crvw-bulk-cats-row');
		if (!prodRow || !catRow) {
			return;
		}
		var isCat = selectEl.value === 'product_cat';
		prodRow.style.display = isCat ? 'none' : '';
		catRow.style.display = isCat ? '' : 'none';
	}

	document.addEventListener('DOMContentLoaded', function () {
		document.querySelectorAll('.crvw-mode-select').forEach(function (el) {
			syncModeSelect(el);
			el.addEventListener('change', function () {
				syncModeSelect(el);
			});
		});

		document.querySelectorAll('.crvw-redirect-select').forEach(function (el) {
			syncRedirectSelect(el);
			el.addEventListener('change', function () {
				syncRedirectSelect(el);
			});
		});

		var bulkType = document.getElementById('crvw_bulk_type');
		if (bulkType) {
			syncBulkType(bulkType);
			bulkType.addEventListener('change', function () {
				syncBulkType(bulkType);
			});
		}
	});
})();
