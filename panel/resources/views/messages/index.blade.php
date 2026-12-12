{{-- Nachrichten (E-253): all messages of the administrator, newest first. --}}
<x-layouts.app :title="__('inbox.title')">
    <x-page-header :title="__('inbox.title')" :pretitle="__('inbox.pretitle')">
        <x-slot:actions>
            <a href="{{ route('account.notifications') }}" class="btn btn-outline-primary"><x-icon name="adjustments" class="me-1" />{{ __('inbox.settings') }}</a>
            @if ($messages->contains(fn ($message) => $message->read_at === null))
                <form method="POST" action="{{ route('messages.read-all') }}" class="d-inline">
                    @csrf
                    <button type="submit" class="btn btn-primary"><x-icon name="checks" class="me-1" />{{ __('inbox.read_all') }}</button>
                </form>
            @endif
        </x-slot:actions>
    </x-page-header>

    {{-- Still open: these make the number on the app icon (E-119, E-257). --}}
    <x-card :flush="true" :title="__('inbox.open.title', ['count' => $open->count()])" class="mb-3">
        <div class="card-body border-bottom text-secondary small">{{ __('inbox.open.intro') }}</div>
        @if ($open->isEmpty())
            <div class="card-body text-secondary">{{ __('inbox.open.none') }}</div>
        @else
            <div class="list-group list-group-flush">
                @foreach ($open as $item)
                    <div class="list-group-item d-flex flex-wrap align-items-center gap-2">
                        <x-badge tone="warning">{{ __('inbox.open.badge') }}</x-badge>
                        <span class="flex-fill">{{ $item['title'] }}</span>
                        <span class="text-secondary small">{{ __('inbox.open.since', ['time' => $item['since']->diffForHumans()]) }}</span>
                        @if ($item['message'])
                            <a href="{{ route('messages.show', $item['message']) }}" class="btn btn-sm">{{ __('inbox.open.message') }}</a>
                        @endif
                        @if ($item['url'])
                            <a href="{{ $item['url'] }}" class="btn btn-sm btn-primary">{{ __('inbox.show.open') }}</a>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
    </x-card>

    <x-card :flush="true">
        <div class="card-body border-bottom text-secondary small">{{ __('inbox.intro') }}</div>
        @if ($messages->isEmpty())
            <div class="card-body text-secondary">{{ __('inbox.empty') }}</div>
        @else
            <div class="table-responsive">
                <table class="table table-vcenter card-table">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('inbox.columns.time') }}</th>
                            <th scope="col">{{ __('inbox.columns.message') }}</th>
                            <th scope="col" class="d-none d-md-table-cell">{{ __('inbox.columns.kind') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($messages as $entry)
                            @php($text = $entry->message())
                            <tr>
                                <td class="text-nowrap text-secondary"><x-time :value="$entry->created_at" /></td>
                                <td>
                                    <a href="{{ route('messages.show', $entry) }}" @class(['text-reset', 'fw-bold' => $entry->read_at === null])>{{ \App\Notify\MessageText::title($text) }}</a>
                                    @if ($entry->read_at === null)
                                        <x-badge tone="info" class="ms-1">{{ __('inbox.new') }}</x-badge>
                                    @endif
                                    @if ($entry->state === 'resolved')
                                        <x-badge tone="ok" class="ms-1">{{ __('inbox.resolved') }}</x-badge>
                                    @endif
                                </td>
                                <td class="d-none d-md-table-cell text-secondary">{{ \Illuminate\Support\Facades\Lang::has('notifications.events.'.$entry->event.'.label') ? __('notifications.events.'.$entry->event.'.label') : '–' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($messages->hasPages())
                <div class="card-footer">{{ $messages->links() }}</div>
            @endif
        @endif
    </x-card>
</x-layouts.app>
