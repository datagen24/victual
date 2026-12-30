// Whether everyone has to sign in through Keycloak. Requiring it is confirmed once, and a second time
// when users without a linked account would lose access.

function SetRequirement(required, confirmed)
{
	Victual.FrontendHelpers.BeginUiBusy();

	Victual.Api.Put('oauth/login-requirement', { required: required, confirmed: confirmed }, function ()
	{
		window.location.reload();
	}, function (xhr)
	{
		Victual.FrontendHelpers.EndUiBusy();
		Victual.FrontendHelpers.ShowApiError('The setting was not changed', xhr);
	});
}

function Confirm(message, next)
{
	bootbox.confirm({
		message: message,
		closeButton: false,
		buttons: {
			confirm: { label: __t('Yes'), className: 'btn-success' },
			cancel: { label: __t('No'), className: 'btn-danger' }
		},
		callback: function (result)
		{
			if (result === true)
			{
				next();
			}
		}
	});
}

$('#login-requirement-button').on('click', function ()
{
	var losingAccess = parseInt($(this).attr('data-losing-access') || '0');

	if ($(this).attr('data-required') === 'false')
	{
		SetRequirement(false, false);
		return;
	}

	Confirm(__t('Are you sure you want to require Keycloak? Users who logged in with a Victual password are logged out, except administrators.'), function ()
	{
		if (losingAccess === 0)
		{
			SetRequirement(true, false);
			return;
		}

		Confirm(__n(losingAccess, '%s user without a linked Keycloak account cannot log in until an administrator links one. Continue?', '%s users without a linked Keycloak account cannot log in until an administrator links one. Continue?'), function ()
		{
			SetRequirement(true, true);
		});
	});
});
