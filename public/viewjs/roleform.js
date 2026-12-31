var selectedPermissions = Victual.PermissionTree(Victual.CanEditPermissions);
var initialPermissions = JSON.stringify(selectedPermissions());
$('#role-save').on('click', function ()
{
	if (Victual.CanEditRole && !Victual.FrontendHelpers.ValidateForm('role-form', true)) return;
	var grants = { permissions: selectedPermissions() };
	var grantsChanged = Victual.CanEditPermissions && initialPermissions !== JSON.stringify(grants.permissions);
	// EndUiBusy enables every input, including grants that were read-only before the save.
	var disabledBeforeSave = $('#role-form :input:disabled');
	Victual.FrontendHelpers.BeginUiBusy('role-form');
	var data = { name: $('#role-name').val(), description: $('#role-description').val() };
	function finish()
	{
		Victual.FrontendHelpers.EndUiBusy('role-form');
		disabledBeforeSave.prop('disabled', true);
		$('#role-code').prop('disabled', !!Victual.EditObjectId);
		$('#role-name, #role-description').prop('disabled', !Victual.CanEditRole);
	}
	function failed(xhr)
	{
		finish();
		Victual.FrontendHelpers.ShowApiError('A server error occured while processing your request', xhr);
	}
	function saveGrants()
	{
		if (!grantsChanged)
		{
			window.location.href = U('/roles');
			return;
		}
		Victual.Api.Put('roles/' + Victual.EditObjectId + '/permissions', grants, function () { window.location.href = U('/roles'); }, failed);
	}
	function saveRole()
	{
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
	}
	if (grantsChanged && Victual.CanPreviewPermissions)
	{
		Victual.ConfirmPermissionImpact('roles/' + Victual.EditObjectId + '/permissions/preview', grants, __t('Save'), saveRole, finish, failed);
	}
	else
	{
		saveRole();
	}
});
