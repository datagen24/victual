// View script for the API key management page (views/manageapikeys.blade.php):
// lists API keys in a DataTable and supports creating, deleting and showing keys as QR code.
//
// A partial clone rather than a pure one (plan 12, Q5): it takes the shared table, search
// and delete-confirmation pieces and keeps the QR dialog and the "add key" modal, which
// nothing else has.

var apiKeysTable = Victual.EntityList.Table('#apikeys-table', {
	order: [[6, 'desc']]
});

Victual.EntityList.SearchFilter(apiKeysTable);

// Delete an API key after confirmation (DELETE /api/objects/api_keys/{id});
// the buttons carry data-apikey-id/-description from the Blade template. The description
// is user-controlled text that ends up in an HTML-rendered bootbox message, so the shared
// confirmation escapes whatever is shown - see sweep finding S29. `nameAttr` picks the
// description when there is one and the key's hint otherwise; it used to be the key
// itself, which is a hash on disk now and no longer readable (plan 11, question 4).
Victual.EntityList.ConfirmDelete({
	button: '.apikey-delete-button',
	idAttr: 'data-apikey-id',
	nameAttr: 'data-apikey-name',
	endpoint: 'objects/api_keys',
	message: 'Are you sure you want to delete API key "%s"?',
	className: 'text-break',
	list: '/manageapikeys'
});

// Rotate a regular API key (issue #130): confirm, then submit a POST form to
// /manageapikeys/{id}/rotate, the same way "add" and "delete" are state changes done as a
// form/AJAX call rather than a GET (sweep finding S8). This only creates the successor -
// the confirmation says so, and retiring the predecessor stays the existing delete button
// on its own row.
$(document).on("click", ".apikey-rotate-button", function (e)
{
	e.preventDefault();

	var button = $(this);
	var apiKeyId = button.data("apikey-id");
	var apiKeyName = button.attr("data-apikey-name");

	bootbox.confirm({
		message: __t('Rotate API key "%s"? A new key will be created; this one keeps working until you delete it.', Victual.FrontendHelpers.EscapeHtml(apiKeyName)),
		closeButton: false,
		buttons: {
			confirm: { label: __t('Yes'), className: 'btn-success' },
			cancel: { label: __t('No'), className: 'btn-danger' }
		},
		callback: function (result)
		{
			if (result !== true)
			{
				return;
			}

			var form = $("<form>").attr({ method: "post", action: U("/manageapikeys/" + apiKeyId + "/rotate") });
			$(document.body).append(form);
			form.trigger("submit");
		}
	});
});

// Show the key as QR code - the reveal block encodes "<api url>|<key>" for a key that has
// just been created, and an iCal special purpose key's row encodes the ready-to-use
// calendar URL. There is deliberately no such button on a regular key's row: what is
// stored is a hash, so there is nothing to encode.
$(".apikey-show-qr-button").on("click", function ()
{
	var button = $(this);
	var apiKey = button.data("apikey-key");
	var apiKeyType = button.data("apikey-type");
	var apiKeyDescription = button.data("apikey-description");

	var content = U("/api") + "|" + apiKey;
	if (apiKeyType === "special-purpose-calendar-ical")
	{
		content = U("/api/calendar/ical?secret=" + apiKey);
	}

	// The description is concatenated into markup handed to bootbox, which renders it as
	// HTML, so it is escaped at the point of use (sweep finding S29). `content` is not:
	// it is the QR payload, encoded into an image rather than into the document, and
	// QrCodeImgHtml emits only its own data URI.
	bootbox.alert({
		message: "<div class='text-center'><h1>" + __t("API key") + "</h1><h2 class='text-muted'>" + Victual.FrontendHelpers.EscapeHtml(apiKeyDescription) + "</h2><p><hr>" + QrCodeImgHtml(content) + "</p></div>",
		closeButton: false
	});
});

