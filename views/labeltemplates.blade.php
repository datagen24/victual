@extends('layout.default')

@section('title', $__t('Label templates'))
@section('viewJsName', 'labeltemplates')

@section('content')
@php
$configurationReads = \Victual\Controllers\Users\User::HasPermissions('LABEL_MEDIA_PROFILES_READ', 'LABEL_DRIVERS_READ', 'LABEL_ASSETS_READ');
$mayDesign = $configurationReads && \Victual\Controllers\Users\User::HasPermissions('LABEL_PRINTERS_READ');
@endphp
<div class="row">
	<div class="col">
		<h1>{{ $__t('Label templates') }}</h1>
		<p class="text-muted">
			{{ $__t('A template is a design. Printing pins a published version of it, so a change here affects new labels and never one that has already been queued or printed.') }}
		</p>

		@if($configurationReads && \Victual\Controllers\Users\User::HasPermissions('LABEL_TEMPLATES_CREATE'))
		<div class="form-inline mb-3">
			<input type="text"
				class="form-control mr-2"
				id="new-template-name"
				placeholder="{{ $__t('Name') }}">
			<select class="form-control mr-2" id="new-template-entity-kind">
				<option value="location">{{ $__t('Location') }}</option>
				<option value="product">{{ $__t('Product') }}</option>
				<option value="stock_entry">{{ $__t('Stock entry') }}</option>
				<option value="recipe">{{ $__t('Recipe') }}</option>
				<option value="chore">{{ $__t('Chore') }}</option>
				<option value="battery">{{ $__t('Battery') }}</option>
			</select>
			<button class="btn btn-success"
				id="create-template-button" data-design="{{ $mayDesign ? 1 : 0 }}">
				<i class="fa-solid fa-plus"></i>&nbsp;{{ $__t('Create a label template') }}
			</button>
		</div>

		@endif
		<div id="label-templates-message"
			role="status"
			aria-live="polite"></div>

		<table class="table table-sm table-striped w-100">
			<thead>
				<tr>
					<th></th>
					<th>{{ $__t('Name') }}</th>
					<th>{{ $__t('Entity kind') }}</th>
					<th>{{ $__t('Published versions') }}</th>
					<th>{{ $__t('Default version') }}</th>
				</tr>
			</thead>
			<tbody id="label-templates-rows">
				@foreach($templates as $template)
				<tr @if($template['archived_at'] !== null) class="text-muted" @endif>
					<td class="fit-content">
						@if($mayDesign)
						<a class="btn btn-info btn-sm"
							href="{{ $U('/labeltemplate/') }}{{ $template['id'] }}">
							<i class="fa-solid fa-edit"></i>&nbsp;{{ $__t('Design') }}
						</a>
						@endif
					</td>
					<td>{{ $template['name'] }}</td>
					<td>{{ $template['entity_kind'] }}</td>
					<td>{{ $template['version_count'] }}</td>
					<td>
						@if($template['default_version'] === null)
						<span class="text-warning">{{ $__t('None published yet') }}</span>
						@else
						{{ $template['default_version'] }}
						@endif
					</td>
				</tr>
				@endforeach
			</tbody>
		</table>
	</div>
</div>
@stop
