// The apps the signed-in user has connected.

$('.revoke-app-button').on('click', function ()
{
	var grantId = $(this).attr('data-grant-id');

	bootbox.confirm({
		message: __t('Are you sure you want to disconnect this app? It loses access at once. To use it again, clear its saved login in the app first.'),
		closeButton: false,
		buttons: {
			confirm: { label: __t('Yes'), className: 'btn-success' },
			cancel: { label: __t('No'), className: 'btn-danger' }
		},
		callback: function (result)
		{
			if (result === true)
			{
				Victual.Api.Post('user/connected-apps/' + grantId + '/revoke', {}, function ()
				{
					window.location.reload();
				}, function (xhr)
				{
					Victual.FrontendHelpers.ShowApiError('The app was not disconnected', xhr);
				});
			}
		}
	});
});
