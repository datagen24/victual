// The catalog groups by feature. The parent links, independent of display order,
// still determine what a grant covers. Save only explicit grants.
Victual.PermissionTree = function (canEdit)
{
	var editor = document.getElementById('permission-editor');
	if (!editor) return function () { return []; };

	var byId = new Map();
	var byName = new Map();
	var search = editor.querySelector('#permission-filter');
	var granted = editor.querySelector('#permission-granted');
	var count = editor.querySelector('#permission-count');
	var rows = Array.from(editor.querySelectorAll('.permission-cb'), function (node)
	{
		var item = node.closest('.permission-item');
		var label = item.querySelector('.permission-label').textContent;
		var resource = item.closest('.permission-resource').querySelector('h4').textContent;
		var feature = item.closest('.permission-feature').querySelector('summary').textContent;
		var row = {
			node: node, item: item, label: label, original: node.dataset.direct,
			search: [feature, resource, label, node.dataset.permissionName].join(' ').toLocaleLowerCase(),
			reads: Array.from(item.querySelectorAll('[data-read]')),
			add: item.querySelector('.permission-add-reads'),
			overlap: item.querySelector('.permission-overlap')
		};
		byId.set(node.dataset.permId, row);
		byName.set(node.dataset.permissionName, row);
		return row;
	});

	function filter()
	{
		var term = search.value.trim().toLocaleLowerCase();
		var visible = 0;
		rows.forEach(function (row)
		{
			row.item.hidden = !row.search.includes(term) || (granted.checked && !row.node.checked);
			if (!row.item.hidden) visible++;
		});
		editor.querySelectorAll('.permission-resource, .permission-feature').forEach(function (group)
		{
			group.hidden = !group.querySelector('.permission-item:not([hidden])');
			if (term && !group.hidden && group.tagName === 'DETAILS') group.open = true;
		});
		count.textContent = __t('Permissions shown: %s', visible);
	}

	function refresh()
	{
		rows.forEach(function (row)
		{
			var node = row.node;
			var direct = node.dataset.direct === '1';
			var inherited = node.dataset.inherited === '1';
			var parent = byId.get(node.dataset.parentId);
			while (parent && parent.node.dataset.direct !== '1')
			{
				parent = byId.get(parent.node.dataset.parentId);
			}
			node.checked = direct || inherited || !!parent;
			node.disabled = !canEdit || inherited || !!parent;
			row.item.querySelector('.permission-direct').hidden = !direct;
			row.item.querySelector('.permission-parent').textContent = parent ? __t('Included in %s', parent.label) : '';
			// A covered grant remains removable without changing the parent or the role.
			if (row.overlap)
			{
				row.overlap.hidden = !node.disabled || (!direct && row.original !== '1');
				if (!row.overlap.hidden) row.overlap.textContent = direct ? __t('Remove direct grant') : __t('Restore direct grant');
			}
		});

		// Check reads only once all effective ticks have been updated, including
		// prerequisites that a role or bundle already supplies.
		rows.forEach(function (row)
		{
			var missing = false;
			row.reads.forEach(function (badge)
			{
				var needed = row.node.checked && !byName.get(badge.dataset.read).node.checked;
				badge.classList.toggle('badge-warning', needed);
				badge.classList.toggle('badge-light', !needed);
				badge.textContent = needed ? __t('Missing: %s', byName.get(badge.dataset.read).label) : byName.get(badge.dataset.read).label;
				if (needed) missing = true;
			});
			if (row.add) row.add.hidden = !missing;
		});
		filter();
	}

	search.addEventListener('input', filter);
	granted.addEventListener('change', filter);
	rows.forEach(function (row)
	{
		row.node.addEventListener('change', function ()
		{
			row.node.dataset.direct = this.checked ? '1' : '0';
			refresh();
		});
		if (row.overlap) row.overlap.addEventListener('click', function ()
		{
			row.node.dataset.direct = row.node.dataset.direct === '1' ? '0' : '1';
			refresh();
		});
		if (row.add) row.add.addEventListener('click', function ()
		{
			row.reads.forEach(function (badge)
			{
				var read = byName.get(badge.dataset.read).node;
				if (!read.checked) read.dataset.direct = '1';
			});
			refresh();
			count.textContent = __t('Added missing reads for %s. Save to apply the change.', row.label);
		});
	});
	refresh();
	return function ()
	{
		return rows.filter(function (row) { return row.node.dataset.direct === '1'; })
			.map(function (row) { return Number(row.node.dataset.permId); });
	};
};
