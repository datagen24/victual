@extends('layout.default')
@section('title', $__t('Role'))
@push('pageScripts')
<script src="{{ $U('/js/victual_permissions.js', true) }}"></script>
<script src="{{ $U('/js/victual_permission_impact.js', true) }}"></script>
<script>Victual.EditObjectId = @json($role === null ? null : (int)$role->id); Victual.CanEditRole = @json($canEditRole); Victual.CanEditPermissions = @json($canEdit); Victual.CanPreviewPermissions = @json($canPreviewPermissions);</script>
@endpush
@section('content')
<h2>@yield('title')</h2>
<form id="role-form">
	<label for="role-name">{{ $__t('Name') }}</label>
	<input id="role-name" class="form-control" required value="{{ $role->name ?? '' }}" @if(!$canEditRole) disabled @endif>
	<label for="role-code">{{ $__t('Code') }}</label>
	<input id="role-code" class="form-control" required pattern="[A-Z][A-Z0-9_]{0,63}" value="{{ $role->code ?? '' }}" @if($role !== null || !$canEditRole) disabled @endif>
	<label for="role-description">{{ $__t('Description') }}</label>
	<textarea id="role-description" class="form-control" @if(!$canEditRole) disabled @endif>{{ $role->description ?? '' }}</textarea>
	@if($showGrants)
	<h3 class="mt-3">{{ $__t('Role permissions') }}</h3>
	@include('components.permission_tree')
	@endif
	@if($canEditRole || $canEdit)<button id="role-save" type="button" class="btn btn-success">{{ $__t('Save') }}</button>@endif
</form>
@endsection
