{{-- CPU and memory of a project or container (E-231); reads again while visible. --}}
<div @unless ($gone) wire:init="poll" wire:poll.5s.visible="poll" @endunless class="text-nowrap">
    @if ($gone || $usage === null || ($service !== null && $one === null))
        <span class="text-secondary" title="{{ __('apps.usage.waiting') }}">–</span>
    @elseif ($service !== null)
        <span class="small">{{ __('apps.usage.cpu', ['value' => \App\Support\Units::percent($one['cpu'])]) }}<span class="text-secondary mx-1">·</span>{{ __('apps.usage.memory', ['value' => \App\Support\Units::bytes($one['memory_bytes'])]) }}</span>
    @elseif ($perService)
        @forelse ($usage['services'] as $name => $values)
            <div class="small"><span class="font-monospace">{{ $name }}</span>: {{ __('apps.usage.cpu', ['value' => \App\Support\Units::percent($values['cpu'])]) }}<span class="text-secondary mx-1">·</span>{{ __('apps.usage.memory', ['value' => \App\Support\Units::bytes($values['memory_bytes'])]) }}</div>
        @empty
            <span class="text-secondary">–</span>
        @endforelse
    @elseif ($stacked)
        <div title="{{ __('apps.usage.cpu_title') }}">{{ __('apps.usage.cpu', ['value' => \App\Support\Units::percent($usage['cpu'])]) }}</div>
        <div title="{{ __('apps.usage.memory_title', ['percent' => \App\Support\Units::percent($usage['memory_percent'])]) }}">{{ __('apps.usage.memory', ['value' => \App\Support\Units::bytes($usage['memory_bytes'])]) }}</div>
    @else
        <span title="{{ __('apps.usage.cpu_title') }}">{{ __('apps.usage.cpu', ['value' => \App\Support\Units::percent($usage['cpu'])]) }}</span>
        <span class="text-secondary mx-1">·</span>
        <span title="{{ __('apps.usage.memory_title', ['percent' => \App\Support\Units::percent($usage['memory_percent'])]) }}">{{ __('apps.usage.memory', ['value' => \App\Support\Units::bytes($usage['memory_bytes'])]) }}</span>
    @endif
</div>
