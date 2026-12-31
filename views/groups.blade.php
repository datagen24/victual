@php require_frontend_packages(['datatables']); @endphp
@extends('layout.default')
@section('title', $__t('Groups'))
@section('content')
<h2>@yield('title')</h2>
@if($canCreate)<a class="btn btn-primary" href="{{ $U('/group/new') }}">{{ $__t('Add') }}</a>@endif
@include('components.list_filter_row', ['showDisabled' => false])
<table id="groups-table" class="table table-striped">
	<thead><tr><th></th><th>{{ $__t('Name') }}</th><th>{{ $__t('Description') }}</th><th>{{ $__t('Membership source') }}</th></tr></thead>
	<tbody class="d-none">
	@foreach($groups as $group)
	<tr>
		<td>
			@if($canOpen)<a class="btn btn-info btn-sm" href="{{ $U('/group/' . $group['id']) }}" aria-label="{{ $__t('Group') }} {{ $group['name'] }}">{{ $__t('Details') }}</a>@endif
		</td>
		<td>{{ $group['name'] }}</td>
		<td>{{ $group['description'] }}</td>
		<td>{{ $group['managed'] ? $__t('Provider-managed') : $__t('Manual') }}</td>
	</tr>
	@endforeach
	</tbody>
</table>
@endsection
