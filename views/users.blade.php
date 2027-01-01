@php require_frontend_packages(['datatables']); @endphp

@extends('layout.default')

@section('title', $__t('Users'))

@section('content')
<div class="row">
	<div class="col">
		<div class="title-related-links">
			<h2 class="title">@yield('title')</h2>
			@if(\Victual\Controllers\Users\User::HasPermissions('ROLES_READ'))
			<a class="btn btn-outline-secondary" href="{{ $U('/roles') }}">{{ $__t('Roles') }}</a>
			@endif
			@if(\Victual\Controllers\Users\User::HasPermissions(\Victual\Controllers\Users\User::PERMISSION_GROUPS_READ))
			<a class="btn btn-outline-secondary" href="{{ $U('/groups') }}">{{ $__t('Groups') }}</a>
			@endif
			@include('components.list_collapse_toggles')
			<div class="related-links collapse d-md-flex order-2 width-xs-sm-100 m-1 mt-md-0 mb-md-0 float-right"
				id="related-links">
				@if($canCreate && !defined('VICTUAL_EXTERNALLY_MANAGED_AUTHENTICATION'))
				<a class="btn btn-primary responsive-button"
					href="{{ $U('/user/new') }}">
					{{ $__t('Add') }}
				</a>
				@endif
				@if($canCreateAgent)
				<a class="btn btn-outline-primary m-1 mt-md-0 mb-md-0" href="{{ $U('/user/new?kind=agent') }}">{{ $__t('Add agent') }}</a>
				@endif
				<a class="btn btn-outline-secondary m-1 mt-md-0 mb-md-0 float-right"
					href="{{ $U('/userfields?entity=users') }}">
					{{ $__t('Configure userfields') }}
				</a>
			</div>
		</div>
	</div>
</div>

<hr class="my-2">

@include('components.list_filter_row', array(
	'showDisabled' => false
))

<div class="row">
	<div class="col">
		<table id="users-table"
			class="table table-sm table-striped nowrap w-100">
			<thead>
				<tr>
					<th class="border-right"><a class="text-muted change-table-columns-visibility-button"
							data-toggle="tooltip"
							title="{{ $__t('Table options') }}"
							data-table-selector="#users-table"
							href="#"><i class="fa-solid fa-eye"></i></a>
					</th>
					<th>{{ $__t('Username') }}</th>
					<th>{{ $__t('First name') }}</th>
					<th>{{ $__t('Last name') }}</th>
					<th>{{ $__t('Roles') }}</th>

					@include('components.userfields_thead', array(
					'userfields' => $userfields
					))
				</tr>
			</thead>
			<tbody class="d-none">
				@foreach($users as $user)
				<tr>
					<td class="fit-content border-right">
						@if($user->id == VICTUAL_USER_ID ? $canEditSelf : $canEdit)
						<a class="btn btn-info btn-sm"
							href="{{ $U('/user/') }}{{ $user->id }}"
							data-toggle="tooltip"
							title="{{ $__t('Edit this item') }}">
							<i class="fa-solid fa-edit"></i>
						</a>
						@endif
						@if($canReadGrants && !VICTUAL_IS_EMBEDDED_INSTALL && !VICTUAL_DISABLE_AUTH)
						<a class="btn btn-info btn-sm"
							href="{{ $U('/user/' . $user->id . '/permissions') }}"
							data-toggle="tooltip"
							title="{{ $__t('Configure user permissions') }}"
							aria-label="{{ $__t('Roles') }}: {{ $user->username }}">
							<i class="fa-solid fa-lock"></i>
							{{ $__t('Roles') }}
						</a>
						@endif
						@if($canDelete)
						<a class="btn btn-danger btn-sm user-delete-button @if($user->id == VICTUAL_USER_ID) disabled @endif"
							href="#"
							data-user-id="{{ $user->id }}"
							data-user-username="{{ $user->username }}"
							data-toggle="tooltip"
							title="{{ $__t('Delete this item') }}">
							<i class="fa-solid fa-trash"></i>
						</a>
						@endif
					</td>
					<td>
						{{ $user->username }}
						@if($user->kind === 'agent')
						<span class="badge badge-info">{{ $__t('Agent') }}</span>
						<small class="d-block">{{ $__t('Accountable administrator: %s', $usernames[$user->administrator_id]) }}</small>
						@endif
						@if($user->disabled_at !== null)
						<span class="badge badge-secondary">{{ $__t('Disabled') }}</span>
						@endif
					</td>
					<td>
						{{ $user->first_name }}
					</td>
					<td>
						{{ $user->last_name }}
					</td>
					<td>
						@if($rolesService)
						@foreach($rolesService->GetUserRoles((int)$user->id) as $role)
						{{ $role->name }}@if(!$loop->last), @endif
						@endforeach
						@endif
					</td>

					@include('components.userfields_tbody', array(
					'userfields' => $userfields,
					'userfieldValues' => FindAllObjectsInArrayByPropertyValue($userfieldValues, 'object_id', $user->id)
					))
				</tr>
				@endforeach
			</tbody>
		</table>
	</div>
</div>
@stop