// Add and replace use the same editor. Replacement keeps the owner, type and
// method restriction. Routine rotation above never submits a new selection.
(function ()
{
	const dialog = $('#add-api-key-modal');
	const owners = JSON.parse(dialog.attr('data-owners'));
	const preset = $('#key-preset');
	const readOnly = $('#read_only');
	const submit = $('#new-api-key-button');
	const scope = $('input[name="scoped"]');
	const boxes = Array.from(dialog.find('.permission-cb'));
	let replacement = null;
	let automaticReadOnly = false;
	let allowed = new Set();

	function limited()
	{
		return scope.filter(':checked').val() === '1';
	}

	function updateControls()
	{
		$('#key-scope').prop('hidden', !limited());
		$('#key-read-only-warning').prop('hidden', !readOnly.prop('checked'));
		submit.prop('disabled', limited() && !boxes.some(box => box.dataset.direct === '1'));
	}

	// Review expanded grants, including those inherited from a selected bundle.
	// Only explicit selections are sent. A missing read is a warning, not a grant.
	const selection = Victual.PermissionTree(true, function ()
	{
		const names = boxes.filter(box => box.checked).map(box =>
			box.closest('label').querySelector('.permission-label').textContent + ' (' + box.dataset.permissionName + ')');
		const missing = Array.from(dialog.find('.badge-warning[data-read]'), badge => badge.dataset.read);
		$('#key-rights-count').text(__t('Selected permissions including bundles (%s)', names.length));
		$('#key-rights-list').text(names.join(', '));
		$('#key-missing-reads').text(missing.length ? __t('Missing reads for forms (%s)', [...new Set(missing)].join(', ')) : '');
		updateControls();
	});

	function prefill(ids, showSkipped = true)
	{
		const requested = ids.map(Number);
		const skipped = boxes.filter(box => requested.includes(Number(box.dataset.permId)) && !allowed.has(box.dataset.permissionName));
		$('#key-rights-unavailable').text(showSkipped && skipped.length
			? __t('Omitted because the owner lacks these permissions (%s)', skipped.map(box => box.dataset.permissionName).join(', '))
			: '');
		$('#key-rights-count').parent().prop('open', true);
		selection.reset(requested, allowed);
	}

	preset.on('change', function ()
	{
		if (this.value === 'read')
		{
			automaticReadOnly = false;
			readOnly.prop('checked', true);
		}
		prefill(JSON.parse(this.selectedOptions[0].dataset.permissions || '[]'), this.value !== 'read');
	});

	scope.on('change', updateControls);
	readOnly.on('change', function ()
	{
		automaticReadOnly = false;
		if (preset.val() === 'read') preset.val('custom');
		updateControls();
	});
	$('#permission-editor').on('change', '.permission-cb', function () { preset.val('custom'); })
		.on('click', '.permission-add-reads, .permission-overlap', function () { preset.val('custom'); });

	$('#key_type').on('change', function ()
	{
		// Undo only the MCP default. An explicit choice or Read-only preset
		// remains in force when returning to a regular key.
		if (this.value === 'mcp')
		{
			automaticReadOnly = !readOnly.prop('checked');
			readOnly.prop('checked', true);
		}
		else if (automaticReadOnly)
		{
			automaticReadOnly = false;
			readOnly.prop('checked', false);
		}
		updateControls();
	});

	// Never carry a previous owner's grants or write access into the next key.
	$('#agent_id').on('change', function ()
	{
		allowed = new Set(owners[this.value || Victual.UserId]);
		automaticReadOnly = false;
		readOnly.prop('checked', !!this.value);
		$('#key_type').val('default').prop('disabled', !!this.value);
		preset.val('custom');
		prefill([]);
	});

	$(document).on('click', '#add-api-key-button, .apikey-replace-button', function (event)
	{
		event.preventDefault();
		const key = this.dataset;
		automaticReadOnly = false;
		replacement = key.apikeyId || null;
		const replacing = !!replacement;
		allowed = new Set(owners[key.owner || Victual.UserId]);
		$('#key-dialog-title').text(replacing ? __t('Change permissions') : __t('Create new API key'));
		$('#replacement-warning').prop('hidden', !replacing).find('strong').text(key.ownerName || '');
		$('#owner-group').prop('hidden', replacing);
		$('#agent_id').val('');
		$('#description').val(key.description || '').prop('disabled', replacing);
		$('#key_type').val(key.keyType || 'default').prop('disabled', replacing);
		readOnly.prop('checked', key.readOnly === '1').prop('disabled', replacing);
		preset.val('custom').find('option[value="read"]').prop('disabled', replacing && !readOnly.prop('checked'));
		$('#expires_in_days').val($('#expires_in_days').attr('max'));
		scope.val([key.scoped || '0']);
		submit.text(replacing ? __t('Revoke and replace key') : __t('OK')).toggleClass('btn-danger', replacing).toggleClass('btn-primary', !replacing);
		prefill(JSON.parse(key.permissions || '[]'));
		dialog.modal('show');
	});

	dialog.on('shown.bs.modal', function ()
	{
		(replacement ? scope.filter(':checked') : $('#description')).trigger('focus');
	});

	submit.on('click', function ()
	{
		const ids = selection();
		if ((limited() && !ids.length) || !document.getElementById('expires_in_days').reportValidity()) return;

		const path = replacement ? '/manageapikeys/' + replacement + '/replace' : '/manageapikeys/new';
		const form = $('<form>').attr({ method: 'post', action: U(path) });
		function field(name, value)
		{
			form.append($('<input>').attr({ type: 'hidden', name: name }).val(value));
		}
		field('scoped', limited() ? '1' : '0');
		field('expires_in_days', $('#expires_in_days').val());
		if (!replacement)
		{
			field('description', $('#description').val());
			const agent = $('#agent_id').val();
			if (agent) field('agent_id', agent);
			field('key_type', agent ? 'default' : $('#key_type').val());
			if (readOnly.prop('checked')) field('read_only', '1');
		}
		if (limited()) ids.forEach(id => field('permissions[]', id));
		$(document.body).append(form);
		form.trigger('submit');
	});
})();
