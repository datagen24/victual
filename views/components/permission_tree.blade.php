<div id="permission-editor" class="mb-3">
	<p>{{ $__t('A bundle grants all the permissions it lists. You can grant a write without the reads its form needs. Select the write to see which reads are missing.') }}</p>
	<div class="form-row align-items-end mb-3">
		<div class="col-sm-7">
			<label for="permission-filter">{{ $__t('Find a feature, resource or permission') }}</label>
			<input type="search" id="permission-filter" class="form-control">
		</div>
		<div class="col-sm-5">
			<label><input type="checkbox" id="permission-granted"> {{ $__t('Show granted permissions only') }}</label>
		</div>
	</div>
	<p id="permission-count" role="status"></p>
	@foreach($permissionGroups as $feature => $resources)
	<details open class="permission-feature card mb-3">
		<summary class="card-header font-weight-bold">{{ $feature }}</summary>
		<div class="card-body py-0">
			@foreach($resources as $resource => $names)
			<section class="permission-resource my-3">
				<h4 class="h6 text-muted">{{ $resource }}</h4>
				@foreach($names as $name)
				@php $entry = $catalog[$name]; @endphp
				<div class="permission-item border-top py-2">
					<label class="mb-0">
						<input type="checkbox" class="permission-cb" data-perm-id="{{ $entry['id'] }}"
							data-parent-id="{{ $entry['parent'] }}" data-permission-name="{{ $name }}"
							data-direct="{{ in_array($entry['id'], $directIds, true) ? '1' : '0' }}"
							data-inherited="{{ empty($viaRoles[$name]) ? '0' : '1' }}"
							@if(!$canEdit) disabled @endif>
						<span class="permission-label">{{ $entry['label'] }}</span>
					</label>
					<small class="text-break text-muted ml-1">{{ $name }}</small>
					<span class="permission-direct badge badge-primary" hidden>{{ $__t('Direct') }}</span>
					@if(!empty($viaRoles[$name]))
					<small class="text-muted">{{ $__t('From roles: %s', $viaRoles[$name]) }}</small>
					@endif
					<small class="permission-parent text-muted"></small>
					@if($canEdit)
					<button type="button" class="permission-overlap btn btn-sm btn-link py-0" hidden></button>
					@endif
					@if($entry['includes'])
					<details class="permission-bundle ml-3">
						<summary>{{ $__t('All of these') }} ({{ count($entry['includes']) }})</summary>
						<ul class="small">
							@foreach($entry['includes'] as $child)
							<li>{{ $catalog[$child]['label'] }} <span class="text-muted text-break">{{ $child }}</span></li>
							@endforeach
						</ul>
					</details>
					@endif
					@if($entry['requires'])
					<div class="permission-requires ml-3 small">
						{{ $__t('Reads for this form') }}
						@foreach($entry['requires'] as $read)
						<span class="badge badge-light text-wrap" data-read="{{ $read }}">{{ $catalog[$read]['label'] }}</span>
						@endforeach
						@if($canEdit)
						<button type="button" class="permission-add-reads btn btn-sm btn-outline-primary ml-1" hidden>{{ $__t('Add missing reads') }}</button>
						@endif
					</div>
					@endif
				</div>
				@endforeach
			</section>
			@endforeach
		</div>
	</details>
	@endforeach
</div>
