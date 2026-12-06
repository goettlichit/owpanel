{{-- Since when something runs: date and time, below it the running duration (hh:mm:ss). Expects $since (Carbon or null). --}}
@if ($since)
    <x-time :value="$since" />
    {{-- Counts on in the browser (data-ow-uptime); the text is the duration when the page loaded. --}}
    <div class="small text-secondary font-monospace" data-ow-uptime="{{ $since->toIso8601String() }}" data-ow-uptime-days="{{ __('apps.uptime_days') }}">{{ \App\Models\DockerApp::uptime($since) }}</div>
@else
    <span class="text-secondary">–</span>
@endif
