Victual.ConfirmPermissionImpact = function (path, changes, confirmLabel, confirm, cancel, failed, question)
{
	Victual.Api.Post(path, changes, function (impact)
	{
		var content = $('<div>');
		if (question) content.append($('<p>').text(question));
		if (impact.users.length === 0)
		{
			content.append($('<p>').text(__t('No effective permissions will change.')));
		}
		else
		{
			var totals = impact.users.reduce(function (counts, user)
			{
				counts.keys += user.api_key_count;
				counts.grants += user.oauth_grant_count;
				return counts;
			}, { keys: 0, grants: 0 });
			content.append($('<p>').text(__t('Accounts affected: %1$s. API keys affected: %2$s. OAuth grants affected: %3$s.', impact.users.length, totals.keys, totals.grants)));
			var list = $('<ul>');
			impact.users.forEach(function (user)
			{
				var item = $('<li>').append($('<strong>').text(user.username));
				if (user.added.length)
				{
					item.append($('<div>').text(__t('Permissions gained: %s', user.added.map(function (name) { return __t(name); }).join(', '))));
				}
				if (user.removed.length)
				{
					item.append($('<div>').text(__t('Permissions lost: %s', user.removed.map(function (name) { return __t(name); }).join(', '))));
				}
				item.append($('<div>').text(__t('API keys affected: %1$s. OAuth grants affected: %2$s.', user.api_key_count, user.oauth_grant_count)));
				if (user.api_key_ids.length)
				{
					item.append($('<div>').text(__t('API key IDs: %s', user.api_key_ids.join(', '))));
				}
				if (user.oauth_grant_ids.length)
				{
					item.append($('<div>').text(__t('OAuth grant IDs: %s', user.oauth_grant_ids.join(', '))));
				}
				list.append(item);
			});
			content.append(list);
		}

		bootbox.confirm({
			title: __t('Permission changes'),
			message: content,
			size: 'large',
			buttons: {
				confirm: { label: confirmLabel, className: 'btn-primary' },
				cancel: { label: __t('Cancel'), className: 'btn-secondary' }
			},
			callback: function (accepted) { if (accepted) confirm(); else cancel(); }
		});
	}, failed);
};
