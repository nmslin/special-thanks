(function () {
	'use strict';

	function bindToggle(selectId, sectionSelector) {
		var sel = document.getElementById(selectId);
		if (!sel) return;
		function sync() {
			var val = sel.value;
			document.querySelectorAll(sectionSelector).forEach(function (el) {
				el.style.display = el.getAttribute('data-mode') === val ? '' : 'none';
			});
		}
		sel.addEventListener('change', sync);
		sync();
	}

	bindToggle('sl-xiaodou-mode', '.sl-xd-section');
	bindToggle('sl-yifut-mode', '.sl-yf-section');

	// Bulk selection controls on the 致谢记录 table
	var checkAll = document.getElementById('sl-check-all');
	var bulkForm = document.getElementById('sl-bulk-form');
	var bulkSel  = document.getElementById('sl-bulk-action');
	var countEl  = document.getElementById('sl-selected-count');

	function getRowChecks() {
		return Array.prototype.slice.call(document.querySelectorAll('.sl-row-check'));
	}

	function updateSelectedCount() {
		var rows = getRowChecks();
		var checked = rows.filter(function (c) { return c.checked; }).length;
		if (countEl) {
			countEl.textContent = checked > 0 ? ('已选 ' + checked + ' 条') : '';
		}
		if (checkAll) {
			checkAll.checked = rows.length > 0 && checked === rows.length;
			checkAll.indeterminate = checked > 0 && checked < rows.length;
		}
	}

	if (checkAll) {
		checkAll.addEventListener('change', function () {
			getRowChecks().forEach(function (c) { c.checked = checkAll.checked; });
			updateSelectedCount();
		});
	}

	document.addEventListener('change', function (e) {
		if (e.target && e.target.classList && e.target.classList.contains('sl-row-check')) {
			updateSelectedCount();
		}
	});

	if (bulkForm && bulkSel) {
		bulkForm.addEventListener('submit', function (e) {
			var action = bulkSel.value;
			var checked = getRowChecks().filter(function (c) { return c.checked; }).length;
			if (!action) {
				e.preventDefault();
				alert('请先选择要执行的批量操作。');
				return;
			}
			if (checked === 0) {
				e.preventDefault();
				alert('请先勾选至少一条致谢记录。');
				return;
			}
			if (action === 'delete' && !confirm('确定要批量删除所选的 ' + checked + ' 条致谢记录吗？删除后不可恢复。')) {
				e.preventDefault();
			}
		});
	}
})();
