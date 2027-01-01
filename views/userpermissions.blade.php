@extends('layout.default')
@section('title', $__t('Permissions for user %s', GetUserDisplayName($user)))
@push('pageScripts')
<script src="{{ $U('/js/victual_permissions.js', true) }}"></script>
<script>Victual.EditObjectId = {{ $user->id }}; Victual.CanEditPermissions = @json($canEdit);</script>
@endpush
@section('content')
<h2>@yield('title')</h2>
@if($sourceIds !== null)
<nav aria-label="{{ $__t('Permission sources') }}" class="mb-3">
	<a class="btn btn-outline-primary btn-sm" href="{{ $U('/permission-sources/user/' . $user->id) }}">{{ $__t('Explain user access') }}</a>
	@foreach($sourceIds['key'] as $id)
	<a class="btn btn-outline-secondary btn-sm" href="{{ $U('/permission-sources/key/' . $id) }}">{{ $__t('API key #%s', $id) }}</a>
	@endforeach
	@foreach($sourceIds['oauth'] as $id)
	<a class="btn btn-outline-secondary btn-sm" href="{{ $U('/permission-sources/oauth/' . $id) }}">{{ $__t('OAuth grant #%s', $id) }}</a>
	@endforeach
</nav>
@endif
<form id="permissions-form">
	<label for="user-roles">{{ $__t('Roles') }}</label>
	<select id="user-roles" multiple class="form-control" @if(!$canSetRoles) disabled @endif>
		@foreach($roles as $role)
		<option value="{{ $role->id }}" @if(in_array((int)$role->id, $assignedIds)) selected @endif>{{ $role->name }}</option>
		@endforeach
	</select>
	@if($canSetRoles)<button id="roles-save" type="button" class="btn btn-primary my-2">{{ $__t('Save roles') }}</button>@endif
	<h3 class="mt-3">{{ $__t('Direct grants') }}</h3>
	<p>{{ $__t('Role permissions are inherited. Direct grants remain when a role is removed.') }}</p>
	@include('components.permission_tree')
	@if($canEdit)<button id="permission-save" type="button" class="btn btn-success">{{ $__t('Save permissions') }}</button>@endif
</form>
@endsection
