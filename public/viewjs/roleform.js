var selectedPermissions = Victual.PermissionTree(Victual.CanEditPermissions);
$('#role-save').on('click', function ()
{
	if (Victual.CanEditRole && !Victual.FrontendHelpers.ValidateForm('role-form', true)) return;
	// EndUiBusy enables every input, including grants that were read-only before the save.
	var disabledBeforeSave = $('#role-form :input:disabled');
	Victual.FrontendHelpers.BeginUiBusy('role-form');
	var data = { name: $('#role-name').val(), description: $('#role-description').val() };
	function failed(xhr)
	{
		Victual.FrontendHelpers.EndUiBusy('role-form');
		disabledBeforeSave.prop('disabled', true);
		$('#role-code').prop('disabled', !!Victual.EditObjectId);
		$('#role-name, #role-description').prop('disabled', !Victual.CanEditRole);
		Victual.Api.DefaultErrorHandler(xhr);
	}
	function saveGrants()
	{
		if (!Victual.CanEditPermissions)
		{
			window.location.href = U('/roles');
			return;
		}
		Victual.Api.Put('roles/' + Victual.EditObjectId + '/permissions', { permissions: selectedPermissions() }, function () { window.location.href = U('/roles'); }, failed);
	}
	if (!Victual.CanEditRole)
	{
		saveGrants();
	}
	else if (Victual.EditObjectId)
	{
		Victual.Api.Put('roles/' + Victual.EditObjectId, data, saveGrants, failed);
	}
	else
	{
		data.code = $('#role-code').val();
		Victual.Api.Post('roles', data, function (result)
		{
			Victual.EditObjectId = result.created_object_id;
			// A retry should only save the pending grants. Creating a role does not
			// confer permission to update the role that now exists.
			Victual.CanEditRole = false;
			saveGrants();
		}, failed);
	}
});
