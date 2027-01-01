Victual.EntityList({ table: '#roles-table', list: '/roles' });

$(document).on('click', '.role-delete-button', function (event)
{
	var button = $(event.currentTarget);
	var path = 'roles/' + button.attr('data-role-id');
	var question = __t('Are you sure you want to delete role "%s"?', button.attr('data-role-name'));
	button.prop('disabled', true);
	function finish() { button.prop('disabled', false); }
	function failed(xhr)
	{
		finish();
		Victual.FrontendHelpers.ShowApiError('A server error occured while processing your request', xhr);
	}
	Victual.ConfirmPermissionImpact(path + '/delete/preview', {}, __t('Delete role'), function ()
	{
		Victual.Api.Delete(path, {}, function () { window.location.href = U('/roles'); }, failed);
	}, finish, failed, question);
});
