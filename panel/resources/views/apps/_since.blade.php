{{-- Since when something runs: date and time, below it the duration (hh:mm:ss). Expects $since (Carbon or null). --}}
@if ($since)
    <x-time :value="$since" />
    <div class="small text-secondary font-monospace">{{ \App\Models\DockerApp::uptime($since) }}</div>
@else
    <span class="text-secondary">–</span>
@endif
