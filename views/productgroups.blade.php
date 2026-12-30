@php require_frontend_packages(['datatables']); @endphp

@extends('layout.default')

@section('title', $__t('Product groups'))

@section('content')
<div class="row">
	<div class="col">
		<div class="title-related-links">
			<h2 class="title">@yield('title')</h2>
			@include('components.list_collapse_toggles')
			<div class="related-links collapse d-md-flex order-2 width-xs-sm-100"
				id="related-links">
				<a class="btn btn-primary responsive-button permission-PRODUCT_GROUPS_CREATE show-as-dialog-link m-1 mt-md-0 mb-md-0 float-right"
					href="{{ $U('/productgroup/new?embedded') }}">
					{{ $__t('Add') }}
				</a>
				<a class="btn btn-outline-secondary m-1 mt-md-0 mb-md-0 float-right"
					href="{{ $U('/userfields?entity=product_groups') }}">
					{{ $__t('Configure userfields') }}
				</a>
			</div>
		</div>
	</div>
</div>

<hr class="my-2">

@include('components.list_filter_row', array(
	'searchGroupCssClasses' => 'mb-3'
))

<div class="row">
	<div class="col">
		<table id="productgroups-table"
			class="table table-sm table-striped nowrap w-100">
			<thead>
				<tr>
					<th class="border-right"><a class="text-muted change-table-columns-visibility-button"
							data-toggle="tooltip"
							title="{{ $__t('Table options') }}"
							data-table-selector="#productgroups-table"
							href="#"><i class="fa-solid fa-eye"></i></a>
					</th>
					<th>{{ $__t('Name') }}</th>
					<th>{{ $__t('Path') }}</th>
					<th>{{ $__t('Description') }}</th>
					<th>{{ $__t('Product count') }}</th>
					<th>{{ $__t('Min. stock amount') }}</th>

					@include('components.userfields_thead', array(
					'userfields' => $userfields
					))
				</tr>
			</thead>
			<tbody class="d-none">
				@foreach($productGroups as $productGroup)
				<tr class="@if($productGroup->active == 0) text-muted @endif">
					<td class="fit-content border-right">
						<a class="permission-PRODUCT_GROUPS_UPDATE btn btn-info btn-sm show-as-dialog-link"
							href="{{ $U('/productgroup/') }}{{ $productGroup->id }}?embedded"
							data-toggle="tooltip"
							title="{{ $__t('Edit this item') }}">
							<i class="fa-solid fa-edit"></i>
						</a>
						<a class="permission-PRODUCT_GROUPS_DELETE btn btn-danger btn-sm product-group-delete-button"
							href="#"
							data-group-id="{{ $productGroup->id }}"
							data-group-name="{{ $productGroup->name }}"
							data-toggle="tooltip"
							title="{{ $__t('Delete this item') }}">
							<i class="fa-solid fa-trash"></i>
						</a>
					</td>
					<td data-product-group-level="{{ $productGroup->level }}">
						{{ $productGroup->name }}
					</td>
					{{-- Where this group sits, spelled out. The name column stays the bare name,
					matching locations.blade.php's reasoning: it is what the delete confirmation
					and any future label action would key off. --}}
					<td>
						{{ $productGroup->path }}
					</td>
					<td>
						{{ $productGroup->description }}
					</td>
					<td>
						{{ count(FindAllObjectsInArrayByPropertyValue($products, 'product_group_id', $productGroup->id)) }}
						<a class="btn btn-link btn-sm text-body"
							href="{{ $U('/products?product-group=') . $productGroup->id }}">
							<i class="fa-solid fa-external-link-alt"></i>
						</a>
					</td>
					<td>
						<span class="locale-number locale-number-quantity-amount">{{ $productGroup->min_stock_amount }}</span>
					</td>

					@include('components.userfields_tbody', array(
					'userfields' => $userfields,
					'userfieldValues' => FindAllObjectsInArrayByPropertyValue($userfieldValues, 'object_id', $productGroup->id)
					))

				</tr>
				@endforeach
			</tbody>
		</table>
	</div>
</div>
@stop
