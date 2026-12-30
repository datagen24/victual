@extends('layout.default')

@section('title', $isSelf ? $__t('Your linked Keycloak accounts') : $__t('Linked Keycloak accounts of %s', GetUserDisplayName($user)))

@section('content')
<script>
	Victual.EditObjectId = {{ $user->id }};
</script>

<div class="row">
	<div class="col">
		<h2 class="title">@yield('title')</h2>
	</div>
</div>

<hr class="my-2">

<div class="row">
	<div class="col-lg-8 col-12">
		@if($outcome === 'linked')
		<div class="alert alert-success">{{ $__t('The Keycloak account was linked.') }}</div>
		@elseif($outcome === 'already_linked')
		<div class="alert alert-info">{{ $__t('This Keycloak account was linked already.') }}</div>
		@elseif($outcome === 'taken')
		<div class="alert alert-danger">{{ $__t('This Keycloak account is linked to another user. Nothing was changed.') }}</div>
		@elseif($outcome === 'cancelled')
		<div class="alert alert-warning">{{ $__t('The sign-in was cancelled. Nothing was changed.') }}</div>
		@elseif($outcome === 'expired')
		<div class="alert alert-warning">{{ $__t('This link attempt is no longer valid. Start it again.') }}</div>
		@elseif($outcome === 'failed')
		<div class="alert alert-danger">{{ $__t('The Keycloak account could not be linked. The server log has the reason.') }}</div>
		@endif

		<p class="text-muted">{{ $__t('Whoever signs in with a linked Keycloak account is this user here, and so is an app they connect. Linking does not change the password or the permissions.') }}</p>

		@if(count($identities) === 0)
		<p>{{ $__t('No Keycloak account is linked.') }}</p>
		@else
		<table id="identities-table"
			class="table table-sm table-striped">
			<thead>
				<tr>
					<th>{{ $__t('Subject') }}</th>
					<th>{{ $__t('Linked') }}</th>
					<th></th>
				</tr>
			</thead>
			<tbody>
				@foreach($identities as $identity)
				<tr>
					<td class="text-break">
						{{ $identity['subject'] }}
						@if($identity['issuer'] !== VICTUAL_OAUTH_ISSUER)
						<br><small class="text-muted">{{ $__t('Not in use: from %s', $identity['issuer']) }}</small>
						@endif
					</td>
					<td>
						<time class="timeago"
							datetime="{{ $identity['created_at'] }}">{{ $identity['created_at'] }}</time>
					</td>
					<td class="text-right">
						@if(!$isSelf || $hasPassword)
						<button type="button"
							class="btn btn-danger btn-sm unlink-identity-button"
							data-identity-id="{{ $identity['id'] }}"
							aria-label="{{ $__t('Unlink') }}: {{ $identity['subject'] }}">{{ $__t('Unlink') }}</button>
						@endif
					</td>
				</tr>
				@endforeach
			</tbody>
		</table>
		@endif

		@if(!$isSelf)
		<form id="link-identity-form"
			novalidate>
			<div class="form-group">
				<label for="subject">{{ $__t('Keycloak subject') }}</label>
				<input type="text"
					class="form-control"
					required
					maxlength="255"
					autocomplete="off"
					spellcheck="false"
					id="subject"
					name="subject"
					aria-describedby="subject-help">
				<small id="subject-help"
					class="form-text text-muted">{{ $__t('The ID on the details page of the user in the Keycloak admin console') }}</small>
				<div class="invalid-feedback">{{ $__t('A subject is required') }}</div>
			</div>
			<button id="link-identity-button"
				class="btn btn-success">{{ $__t('Link Keycloak account') }}</button>
		</form>
		@elseif(!$hasPassword)
		<p>{{ $__t('Another administrator has to change your links, because you did not log in with a Victual password.') }}</p>
		@elseif($hasClient || count($identities) !== 0)
		<form id="link-identity-form"
			novalidate>
			<div class="form-group">
				<label for="current_password">{{ $__t('Current password') }}</label>
				<input type="password"
					class="form-control"
					required
					autocomplete="current-password"
					id="current_password"
					name="current_password"
					aria-describedby="current-password-help">
				<small id="current-password-help"
					class="form-text text-muted">{{ $__t('Your Victual password is required to change your links') }}</small>
			</div>
			@if($hasClient)
			<button id="link-identity-button"
				class="btn btn-success">{{ $__t('Link Keycloak account') }}</button>
			@endif
		</form>
		@endif

		@if($isSelf && $hasPassword && !$hasClient)
		<p class="mt-2">{{ $__t('Only an administrator can link your account on this installation.') }}</p>
		@endif
	</div>
</div>
@stop
