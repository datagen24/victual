@php require_frontend_packages(['datatables', 'bwipjs']); @endphp

@extends('layout.default')

@section('title', $__t('API keys'))

@push('pageScripts')
<script src="{{ $U('/js/victual_permissions.js', true) }}"></script>
@endpush

@section('content')
@php
$keyPresets = \Victual\Services\PermissionCatalog::KeyPresets($permissionCatalog);
$permissionNames = array_flip(array_map(static fn ($entry) => $entry['id'], $permissionCatalog));
$rights = [];
$newKeyReadOnly = false;
foreach ($apiKeys as $key)
{
	if (!in_array($key->key_type, \Victual\Services\ApiKeyService::USER_ISSUED_KEY_TYPES, true)) continue;
	if ($key->id == $selectedKeyId) $newKeyReadOnly = (bool)$key->read_only;
	if (!$key->scoped)
	{
		$rights[$key->id] = $__t('All');
		continue;
	}
	if (!isset($keyPermissions[$key->id])) continue;
	$names = [];
	foreach ($keyPermissions[$key->id] as $id)
	{
		$name = $permissionNames[$id];
		foreach ([$name, ...$permissionCatalog[$name]['includes']] as $grant)
		{
			$inactive = isset($ownerPermissions[$key->user_id]) && !in_array($grant, $ownerPermissions[$key->user_id], true);
			$names[$grant] = $permissionCatalog[$grant]['label'] . ' (' . $grant . ')' . ($inactive ? ' — ' . $__t('The owner does not hold this permission') : '');
		}
	}
	$rights[$key->id] = $names;
}
@endphp
<div class="row">
	<div class="col">
		<div class="title-related-links">
			<h2 class="title">@yield('title')</h2>
			<div class="float-right @if($embedded) pr-5 @endif">
				<button class="btn btn-outline-dark d-md-none mt-2 order-1 order-md-3"
					type="button"
					data-toggle="collapse"
					data-target="#table-filter-row">
					<i class="fa-solid fa-filter"></i>
				</button>
				<button class="btn btn-outline-dark d-md-none mt-2 order-1 order-md-3"
					type="button"
					data-toggle="collapse"
					data-target="#related-links">
					<i class="fa-solid fa-ellipsis-v"></i>
				</button>
			</div>
			<div class="related-links collapse d-md-flex order-2 width-xs-sm-100"
				id="related-links">
				<a id="add-api-key-button"
					class="btn btn-primary responsive-button m-1 mt-md-0 mb-md-0 float-right"
					href="#">
					{{ $__t('Add') }}
				</a>
			</div>
		</div>
	</div>
</div>

@if(!empty($newApiKey))
{{-- The only moment this string exists. api_keys.api_key holds a SHA-256 hash (plan 11,
     question 4), so nothing - not this page on its next load, not an administrator, not a
     database dump - can produce it again. Hence the wording and the QR code here rather
     than a row action in the table below. --}}
