(function ()
{
	var groupId = $('#group-details').attr('data-group-id');
	var endpoint = 'groups/' + groupId;
	var forms = $('#group-details, #group-members-form, #group-roles-form');
	var pending = false;

	function perform(write, preview, body, confirmLabel)
	{
		if (pending) return;
		pending = true;
		var controls = forms.find(':input:enabled').add($('#group-delete:enabled'));
		controls.prop('disabled', true);
		function finish()
		{
			pending = false;
			controls.prop('disabled', false);
		}
		function failed(xhr)
		{
			finish();
			Victual.FrontendHelpers.ShowApiError('A server error occured while processing your request', xhr);
		}
		if (preview)
		{
			Victual.ConfirmPermissionImpact(preview, body, confirmLabel, function () { write(failed); }, finish, failed);
		}
		else
		{
			write(failed);
		}
	}

	function showList()
	{
		window.location.href = U('/groups');
	}
	function reload()
	{
		window.location.reload();
	}

	$('#group-details').on('submit', function (event)
	{
		event.preventDefault();
		var body = { name: $('#group-name').val(), description: $('#group-description').val() };
		perform(function (failed)
		{
			if (groupId)
			{
				Victual.Api.Put(endpoint, body, reload, failed);
			}
			else
			{
				Victual.Api.Post('groups', body, showList, failed);
			}
		});
	});

	function setupAssignment(form, select, resource)
	{
		form.on('submit', function (event)
		{
			event.preventDefault();
			var path = endpoint + '/' + resource;
			var body = { [resource]: (select.val() || []).map(Number) };
			perform(function (failed) { Victual.Api.Put(path, body, reload, failed); }, path + '/preview', body, __t('Save'));
		});
	}
	setupAssignment($('#group-members-form'), $('#group-members'), 'members');
	setupAssignment($('#group-roles-form'), $('#group-roles'), 'roles');

	$('#group-delete').on('click', function ()
	{
		perform(function (failed) { Victual.Api.Delete(endpoint, {}, showList, failed); }, endpoint + '/delete/preview', {}, __t('Delete group'));
	});
})();
