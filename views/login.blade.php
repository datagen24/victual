@extends('layout.default')

@section('title', $__t('Login'))

@section('content')
<div class="row">
	<div class="col-lg-4 offset-lg-4 col-md-6 offset-md-3 col-12">
		<h2 class="text-center">@yield('title')</h2>

		<hr class="my-2">

		@if($offersProvider)
		@if($outcome === 'not_linked')
		<div class="alert alert-danger">
			{{ $__t('This Keycloak account is not linked to a user here.') }}
			@if($providerRequired)
			{{ $__t('Ask an administrator to link it.') }}
			@else
			{{ $__t('Log in with your Victual password and link it under Linked Keycloak accounts, or ask an administrator.') }}
			@endif
		</div>
		@elseif($outcome === 'disabled')
		<div class="alert alert-danger">{{ $__t('This account is disabled.') }}</div>
		@elseif($outcome === 'cancelled')
		<div class="alert alert-warning">{{ $__t('The sign-in was cancelled.') }}</div>
		@elseif($outcome === 'expired')
		<div class="alert alert-warning">{{ $__t('This sign-in is no longer valid. Start it again.') }}</div>
		@elseif($outcome === 'failed')
		<div class="alert alert-danger">{{ $__t('The sign-in failed. The server log has the reason.') }}</div>
		@elseif($outcome === 'unreachable')
		<div class="alert alert-danger">{{ $providerRequired ? $__t('Keycloak could not be reached. Administrators can log in with their password.') : $__t('Keycloak could not be reached. You can log in with your Victual password.') }}</div>
		@elseif($outcome === 'required')
		<div class="alert alert-warning">{{ $__t('This account cannot log in with a password. Sign in with Keycloak.') }}</div>
		@elseif($outcome === 'still_signed_in')
		<div class="alert alert-warning">{{ $__t('You are logged out of Victual. Keycloak could not be reached, so this browser may still be signed in there.') }}</div>
		@endif
		@endif

		<form method="post"
			action="{{ $U('/login') }}"
			id="login-form"
			novalidate>

			<div class="form-group">
				<label for="username">{{ $__t('Username') }}</label>
				<input type="text"
					class="form-control"
					required
					id="username"
					name="username">
			</div>


			<input type="hidden"
				id="password_base64"
				name="password_base64">
			<div class="form-group">
				<label for="password_input">{{ $__t('Password') }}</label>
				<input type="password"
					class="form-control"
					required
					id="password_input">
				<div id="login-error"
					class="form-text text-danger d-none"></div>
			</div>

			<div class="form-group mt-n2">
				<div class="custom-control custom-checkbox">
					<input type="checkbox"
						class="form-check-input custom-control-input"
						id="stay_logged_in"
						name="stay_logged_in">
					<label class="form-check-label custom-control-label"
						for="stay_logged_in">
						{{ $__t('Stay logged in permanently') }}
						<i class="fa-solid fa-question-circle text-muted"
							data-toggle="tooltip"
							data-trigger="hover click"
							title="{{ $__t('When not set, you will get logged out at latest after 30 days') }}"></i>
					</label>
				</div>
			</div>

			<button id="login-button"
				class="btn btn-success">{{ $__t('OK') }}</button>

			@if($offersProvider)
			@if($askAgain)
			<input type="hidden"
				name="ask_again"
				value="1">
			@endif
			{{-- Second in the form, so that Enter logs in with the password --}}
			<button id="provider-login-button"
				type="submit"
				class="btn btn-outline-dark"
				formaction="{{ $U('/oauth/login') }}"
				formnovalidate>{{ $__t('Sign in with Keycloak') }}</button>
			@if($providerRequired)
			<p class="form-text text-muted">{{ $__t('Only administrators can log in with a password here.') }}</p>
			@endif
			@endif

		</form>
	</div>
</div>
@stop
