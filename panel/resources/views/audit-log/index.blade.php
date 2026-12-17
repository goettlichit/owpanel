<x-layouts.app :title="__('audit.title')">
    <x-slot:sidebar>
        @include('system._menu')
    </x-slot:sidebar>

    <x-page-header :title="__('audit.title')" :pretitle="__('ui.nav.system')" />

    <x-card :flush="true" :title="__('audit.search.entries')">
        <x-slot:actions>
            <button type="button" @class(['btn', 'btn-sm', 'active' => $filtered]) data-bs-toggle="collapse" data-bs-target="#audit-search" aria-controls="audit-search" aria-expanded="{{ $filtered ? 'true' : 'false' }}">
                <i class="ti ti-search me-1" aria-hidden="true"></i>{{ __('audit.search.toggle') }}
            </button>
        </x-slot:actions>
        {{-- Folded away until needed; open while a search is active (E-252). --}}
        <div @class(['collapse', 'show' => $filtered]) id="audit-search">
            <div class="card-body border-bottom">
                <form method="GET" action="{{ route('audit-log.index') }}" role="search">
                    <div class="row g-3 align-items-end">
                        <div class="col-md-5">
                            <label class="form-label" for="audit-q">{{ __('audit.search.text') }}</label>
                            <input type="search" class="form-control" id="audit-q" name="q" value="{{ $filters['q'] }}" maxlength="100" placeholder="{{ __('audit.search.placeholder') }}">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="audit-action">{{ __('audit.search.action') }}</label>
                            <select class="form-select" id="audit-action" name="action">
                                <option value="">{{ __('audit.search.all') }}</option>
                                @foreach ($actions as $key => $label)
                                    <option value="{{ $key }}" @selected($filters['action'] === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label" for="audit-day">{{ __('audit.search.day') }}</label>
                            <input type="date" class="form-control" id="audit-day" name="day" value="{{ $filters['day'] }}">
                        </div>
                        <div class="col-md-2 d-flex gap-2">
                            <button type="submit" class="btn btn-primary flex-fill"><i class="ti ti-search me-1" aria-hidden="true"></i>{{ __('audit.search.submit') }}</button>
                            @if ($filtered)
                                <a href="{{ route('audit-log.index') }}" class="btn" title="{{ __('audit.search.reset') }}" aria-label="{{ __('audit.search.reset') }}"><i class="ti ti-x" aria-hidden="true"></i></a>
                            @endif
                        </div>
                    </div>
                    <div class="form-hint mt-2">{{ __('audit.search.hint') }}</div>
                </form>
            </div>
        </div>
        @if ($filtered)
            <div class="card-body border-bottom py-2 text-secondary small">{{ trans_choice('audit.search.results', $entries->total(), ['count' => $entries->total()]) }}</div>
        @endif
        @if ($entries->isEmpty())
            <div class="card-body text-secondary">{{ $filtered ? __('audit.search.none') : __('audit.empty') }}</div>
        @else
            <div class="table-responsive">
                <table class="table table-vcenter card-table">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('audit.columns.time') }}</th>
                            <th scope="col">{{ __('audit.columns.user') }}</th>
                            <th scope="col">{{ __('audit.columns.action') }}</th>
                            <th scope="col">{{ __('audit.columns.ip') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($entries as $entry)
                            <tr>
                                <td class="text-nowrap">
                                    <x-time :value="$entry->created_at" />
                                </td>
                                <td>
                                    @if ($entry->user)
                                        <div>{{ $entry->user->name }}</div>
                                        <div class="small text-secondary">{{ $entry->user->email }}</div>
                                    @elseif ($entry->api_token_id)
                                        <div>{{ __('audit.api_token', ['name' => $entry->apiToken?->name ?? ($entry->context['token_name'] ?? '–')]) }}</div>
                                        @unless ($entry->apiToken)
                                            <div class="small text-secondary">{{ __('audit.revoked_token') }}</div>
                                        @endunless
                                    @elseif ($entry->user_id)
                                        <span class="text-secondary">{{ __('audit.deleted_user') }}</span>
                                    @else
                                        <span class="text-secondary">–</span>
                                    @endif
                                </td>
                                <td>
                                    <a href="{{ route('audit-log.show', $entry) }}" class="text-reset" title="{{ __('audit.show.open') }}">
                                        <x-badge :tone="$entry->tone()">{{ \Illuminate\Support\Facades\Lang::has('audit.actions.'.$entry->action) ? __('audit.actions.'.$entry->action) : $entry->action }}</x-badge>
                                    </a>
                                </td>
                                <td class="text-secondary">{{ $entry->ip_address ?? '–' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($entries->hasPages())
                <div class="card-footer">{{ $entries->links() }}</div>
            @endif
        @endif
    </x-card>
</x-layouts.app>
