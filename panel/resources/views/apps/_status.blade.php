{{-- State of a Docker app as a badge. Expects $dockerApp. --}}
@php($tone = ['running' => 'ok', 'stopped' => 'neutral', 'deploying' => 'info', 'removing' => 'info', 'failed' => 'danger'][$dockerApp->status] ?? 'neutral')
<x-badge :tone="$tone">{{ __('apps.statuses.'.$dockerApp->status) }}</x-badge>
