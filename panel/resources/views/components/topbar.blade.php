{{--
    First header row (E-057): logo, "Open Web Panel", greeting, language and
    appearance. Shared by the main layout and the sign-in pages (E-066). The
    background spans the window, the content lines up with the centred page.
    :shadow="true" when no second row follows, so the shadow sits under it.
--}}
@props(['shadow' => false])
<header @class(['ow-topbar', 'ow-topbar-shadow' => $shadow, 'd-print-none'])>
    <div class="ow-bar">
        <a href="{{ route('dashboard') }}" class="ow-brand" aria-label="{{ __('ui.home') }}">
            <x-logo :size="52" />
            <span class="ow-brand-name">{{ __('ui.product_name') }}</span>
        </a>
        <div class="ow-topbar-end">
            @auth
                <p class="ow-greeting">{{ \App\Support\Greeting::for(auth()->user()) }}</p>
            @endauth
            <div class="d-flex gap-2">
                {{-- Only in the Home Screen app, which has no reload of its own (E-256). --}}
                <button type="button" class="btn ow-icon-button ow-standalone-only" data-ow-reload
                    aria-label="{{ __('ui.reload') }}" title="{{ __('ui.reload') }}">
                    <x-icon name="refresh" />
                </button>
                @if (auth()->user()?->isAdmin())
                    {{-- Nachrichten with the number of unread ones (E-253). --}}
                    @php($unread = \App\Models\InboxMessage::unreadCount(auth()->user()))
                    <a href="{{ route('messages.index') }}" class="btn ow-icon-button position-relative"
                        aria-label="{{ __('inbox.title') }}{{ $unread > 0 ? ': '.__('inbox.unread', ['count' => $unread]) : '' }}" title="{{ __('inbox.title') }}">
                        <x-icon name="bell" />
                        @if ($unread > 0)
                            <span class="badge bg-red text-red-fg badge-notification badge-pill">{{ $unread > 99 ? '99+' : $unread }}</span>
                        @endif
                    </a>
                @endif
                <x-language-switch />
                <x-theme-switch />
            </div>
        </div>
    </div>
</header>
