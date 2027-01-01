(function ()
{
	var pending = null;

	function finish()
	{
		pending.prop('disabled', false);
		pending = null;
	}

	function failed(xhr)
	{
		finish();
		Victual.FrontendHelpers.ShowApiError('A server error occured while processing your request', xhr);
	}

	function submit(path, body, preview)
	{
		if (pending) return;
		pending = $('#service-admin :input:enabled').prop('disabled', true);
		function save()
		{
			Victual.Api.Post('service-accounts' + path, body, function () { window.location.reload(); }, failed);
		}
		if (!preview)
		{
			save();
			return;
		}
		Victual.Api.Post('service-accounts' + path + '/preview', body, function (impact)
		{
			var content = $('<div>');
			content.append($('<p>').text(__t('New package version: %1$s · %2$s', body.package, body.to_version || body.version)));
			content.append($('<p>').text(__t('Credential IDs: %s', impact.credential_ids.join(', '))));
			if (impact.added.length) content.append($('<p>').text(__t('Permissions gained: %s', impact.added.join(', '))));
			if (impact.removed.length) content.append($('<p>').text(__t('Permissions lost: %s', impact.removed.join(', '))));
			if (!impact.added.length && !impact.removed.length) content.append($('<p>').text(__t('No effective permissions will change.')));
			bootbox.confirm({
				title: __t('Permission changes'),
				message: content,
				buttons: { confirm: { label: __t('Save') }, cancel: { label: __t('Cancel') } },
				callback: function (accepted)
				{
					if (!accepted) return finish();
					body.confirmation = impact.confirmation;
					save();
				}
			});
		}, failed);
	}

	function confirmRemoval(path, body, question)
	{
		bootbox.confirm({
			message: $('<p>').text(question),
			buttons: { confirm: { label: __t('Confirm'), className: 'btn-danger' }, cancel: { label: __t('Cancel') } },
			callback: function (accepted) { if (accepted) submit(path, body); }
		});
	}

	function version(element)
	{
		return { package: element.attr('data-package'), version: Number(element.attr('data-version')) };
	}

	$('#service-create').on('submit', function (event)
	{
		event.preventDefault();
		submit('', { name: $('#service-name').val().trim() });
	});

	$('.copy-version').on('click', function ()
	{
		var row = $(this).closest('tr');
		$('#package-name').val(version(row).package).trigger('input');
		$('#package-permissions').val(row.find('code').map(function () { return $(this).text(); }).get().join('\n')).trigger('focus');
	});

	$('#package-name').on('input', function ()
	{
		$('#workload-reads').prop('hidden', this.value.trim().startsWith('special-key/'));
	}).trigger('input');

	function packagePermissions()
	{
		return $('#package-permissions').val().split(/[\n,]/).map(function (item) { return item.trim(); }).filter(Boolean);
	}

	$('#add-workload-read').on('click', function ()
	{
		var name = $('#workload-read').val();
		var permissions = packagePermissions();
		if (name && !permissions.includes(name))
		{
			permissions.push(name);
			$('#package-permissions').val(permissions.join('\n'));
		}
	});

	$('#service-publish').on('submit', function (event)
	{
		event.preventDefault();
		submit('/packages', { package: $('#package-name').val().trim(), permissions: packagePermissions() });
	});

	$('#service-package').on('change', function ()
	{
		var machine = (version($(this).find(':selected')).package || '').startsWith('special-key/');
		$('#worker-field').prop('hidden', !machine);
		$('#service-worker').prop('disabled', !machine).prop('required', machine);
	}).trigger('change');

	$('#service-bind').on('submit', function (event)
	{
		event.preventDefault();
		var body = version($('#service-package :selected'));
		body.service_account_id = Number($('#service-account').val());
		body.client_id = $('#service-client').val().trim();
		body.subject = $('#service-subject').val().trim();
		if (!$('#service-worker').prop('disabled')) body.worker_id = Number($('#service-worker').val());
		submit('/credentials', body);
	});

	$('#move-source').on('change', function ()
	{
		var option = $(this).find(':selected');
		var source = version(option);
		var restrictPackage = !option.attr('data-id') || source.package.startsWith('special-key/');
		$('#move-destination').val('').find('option[data-package]').each(function ()
		{
			var target = version($(this));
			var samePackage = source.package === target.package;
			var eligible = samePackage ? target.version !== source.version : !restrictPackage && !target.package.startsWith('special-key/');
			$(this).prop('disabled', !eligible).prop('hidden', !eligible);
		});
	}).trigger('change');

	$('#service-move').on('submit', function (event)
	{
		event.preventDefault();
		var option = $('#move-source :selected');
		var target = version($('#move-destination :selected'));
		if (option.attr('data-id'))
		{
			target.credential_id = Number(option.attr('data-id'));
			submit('/credentials/move', target, true);
		}
		else
		{
			var source = version(option);
			submit('/packages/narrow', { package: source.package, from_version: source.version, to_version: target.version }, true);
		}
	});

	$('.revoke-account').on('click', function ()
	{
		var id = Number($(this).attr('data-id'));
		confirmRemoval('/revoke', { service_account_id: id }, __t('Revoke account #%s and all its credentials?', id));
	});

	$('.revoke-credential').on('click', function ()
	{
		var id = Number($(this).attr('data-id'));
		confirmRemoval('/credentials/revoke', { credential_id: id }, __t('Revoke credential #%s?', id));
	});

	$('.retire-version').on('click', function ()
	{
		var item = version($(this).closest('tr'));
		confirmRemoval('/packages/retire', item, __t('Retire %1$s version %2$s?', item.package, item.version));
	});
})();
