@php require_frontend_packages(['datatables']); @endphp

@extends('layout.default')

@section('title', $userentity->caption)

@section('content')
<div class="row">
	<div class="col">
		<div class="title-related-links">
			<h2 class="title mr-2 order-0">
				@yield('title')
			</h2>
			<h2 class="mb-0 mr-auto order-3 order-md-1 width-xs-sm-100">
				<span class="text-muted small">{{ $userentity->description }}</span>
			</h2>
			@include('components.list_collapse_toggles')
			<div class="related-links collapse d-md-flex order-2 width-xs-sm-100 m-1 mt-md-0 mb-md-0 float-right"
				id="related-links">
				@if($mayCreate)
				<a class="btn btn-primary responsive-button mr-1 show-as-dialog-link"
					href="{{ $U('/userobject/' . $userentity->name . '/new?embedded') }}">
					{{ $__t('Add') }}
				</a>
				@endif
				<a class="btn btn-outline-secondary d-print-none"
					href="{{ $U('/userfields?entity=' . 'userentity-' . $userentity->name) }}">
					{{ $__t('Configure fields') }}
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
		<table id="userobjects-table-{{$userentity->id}}"
			class="table table-sm table-striped nowrap w-100 userobjects-table">
			<thead>
				<tr>
					<th class="border-right d-print-none">
						<a class="text-muted change-table-columns-visibility-button"
							data-toggle="tooltip"
							title="{{ $__t('Table options') }}"
							data-table-selector="#userobjects-table-{{$userentity->id}}"
							href="#"><i class="fa-solid fa-eye"></i>
						</a>
					</th>

					@include('components.userfields_thead', array(
					'userfields' => $userfields
					))

				</tr>
			</thead>
			<tbody class="d-none">
				@foreach($userobjects as $userobject)
				<tr>
					<td class="fit-content border-right d-print-none">
						@if($mayUpdate)
						<a class="btn btn-info btn-sm show-as-dialog-link"
							href="{{ $U('/userobject/' . $userentity->name . '/') }}{{ $userobject->id }}?embedded"
							data-toggle="tooltip"
							title="{{ $__t('Edit this item') }}">
							<i class="fa-solid fa-edit"></i>
						</a>
						@endif
						@if($mayDelete)
						<a class="btn btn-danger btn-sm userobject-delete-button"
							href="#"
							data-userobject-id="{{ $userobject->id }}"
							data-toggle="tooltip"
							title="{{ $__t('Delete this item') }}">
							<i class="fa-solid fa-trash"></i>
						</a>
						@endif
					</td>

					@include('components.userfields_tbody', array(
					'userfields' => $userfields,
					'userfieldValues' => FindAllObjectsInArrayByPropertyValue($userfieldValues, 'object_id', $userobject->id)
					))

				</tr>
				@endforeach
			</tbody>
		</table>
	</div>
</div>
@stop
