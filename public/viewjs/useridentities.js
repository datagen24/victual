// The linked Keycloak accounts of one user. The own account is changed with the current password,
// which the form asks for; another user's is changed by an administrator and needs none.

var formId = 'link-identity-form';
var isOwnAccount = $('#subject').length === 0;

// The password encoded as the login page and the user form encode it, so that it matches the stored one
function OwnPassword()
{
	return { current_password_base64: btoa($('#current_password').val()) };
}

function Send(apiFunction, data, success)
{
	Victual.FrontendHelpers.BeginUiBusy(formId);

	Victual.Api.Post(apiFunction, data, success, function (xhr)
	{
		Victual.FrontendHelpers.EndUiBusy(formId);
		Victual.FrontendHelpers.ShowApiError('The account links were not changed', xhr);
	});
}

// Without the query string, so that the outcome of an earlier attempt is not shown again
function Reload()
{
	window.location.href = U('/user/' + Victual.EditObjectId + '/identities');
}

$('#' + formId).on('submit', function (e)
{
	e.preventDefault();

	if (!Victual.FrontendHelpers.ValidateForm(formId, true) || $('#link-identity-button').length === 0)
	{
		return;
	}

	if (isOwnAccount)
	{
		Send('user/identities/start-link', OwnPassword(), function (result)
		{
			window.location.href = result.authorization_url;
		});
	}
	else
	{
		Send('users/' + Victual.EditObjectId + '/identities', { subject: $('#subject').val().trim() }, Reload);
	}
});

$('.unlink-identity-button').on('click', function ()
{
	var identityId = $(this).attr('data-identity-id');

	if (isOwnAccount && !Victual.FrontendHelpers.ValidateForm(formId, true))
	{
		$('#current_password').focus();
		return;
	}

	bootbox.confirm({
		message: __t('Are you sure you want to unlink this Keycloak account? Nobody can sign in here with it any more, and apps that use it lose access at once.'),
		closeButton: false,
		buttons: {
			confirm: { label: __t('Yes'), className: 'btn-success' },
			cancel: { label: __t('No'), className: 'btn-danger' }
		},
		callback: function (result)
		{
			if (result === true)
			{
				Send('users/' + Victual.EditObjectId + '/identities/' + identityId + '/unlink', isOwnAccount ? OwnPassword() : {}, Reload);
			}
		}
	});
});
