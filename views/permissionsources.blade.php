@extends('layout.default')
@section('title', $__t('Permission sources'))
@section('content')
@php
$subjects = [
	'user' => $__t('User #%s', $report['id']),
	'key' => $__t('API key #%s', $report['id']),
	'oauth' => $__t('OAuth grant #%s', $report['id']),
	'service' => $__t('Service credential #%s', $report['id'])
];
@endphp
<h2>@yield('title')</h2>
<h3>{{ $subjects[$report['kind']] }}</h3>
@if($report['owner_id'] !== null)
<a href="{{ $U('/user/' . $report['owner_id'] . '/permissions') }}">{{ $__t('Permissions for user #%s', $report['owner_id']) }}</a>
@else
<a href="{{ $U('/services') }}">{{ $__t('Service accounts') }}</a>
@endif
@if($report['kind'] === 'oauth')
<p>{{ $__t('This report covers scopes the app has used within the current grant. A single token may have fewer scopes.') }}</p>
@endif
@if($report['read_only'])
<p class="alert alert-info">{{ $__t('Read-only access. This credential cannot write, even when the owner has a write permission.') }}</p>
@endif
@if(empty($report['leaves']))
<p>{{ $__t('No permissions to show.') }}</p>
@else
<p>{{ $__t('Each row lists every source of a permission. Removing one source leaves the others in effect.') }}</p>
<div class="table-responsive">
	<table class="table table-sm table-striped" id="permission-sources">
		<thead><tr>
			<th scope="col">{{ $__t('Permission') }}</th>
			<th scope="col">{{ $__t('Access') }}</th>
			<th scope="col">{{ $__t('Granted through') }}</th>
		</tr></thead>
		<tbody>
		@foreach($report['leaves'] as $leaf)
		<tr>
			<th scope="row">
				{{ $catalog[$leaf['permission']]['label'] ?? $leaf['permission'] }}
				<small class="d-block text-muted text-break">{{ $leaf['permission'] }}</small>
			</th>
			<td>
				@if($leaf['effective'])
				<span class="badge badge-success">{{ $__t('Granted') }}</span>
				@else
				<span class="badge badge-secondary">{{ $__t('Ineffective') }}</span>
				{{ $__t($leaf['reason']) }}
				@endif
			</td>
			<td>
				<ul class="list-unstyled mb-0">
				@foreach($leaf['sources'] as $source)
					<li>
						@if($source['type'] === 'group')
						{{ $__t('Group %s through role %s', $source['group'], $source['name']) }}
						@elseif($source['type'] === 'role')
						{{ $__t('Role %s', $source['name']) }}
						@elseif($source['type'] === 'direct')
						{{ $__t('Direct grant') }}
						@elseif($source['type'] === 'package')
						{{ $__t('Package %s', $source['name']) }}
						@elseif($source['type'] === 'key')
						{{ $__t('Key type %s', $source['name']) }}
						@else
						{{ $__t('Scope %s', $source['name']) }}
						@endif
						@if($source['grant'] !== $leaf['permission'])
						· {{ $catalog[$source['grant']]['label'] ?? $source['grant'] }} ({{ $source['grant'] }})
						@endif
					</li>
				@endforeach
				</ul>
			</td>
		</tr>
		@endforeach
		</tbody>
	</table>
</div>
@endif
@endsection
