@extends('layout.default')

@section('title', $__t('Connected apps'))

@php
$scopeNames = [
	'victual:read.base' => $__t('View household data'),
	'victual:read.medications' => $__t('View medication records'),
	'victual:read.all' => $__t('View all household data, including medication records'),
	'victual:shopping' => $__t('Change shopping lists'),
	'victual:stock' => $__t('Book stock'),
	'victual:catalog' => $__t('Create and edit master data')
];
@endphp

@section('content')
<div class="row">
	<div class="col">
		<h2 class="title">@yield('title')</h2>
	</div>
</div>

<hr class="my-2">

<div class="row">
	<div class="col-lg-8 col-12">
		<p class="text-muted">{{ $__t('These apps act as you, with the access you approved when you signed in to Keycloak. An app chooses its own name, so check the address too.') }}</p>

		@if(count($apps) === 0)
		<p>{{ $__t('No app is connected.') }}</p>
		@else
		<table id="connected-apps-table"
			class="table table-sm table-striped">
			<thead>
				<tr>
					<th>{{ $__t('App') }}</th>
					<th>{{ $__t('Access used so far') }}</th>
					<th>{{ $__t('Last used') }}</th>
					<th></th>
				</tr>
			</thead>
			<tbody>
				@foreach($apps as $app)
				<tr>
					<td class="text-break">
						{{ $app['name'] ?? $app['client_id'] }}
						<br><small class="text-muted">{{ implode(', ', array_unique(array_map(fn ($uri) => parse_url($uri, PHP_URL_HOST), $app['redirect_uris']))) }}</small>
					</td>
					<td>{{ implode(', ', array_map(fn ($scope) => $scopeNames[$scope], $app['used_scopes'])) }}</td>
					<td>
						<time class="timeago"
							datetime="{{ $app['last_used_at'] }}">{{ $app['last_used_at'] }}</time>
					</td>
					<td class="text-right">
						<button type="button"
							class="btn btn-danger btn-sm revoke-app-button"
							data-grant-id="{{ $app['id'] }}"
							aria-label="{{ $__t('Disconnect') }}: {{ $app['name'] ?? $app['client_id'] }}">{{ $__t('Disconnect') }}</button>
					</td>
				</tr>
				@endforeach
			</tbody>
		</table>
		@endif
	</div>
</div>
@stop
