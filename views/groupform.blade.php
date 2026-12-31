@extends('layout.default')
@section('title', $__t('Group'))
@push('pageScripts')
<script src="{{ $U('/js/victual_permission_impact.js', true) }}"></script>
@endpush
@section('content')
<h2>@yield('title')</h2>
<p><a href="{{ $U('/groups') }}">{{ $__t('Groups') }}</a></p>
<form id="group-details" data-group-id="{{ $group['id'] ?? '' }}">
	<div class="form-group">
		<label for="group-name">{{ $__t('Name') }}</label>
		<input id="group-name" class="form-control" required value="{{ $group['name'] ?? '' }}" @if(!$canEdit) disabled @endif>
	</div>
	<div class="form-group">
		<label for="group-description">{{ $__t('Description') }}</label>
		<textarea id="group-description" class="form-control" @if(!$canEdit) disabled @endif>{{ $group['description'] ?? '' }}</textarea>
	</div>
	@if($canEdit)<button type="submit" class="btn btn-success">{{ $__t('Save group details') }}</button>@endif
</form>

@if($group !== null)
<hr>
<form id="group-members-form">
	<div class="form-group">
		<label for="group-members">{{ $__t('Members') }}</label>
		@if($group['managed'])
		<p id="group-members-help" class="form-text text-muted">{{ $__t('The identity provider manages this group’s membership.') }}</p>
		@endif
		<select id="group-members" class="form-control" multiple size="8" @if(!$canEditMembers) disabled @endif @if($group['managed']) aria-describedby="group-members-help" @endif>
			@foreach($users as $user)
			<option value="{{ $user->id }}" @if(in_array((int)$user->id, $group['members'], true)) selected @endif>{{ $user->username }}</option>
			@endforeach
		</select>
	</div>
	@if($canEditMembers)<button type="submit" class="btn btn-success">{{ $__t('Preview membership changes') }}</button>@endif
</form>

<hr>
<form id="group-roles-form">
	<div class="form-group">
		<label for="group-roles">{{ $__t('Roles') }}</label>
		<select id="group-roles" class="form-control" multiple size="8" @if(!$canEditRoles) disabled @endif>
			@foreach($roles as $role)
			<option value="{{ $role->id }}" @if(in_array((int)$role->id, $group['roles'], true)) selected @endif>{{ $role->name }}</option>
			@endforeach
		</select>
	</div>
	@if($canEditRoles)<button type="submit" class="btn btn-success">{{ $__t('Preview role changes') }}</button>@endif
</form>

@if($canDelete)
<hr>
<button id="group-delete" type="button" class="btn btn-danger">{{ $__t('Delete group') }}</button>
@endif
@endif
@endsection
