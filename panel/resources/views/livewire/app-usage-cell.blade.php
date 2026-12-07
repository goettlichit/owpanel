{{-- CPU and memory of a project (E-231); reads again while visible. --}}
<div wire:init="poll" wire:poll.5s.visible="poll" class="text-nowrap">
    @if ($usage === null)
        <span class="text-secondary" title="{{ __('apps.usage.waiting') }}">–</span>
    @else
        <span title="{{ __('apps.usage.cpu_title') }}">{{ __('apps.usage.cpu', ['value' => \App\Support\Units::percent($usage['cpu'])]) }}</span>
        <span class="text-secondary mx-1">·</span>
        <span title="{{ __('apps.usage.memory_title', ['percent' => \App\Support\Units::percent($usage['memory_percent'])]) }}">{{ __('apps.usage.memory', ['value' => \App\Support\Units::bytes($usage['memory_bytes'])]) }}</span>
        @if ($detailed && $usage['services'] !== [])
            <ul class="list-unstyled small text-secondary mb-0 mt-1">
                @foreach ($usage['services'] as $service => $values)
                    <li><span class="font-monospace">{{ $service }}</span>: {{ __('apps.usage.cpu', ['value' => \App\Support\Units::percent($values['cpu'])]) }} · {{ __('apps.usage.memory', ['value' => \App\Support\Units::bytes($values['memory_bytes'])]) }}</li>
                @endforeach
            </ul>
        @endif
    @endif
</div>
