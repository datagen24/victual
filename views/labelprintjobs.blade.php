@extends('layout.default')
@section('title', $__t('Label print jobs'))
@section('content')
<h2>@yield('title')</h2>
@if(\Victual\Controllers\Users\User::HasPermissions('LABEL_WORKERS_READ', 'LABEL_PRINTERS_READ', 'LABEL_DRIVERS_READ'))
<a href="{{ $U('/labelprinters') }}">{{ $__t('Configure label printers') }}</a>
@endif
<p>{{ $__t('Jobs waiting for label rendering cannot be printed yet. A failed or uncertain attempt needs explicit review before another attempt is authorized.') }}</p>
<button id="label-jobs-refresh" class="btn btn-primary">{{ $__t('Refresh') }}</button>
<p id="label-jobs-error" role="alert"></p>
<table class="table table-striped mt-3">
 <thead><tr><th>{{ $__t('Job') }}</th><th>{{ $__t('Printer') }}</th><th>{{ $__t('State') }}</th><th>{{ $__t('Error') }}</th><th>{{ $__t('Reason it cannot be delivered') }}</th><th>{{ $__t('Last status age (seconds)') }}</th><th>{{ $__t('Action') }}</th></tr></thead>
 <tbody id="label-jobs-rows" data-authorize="{{ \Victual\Controllers\Users\User::HasPermissions('LABEL_WORKERS_UPDATE') ? 1 : 0 }}"></tbody>
</table>
@stop
