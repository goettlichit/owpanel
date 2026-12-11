{{-- One message with its whole text and the link to the object (E-253). --}}
@php($text = $entry->message())
@php($body = \App\Notify\MessageText::body($text))
<x-layouts.app :title="\App\Notify\MessageText::title($text)">
    <x-page-header :title="\App\Notify\MessageText::title($text)" :pretitle="__('inbox.title')">
        <x-slot:actions>
            <a href="{{ route('messages.index') }}" class="btn btn-outline-primary"><x-icon name="arrow-left" class="me-1" />{{ __('inbox.show.back') }}</a>
            @if ($entry->panelUrl())
                <a href="{{ $entry->panelUrl() }}" class="btn btn-primary"><x-icon name="external-link" class="me-1" />{{ __('inbox.show.open') }}</a>
            @endif
        </x-slot:actions>
    </x-page-header>

    <x-card :accent="$entry->state === 'resolved' ? 'green' : 'blue'">
        @if ($body !== '' && ! str_ends_with($body, '_body'))
            <p class="mb-3" style="white-space: pre-line">{{ $body }}</p>
        @else
            <p class="mb-3 text-secondary">{{ __('inbox.show.no_text') }}</p>
        @endif
        <dl class="row mb-0">
            <dt class="col-sm-3">{{ __('inbox.show.time') }}</dt>
            <dd class="col-sm-9"><x-time :value="$entry->created_at" /></dd>
            <dt class="col-sm-3">{{ __('inbox.show.kind') }}</dt>
            <dd class="col-sm-9">
                {{ \Illuminate\Support\Facades\Lang::has('notifications.events.'.$entry->event.'.label') ? __('notifications.events.'.$entry->event.'.label') : '–' }}
                @if ($entry->state === 'resolved')
                    <x-badge tone="ok" class="ms-1">{{ __('inbox.resolved') }}</x-badge>
                @endif
            </dd>
            @if ($alert)
                <dt class="col-sm-3">{{ __('inbox.show.state') }}</dt>
                <dd class="col-sm-9 mb-0">
                    @if ($alert->isOpen())
                        <x-badge tone="warning">{{ __('inbox.show.still_open', ['time' => $alert->opened_at->copy()->setTimezone((string) config('owpanel.timezone'))->isoFormat('L LT')]) }}</x-badge>
                    @else
                        <x-badge tone="ok">{{ __('inbox.show.solved', ['time' => $alert->resolved_at->copy()->setTimezone((string) config('owpanel.timezone'))->isoFormat('L LT')]) }}</x-badge>
                    @endif
                </dd>
            @endif
        </dl>
    </x-card>
</x-layouts.app>
