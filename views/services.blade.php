@extends('layout.default')
@section('title', $__t('Service accounts'))
@section('content')
<div id="service-admin">
	<h2>@yield('title')</h2>
	<p>{{ $__t('A service acts with the permissions of its assigned package version. It cannot sign in as a person.') }}</p>

	<form id="service-create" class="form-inline mb-3">
		<label for="service-name" class="mr-2">{{ $__t('Name') }}</label>
		<input id="service-name" class="form-control mr-2" required>
		<button class="btn btn-primary" type="submit">{{ $__t('Create service account') }}</button>
	</form>

	<div class="table-responsive">
		<table id="service-accounts" class="table table-sm">
			<thead><tr><th>{{ $__t('Account') }}</th><th>{{ $__t('Status') }}</th><th>{{ $__t('Actions') }}</th></tr></thead>
			<tbody>
			@foreach($accounts as $account)
			<tr>
				<td>#{{ $account['id'] }} · {{ $account['name'] }}</td>
				<td>{{ $account['revoked'] ? $__t('Revoked') : ($account['builtin_package'] === null ? $__t('Active') : $__t('Built-in')) }}</td>
				<td>
					@if(!$account['revoked'] && $account['builtin_package'] === null)
					<button class="btn btn-outline-danger btn-sm revoke-account" data-id="{{ $account['id'] }}">{{ $__t('Revoke account') }}</button>
					@endif
				</td>
			</tr>
			@endforeach
			</tbody>
		</table>
	</div>

	<h3>{{ $__t('Package versions') }}</h3>
	<p>{{ $__t('Publishing a version leaves existing credentials on their current version. Copy a version to edit its permissions.') }}</p>
	<div class="table-responsive">
		<table id="service-versions" class="table table-sm">
			<thead><tr><th>{{ $__t('Package') }}</th><th>{{ $__t('Version') }}</th><th>{{ $__t('Permissions') }}</th><th>{{ $__t('Actions') }}</th></tr></thead>
			<tbody>
			@foreach($versions as $v)
			<tr data-package="{{ $v['package'] }}" data-version="{{ $v['version'] }}">
				<td>{{ $v['package'] }}</td>
				<td>{{ $v['version'] }}</td>
				<td>
					<details><summary>{{ $__t('Show permissions') }} ({{ count($v['leaves']) }})</summary>
					@foreach($v['leaves'] as $leaf)
					<div>{{ $catalog[$leaf]['label'] ?? '' }} <code>{{ $leaf }}</code></div>
					@endforeach
					</details>
				</td>
				<td>
					<button class="btn btn-outline-primary btn-sm copy-version">{{ $__t('Copy') }}</button>
					@if($v['retired'])
					{{ $__t('Retired') }}
					@elseif($v['version'] !== 1 || !str_starts_with($v['package'], 'special-key/'))
					<button class="btn btn-outline-danger btn-sm retire-version">{{ $__t('Retire') }}</button>
					@endif
				</td>
			</tr>
			@endforeach
			</tbody>
		</table>
	</div>

	<form id="service-publish" class="mb-4">
		<label for="package-name">{{ $__t('Package name') }}</label>
		<input id="package-name" required class="form-control mb-2">
		@if($workloadReads)
		<div id="workload-reads" class="mb-2">
			<label for="workload-read">{{ $__t('Catalog reads available to a workload') }}</label>
			<div class="input-group">
				<select id="workload-read" class="custom-select">
					@foreach($workloadReads as $name => $label)
					<option value="{{ $name }}">{{ $label }} ({{ $name }})</option>
					@endforeach
				</select>
				<div class="input-group-append">
					<button type="button" id="add-workload-read" class="btn btn-outline-primary">{{ $__t('Add permission') }}</button>
				</div>
			</div>
		</div>
		@endif
		<label for="package-permissions">{{ $__t('Permissions') }}</label>
		<textarea id="package-permissions" required rows="3" class="form-control" aria-describedby="package-help" placeholder="LOCATIONS_READ, PRODUCTS_READ"></textarea>
		<small class="form-text text-muted mb-2" id="package-help">{{ $__t('Enter permission names separated by commas or line breaks. A bundle includes its current permissions. Built-in packages can only use their original permissions.') }}</small>
		<button class="btn btn-primary" type="submit">{{ $__t('Publish version') }}</button>
	</form>

	<h3>{{ $__t('Credentials') }}</h3>
	@if($canBind)
	<details class="mb-3">
		<summary>{{ $__t('Bind a Keycloak workload') }}</summary>
		<form id="service-bind" class="mt-2">
			<label for="service-account">{{ $__t('Service account') }}</label>
			<select id="service-account" required class="form-control mb-2">
				<option value="">{{ $__t('Select an account') }}</option>
				@foreach($accounts as $account)
				@if(!$account['revoked'] && $account['builtin_package'] === null)
				<option value="{{ $account['id'] }}">{{ $account['name'] }}</option>
				@endif
				@endforeach
			</select>
			<label for="service-client">{{ $__t('Keycloak client ID') }}</label>
			<input id="service-client" required maxlength="255" class="form-control mb-2">
			<label for="service-subject">{{ $__t('Service account subject') }}</label>
			<input id="service-subject" required maxlength="255" class="form-control mb-2">
			<label for="service-package">{{ $__t('Package version') }}</label>
			<select id="service-package" required class="form-control mb-2">
				<option value="">{{ $__t('Select a version') }}</option>
				@foreach($versions as $i => $v)
				@if(!$v['retired'] && $v['package'] !== 'special-key/calendar-sharing')
				<option value="{{ $i }}" data-package="{{ $v['package'] }}" data-version="{{ $v['version'] }}">{{ $v['package'] }} · {{ $v['version'] }}</option>
				@endif
				@endforeach
			</select>
			<div id="worker-field" hidden>
				<label for="service-worker">{{ $__t('Active label worker ID') }}</label>
				<input type="number" id="service-worker" min="1" class="form-control mb-2" disabled>
			</div>
			<button class="btn btn-primary" type="submit">{{ $__t('Bind credential') }}</button>
		</form>
	</details>
	@else
	<p>{{ $__t('Configure a Keycloak issuer to bind workload clients.') }}</p>
	@endif
	@if(count($credentials))
	<div class="table-responsive">
		<table id="service-credentials" class="table table-sm">
			<thead><tr><th>{{ $__t('Credential') }}</th><th>{{ $__t('Account') }}</th><th>{{ $__t('Package version') }}</th><th>{{ $__t('Actions') }}</th></tr></thead>
			<tbody>
			@foreach($credentials as $c)
			<tr>
				<td>#{{ $c['id'] }} · {{ $c['client_id'] ?? ($__t('API key') . ' #' . $c['api_key_id']) }}</td>
				<td>{{ $accounts[$c['service_account_id']]['name'] ?? ('#' . $c['service_account_id']) }}</td>
				<td>{{ $c['package'] }} · {{ $c['version'] }}</td>
				<td>
					@if($canExplain)
					<a class="btn btn-outline-primary btn-sm" href="{{ $U('/permission-sources/service/' . $c['id']) }}">{{ $__t('Explain access') }}</a>
					@endif
					@if($c['revoked'])
					{{ $__t('Revoked') }}
					@else
					<button class="btn btn-outline-danger btn-sm revoke-credential" data-id="{{ $c['id'] }}">{{ $__t('Revoke credential') }}</button>
					@endif
				</td>
			</tr>
			@endforeach
			</tbody>
		</table>
	</div>
	<h3>{{ $__t('Change a package assignment') }}</h3>
	<p>{{ $__t('Move one credential or reduce permissions for every credential on a version. Review the affected IDs before saving.') }}</p>
	<form id="service-move">
		<label for="move-source">{{ $__t('Credential or package version') }}</label>
		<select id="move-source" class="form-control mb-2" required>
			<option value="">{{ $__t('Select a credential or version') }}</option>
			@foreach($credentials as $c)
			@if(!$c['revoked'])
			<option value="credential-{{ $c['id'] }}" data-id="{{ $c['id'] }}" data-package="{{ $c['package'] }}" data-version="{{ $c['version'] }}">#{{ $c['id'] }} · {{ $c['package'] }} · {{ $c['version'] }}</option>
			@endif
			@endforeach
			@foreach($versions as $i => $v)
			@if(!$v['retired'])
			<option value="version-{{ $i }}" data-package="{{ $v['package'] }}" data-version="{{ $v['version'] }}">{{ $__t('All credentials') }} · {{ $v['package'] }} · {{ $v['version'] }}</option>
			@endif
			@endforeach
		</select>
		<label for="move-destination">{{ $__t('New package version') }}</label>
		<select id="move-destination" class="form-control mb-2" required>
			<option value="">{{ $__t('Select a version') }}</option>
			@foreach($versions as $i => $v)
			@if(!$v['retired'])
			<option value="{{ $i }}" data-package="{{ $v['package'] }}" data-version="{{ $v['version'] }}">{{ $v['package'] }} · {{ $v['version'] }}</option>
			@endif
			@endforeach
		</select>
		<button class="btn btn-primary" type="submit">{{ $__t('Preview changes') }}</button>
	</form>
	@else
	<p>{{ $__t('No credentials have been issued.') }}</p>
	@endif
</div>
@endsection