<div class="row mt-2">
	<div class="col">
		<div class="alert alert-success">
			<h4>{{ $__t('Your new API key') }}</h4>
			@if(!empty($newApiKeyDescription))
			<h5 class="text-muted">{{ $newApiKeyDescription }}</h5>
			@endif
			@if(!empty($replacedKey))
			<p>{{ $__t('The previous key has been revoked. Update the client with this key now.') }}</p>
			@elseif(!empty($rotatedFromId))
			{{-- This request was a rotation (issue #130), not a plain "add" - the successor is
			     live now, and the predecessor keeps authenticating until it is explicitly
			     retired. Said here rather than assumed, since retiring it is a separate action
			     on its own row and easy to forget once the new value is copied. --}}
			<p>{{ $__t('This key replaces the one you rotated. It keeps working alongside its predecessor until you delete that key from the table below.') }}</p>
			@endif
			@if(is_array($rights[$selectedKeyId] ?? null))
			<details class="mb-2 text-break">
				<summary>{{ $__t('Selected permissions including bundles (%s)', count($rights[$selectedKeyId])) }}</summary>
				<div id="new-api-key-rights">{{ implode(', ', $rights[$selectedKeyId]) }}</div>
			</details>
			@else
			<p id="new-api-key-rights">{{ $__t('All permissions of the key owner') }}</p>
			@endif
			@if($newKeyReadOnly)
			<p>{{ $__t('Read-only access. This credential cannot write, even when the owner has a write permission.') }}</p>
			@endif
			@if($newApiKeyType === \Victual\Services\ApiKeyService::API_KEY_TYPE_MCP)
			{{-- Issue #208. An MCP client presents the key as a bearer token to the sidecar,
			     not in Victual's own header, and that is the one thing about it people get
			     wrong when configuring a client. --}}
			<p>{{ $__t('This is an MCP key: give it to your assistant\'s MCP client as the header "Authorization: Bearer <key>". It works on Victual\'s API as well, as you.') }}</p>
			@endif
			<p>{{ $__t('Copy it now - it cannot be shown again') }}</p>
			<pre class="user-select-all mb-2"><code id="new-api-key-value">{{ $newApiKey }}</code></pre>
			{{-- The description carried here is the one just typed, so that the QR dialog says
			     which key it is showing. It is user input reaching a bootbox message, which
			     renders as HTML - manageapikeys.js escapes it at the point of use, and the
			     s29-payload probe's manageapikeys-qr case is what holds that true. --}}
			<a class="btn btn-info btn-sm apikey-show-qr-button"
				href="#"
				data-apikey-key="{{ $newApiKey }}"
				data-apikey-type="{{ $newApiKeyType }}"
				data-apikey-description="{{ empty($newApiKeyDescription) ? $__t('Your new API key') : $newApiKeyDescription }}">
				<i class="fa-solid fa-qrcode"></i>&nbsp;{{ $__t('Show a QR-Code for this API key') }}
			</a>
		</div>
	</div>
</div>
@endif

<hr class="my-2">

<div class="row collapse d-md-flex"
	id="table-filter-row">
	<div class="col-12 col-md-6 col-xl-3">
		<div class="input-group">
			<div class="input-group-prepend">
				<span class="input-group-text"><i class="fa-solid fa-search"></i></span>
			</div>
			<input type="text"
				id="search"
				class="form-control"
				placeholder="{{ $__t('Search') }}">
		</div>
	</div>
	<div class="col">
		<div class="float-right">
			<button id="clear-filter-button"
				class="btn btn-sm btn-outline-info"
				data-toggle="tooltip"
				title="{{ $__t('Clear filter') }}">
				<i class="fa-solid fa-filter-circle-xmark"></i>
			</button>
		</div>
	</div>
</div>

<div class="row">
	<div class="col">
		<table id="apikeys-table"
			class="table table-sm table-striped nowrap w-100">
			<thead>
				<tr>
					<th class="border-right"><a class="text-muted change-table-columns-visibility-button"
							data-toggle="tooltip"
							title="{{ $__t('Table options') }}"
							data-table-selector="#apikeys-table"
							href="#"><i class="fa-solid fa-eye"></i></a>
					</th>
					<th>{{ $__t('Description') }}</th>
					<th>{{ $__t('API key') }}</th>
					<th class="allow-grouping">{{ $__t('User') }}</th>
					<th>{{ $__t('Expires') }}</th>
					<th>{{ $__t('Last used') }}</th>
					<th>{{ $__t('Created') }}</th>
					<th class="allow-grouping">{{ $__t('Key type') }}</th>
					<th class="allow-grouping">{{ $__t('Read-only') }}</th>
					<th>{{ $__t('Rights') }}</th>
				</tr>
			</thead>
			<tbody class="d-none">
				@foreach($apiKeys as $apiKey)
				@php
				$ownerName = GetUserDisplayName(FindObjectInArrayByPropertyValue($users, 'id', $apiKey->user_id));
				$own = $apiKey->user_id == VICTUAL_USER_ID;
				$mayReveal = $own || $canIssueForOthers;
				$display = !$mayReveal && ApiKeyIsReadable($apiKey) ? '••••' : ApiKeyDisplayValue($apiKey);
				@endphp
				<tr class="@if($apiKey->id == $selectedKeyId) table-info @endif">
					<td class="fit-content border-right">
						@if($own || ($canDeleteOthers && \Victual\Controllers\Users\User::MayAdminister((int)$apiKey->user_id)))
						<a class="btn btn-danger btn-sm apikey-delete-button"
							href="#"
							data-apikey-id="{{ $apiKey->id }}"
							data-apikey-description="{{ $apiKey->description }}"
							{{-- What the delete confirmation names the key: its description when it has
							one, its hint otherwise. Resolved here rather than in the view script so the
							shared delete confirmation can read one attribute like every other list
							does. It used to be the key itself, which is no longer readable. --}}
							data-apikey-name="{{ empty($apiKey->description) ? $display : $apiKey->description }}"
							data-toggle="tooltip"
							title="{{ $__t('Delete this item') }}">
							<i class="fa-solid fa-trash"></i>
						</a>
						@endif
						@if($mayReveal && in_array($apiKey->key_type, \Victual\Services\ApiKeyService::USER_ISSUED_KEY_TYPES, true))
						{{-- Rotation (issue #130) is offered for the user-issued types only, regular
						and MCP (issue #208) - the
						special-purpose types (calendar, label worker/verifier/renderer) each already
						have their own rotation story and this must not add a second, conflicting one.
						Creates a successor only; retiring this row stays the "Delete" button above. --}}
						<a class="btn btn-secondary btn-sm apikey-rotate-button"
							href="#"
							data-apikey-id="{{ $apiKey->id }}"
							data-apikey-description="{{ $apiKey->description }}"
							data-apikey-name="{{ empty($apiKey->description) ? $display : $apiKey->description }}"
							data-toggle="tooltip"
							title="{{ $__t('Rotate this API key') }}">
							<i class="fa-solid fa-rotate"></i>
						</a>
						@if(isset($ownerPermissions[$apiKey->user_id], $rights[$apiKey->id]))
						<button type="button" class="btn btn-secondary btn-sm apikey-replace-button"
							data-apikey-id="{{ $apiKey->id }}"
							data-owner="{{ $apiKey->user_id }}"
							data-owner-name="{{ $ownerName }}"
							data-description="{{ empty($apiKey->description) ? $display : $apiKey->description }}"
							data-key-type="{{ $apiKey->key_type }}"
							data-read-only="{{ (int)$apiKey->read_only }}"
							data-scoped="{{ (int)$apiKey->scoped }}"
							data-permissions="{{ json_encode($keyPermissions[$apiKey->id] ?? []) }}"
							aria-label="{{ $__t('Change permissions') }}"
							title="{{ $__t('Change permissions') }}">
							<i class="fa-solid fa-user-lock"></i>
						</button>
						@endif
						@endif
						@if($mayReveal && ApiKeyIsReadable($apiKey))
						{{-- Only a special-purpose key can still be shown: it is stored as issued,
						because the sharing dialog has to hand its URL back. A regular key is a hash
						here and there is nothing to encode. --}}
						<a class="btn btn-info btn-sm apikey-show-qr-button"
							href="#"
							data-apikey-key="{{ $apiKey->api_key }}"
							data-apikey-type="{{ $apiKey->key_type }}"
							data-apikey-description="{{ $apiKey->description }}"
							data-toggle="tooltip"
							title="{{ $__t('Show a QR-Code for this API key') }}">
							<i class="fa-solid fa-qrcode"></i>
						</a>
						@endif
					</td>
					<td>
						{{ $apiKey->description }}
					</td>
					<td>
						{{ $display }}
					</td>
					<td>
						{{ $ownerName }}
					</td>
					<td>
						{{ $apiKey->expires }}
						<time class="timeago timeago-contextual"
							datetime="{{ $apiKey->expires }}"></time>
					</td>
					<td>
						@if(empty($apiKey->last_used)){{ $__t('never') }}@else{{ $apiKey->last_used }}@endif
						<time class="timeago timeago-contextual"
							datetime="{{ $apiKey->last_used }}"></time>
					</td>
					<td>
						{{ $apiKey->row_created_timestamp }}
						<time class="timeago timeago-contextual"
							datetime="{{ $apiKey->row_created_timestamp }}"></time>
					</td>
					<td>
						{{ $apiKey->key_type }}
					</td>
					<td>
						@if($apiKey->read_only == 1){{ $__t('Yes') }}@else{{ $__t('No') }}@endif
					</td>
					<td class="apikey-rights">
						@if(is_array($rights[$apiKey->id] ?? null))
						<span tabindex="0" data-toggle="tooltip" title="{{ implode(', ', $rights[$apiKey->id]) }}">{{ count($rights[$apiKey->id]) }}</span>
						@else
						{{ $rights[$apiKey->id] ?? ($apiKey->scoped ? $__t('Limited') : '—') }}
						@endif
					</td>
				</tr>
				@endforeach
			</tbody>
		</table>
	</div>
</div>

<div class="modal fade"
	id="add-api-key-modal"
	data-owners="{{ json_encode($ownerPermissions) }}"
	aria-labelledby="key-dialog-title"
	tabindex="-1">
	<div class="modal-dialog modal-lg modal-dialog-scrollable">
		<div class="modal-content">
			<div class="modal-header">
				<h4 id="key-dialog-title" class="modal-title w-100">{{ $__t('Create new API key') }}</h4>
			</div>
			<div class="modal-body">
				<div id="replacement-warning" class="alert alert-warning" hidden>
					<strong class="d-block text-break"></strong>
					{{ $__t('Replacing this key revokes it immediately. To keep both keys working with the same permissions, use Rotate instead.') }}
				</div>
				@if($canIssueForOthers)
				<div class="form-group" id="owner-group">
					<label for="agent_id">{{ $__t('Key owner') }}</label>
					<select class="custom-select" id="agent_id" aria-describedby="agent-key-help">
						<option value="">{{ $__t('My account') }}</option>
						@foreach($users as $candidate)
						@if($candidate->kind === 'agent' && $candidate->disabled_at === null && isset($ownerPermissions[$candidate->id]))
						<option value="{{ $candidate->id }}">{{ $candidate->username }}</option>
						@endif
						@endforeach
					</select>
					<small id="agent-key-help" class="form-text text-muted">{{ $__t('An agent key uses the permissions of the selected agent.') }}</small>
				</div>
				@endif
				<div class="form-group">
					<label for="description">{{ $__t('Description') }}</label>
					<input type="text"
						class="form-control"
						id="description"
						name="description">
				</div>
				<div class="form-group">
					<label for="key_type">{{ $__t('Key type') }}</label>
					<select class="custom-control custom-select"
						id="key_type"
						name="key_type">
						<option value="default">{{ $__t('Regular') }}</option>
						<option value="mcp">{{ $__t('MCP (for an AI assistant)') }}</option>
					</select>
				</div>
				{{-- MCP and agent keys start read-only. Victual enforces the restriction. --}}
				<div class="form-group"
					id="read_only_group">
					<div class="custom-control custom-checkbox">
						<input type="checkbox"
							class="form-check-input custom-control-input"
							id="read_only"
							name="read_only"
							value="1">
						<label class="form-check-label custom-control-label"
							for="read_only">{{ $__t('Read-only') }}
							&nbsp;<i class="fa-solid fa-question-circle text-muted"
								data-toggle="tooltip"
								data-trigger="hover click"
								title="{{ $__t('A read-only key can look things up but cannot change anything: Victual refuses every other request made with it') }}"></i>
						</label>
					</div>
				</div>
				<div class="form-group">
					<label for="expires_in_days">{{ $__t('Expires in (days)') }}</label>
					<input type="number"
						class="form-control"
						id="expires_in_days"
						name="expires_in_days"
						min="1"
						max="{{ $maxLifetimeDays }}"
						value="{{ $maxLifetimeDays }}">
				</div>
				<fieldset>
					<legend class="h5">{{ $__t('Rights') }}</legend>
					<label class="mr-3"><input type="radio" name="scoped" value="0" checked> {{ $__t('All permissions of the key owner') }}</label>
					<label><input type="radio" name="scoped" value="1"> {{ $__t('Only these permissions') }}</label>
					<div id="key-scope" hidden>
						<label for="key-preset">{{ $__t('Start with a preset or a copy of a role') }}</label>
						<select class="custom-select" id="key-preset">
							<option value="custom">{{ $__t('Custom') }}</option>
							<option value="read" data-permissions="{{ json_encode($keyPresets['read']) }}">{{ $__t('Read-only') }}</option>
							<option value="shopping" data-permissions="{{ json_encode($keyPresets['shopping']) }}">{{ $__t('Shopping') }}</option>
							<option value="consume" data-permissions="{{ json_encode($keyPresets['consume']) }}">{{ $__t('Consume') }}</option>
							@if($scopeRoles)
							<optgroup label="{{ $__t('Roles') }}">
								@foreach($scopeRoles as $index => $role)
								<option value="role-{{ $index }}" data-permissions="{{ json_encode($role['permissions']) }}">{{ $role['name'] }}</option>
								@endforeach
							</optgroup>
							@endif
						</select>
						<small class="form-text text-muted">{{ $__t('Only permissions the owner holds are available. Later changes to a role do not change this selection.') }}</small>
						<div class="my-2" role="status">
							<details open>
								<summary id="key-rights-count" class="font-weight-bold"></summary>
								<div id="key-rights-list" class="small text-break"></div>
							</details>
							<div id="key-rights-unavailable" class="text-warning"></div>
							<div id="key-missing-reads" class="text-warning"></div>
							<div id="key-read-only-warning" hidden>{{ $__t('Read-only access. This credential cannot write, even when the owner has a write permission.') }}</div>
						</div>
						@include('components.permission_tree', ['catalog' => $permissionCatalog, 'directIds' => [], 'viaRoles' => [], 'canEdit' => true])
					</div>
				</fieldset>
			</div>
			<div class="modal-footer">
				<button type="button"
					class="btn btn-secondary"
					data-dismiss="modal">{{ $__t('Cancel') }}</button>
				<button id="new-api-key-button"
					class="btn btn-primary">{{ $__t('OK') }}</button>
			</div>
		</div>
	</div>
</div>
@stop
