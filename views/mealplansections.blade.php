@php require_frontend_packages(['datatables']); @endphp

@extends('layout.default')

@section('title', $__t('Meal plan sections'))

@section('content')
<div class="row">
	<div class="col">
		<div class="title-related-links">
			<h2 class="title">@yield('title')</h2>
			@include('components.list_collapse_toggles')
			<div class="related-links collapse d-md-flex order-2 width-xs-sm-100"
				id="related-links">
				<a class="permission-MEAL_PLAN_SECTIONS_CREATE btn btn-primary responsive-button m-1 mt-md-0 mb-md-0 float-right show-as-dialog-link"
					href="{{ $U('/mealplansection/new?embedded') }}">
					{{ $__t('Add') }}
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
		<table id="mealplansections-table"
			class="table table-sm table-striped nowrap w-100">
			<thead>
				<tr>
					<th class="border-right"><a class="text-muted change-table-columns-visibility-button"
							data-toggle="tooltip"
							title="{{ $__t('Table options') }}"
							data-table-selector="#mealplansections-table"
							href="#"><i class="fa-solid fa-eye"></i></a>
					</th>
					<th>{{ $__t('Name') }}</th>
					<th>{{ $__t('Sort number') }}</th>
					<th>{{ $__t('Time') }}</th>
				</tr>
			</thead>
			<tbody class="d-none">
				@foreach($mealplanSections as $mealplanSection)
				<tr>
					<td class="fit-content border-right">
						<a class="permission-MEAL_PLAN_SECTIONS_UPDATE btn btn-info btn-sm show-as-dialog-link"
							href="{{ $U('/mealplansection/') }}{{ $mealplanSection->id }}?embedded"
							data-toggle="tooltip"
							title="{{ $__t('Edit this item') }}">
							<i class="fa-solid fa-edit"></i>
						</a>
						<a class="permission-MEAL_PLAN_SECTIONS_DELETE btn btn-danger btn-sm mealplansection-delete-button"
							href="#"
							data-mealplansection-id="{{ $mealplanSection->id }}"
							data-mealplansection-name="{{ $mealplanSection->name }}"
							data-toggle="tooltip"
							title="{{ $__t('Delete this item') }}">
							<i class="fa-solid fa-trash"></i>
						</a>
					</td>
					<td>
						{{ $mealplanSection->name }}
					</td>
					<td>
						{{ $mealplanSection->sort_number }}
					</td>
					<td>
						{{ $mealplanSection->time_info }}
					</td>
				</tr>
				@endforeach
			</tbody>
		</table>
	</div>
</div>
@stop
