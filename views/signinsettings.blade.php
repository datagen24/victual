@extends('layout.default')

@section('title', $__t('Sign-in through Keycloak'))

@php
$losing = array_filter($state['unlinked_users'], fn ($user) => !$user['keeps_password']);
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
		@if($state['required'] && $state['available'])
		<div class="alert alert-info">{{ $__t('Everyone has to sign in through Keycloak. Only administrators can log in with a Victual password.') }}</div>
		@elseif($state['required'])
		<div class="alert alert-warning">{{ $__t('Everyone would have to sign in through Keycloak, but signing in through it is not set up. All passwords work.') }}</div>
		@else
		<div class="alert alert-info">{{ $__t('Everyone can log in with a Victual password. Signing in through Keycloak is optional.') }}</div>
		@endif

		<p class="text-muted">{{ $__t('Administrators keep their password login, so that somebody can log in while Keycloak is down.') }}</p>

		@if(count($state['unlinked_users']) !== 0)
		<h4>{{ $__t('Users without a linked Keycloak account') }}</h4>
		<table id="unlinked-users-table"
			class="table table-sm table-striped">
			<thead>
				<tr>
					<th>{{ $__t('Username') }}</th>
					<th>{{ $__t('When Keycloak is required') }}</th>
				</tr>
			</thead>
			<tbody>
				@foreach($state['unlinked_users'] as $user)
				<tr>
					<td class="text-break"><a href="{{ $U('/user/' . $user['id'] . '/identities') }}">{{ $user['username'] }}</a></td>
					<td>{{ $user['keeps_password'] ? $__t('Keeps the password login') : $__t('Cannot log in') }}</td>
				</tr>
				@endforeach
			</tbody>
		</table>
		@else
		<p>{{ $__t('Every enabled user has a linked Keycloak account.') }}</p>
		@endif

		@if($state['required'])
		<button id="login-requirement-button"
			type="button"
			class="btn btn-danger"
			data-required="false">{{ $__t('Allow all passwords again') }}</button>
		@elseif($state['available'])
		<button id="login-requirement-button"
			type="button"
			class="btn btn-success"
			data-required="true"
			data-losing-access="{{ count($losing) }}">{{ $__t('Require Keycloak') }}</button>
		@else
		<p>{{ $__t('To require Keycloak, set up signing in through it first.') }}</p>
		@endif
	</div>
</div>
@stop
