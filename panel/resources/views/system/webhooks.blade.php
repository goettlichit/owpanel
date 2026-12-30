<x-layouts.app :title="__('webhooks.title')">
    <x-slot:sidebar>
        @include('system._menu')
    </x-slot:sidebar>

    <x-page-header :title="__('webhooks.title')" :pretitle="__('api.title')" />

    <div class="row row-cards">
        {{-- A new secret, shown once (E-269). --}}
        @if ($plain)
            <div class="col-12">
                <x-card :title="__('webhooks.secret.new_title')" accent="orange">
                    <p>{{ __('webhooks.secret.new_text') }}</p>
                    <div class="d-flex align-items-center gap-2 mb-3">
                        <code class="fs-3 text-break" id="webhook-secret-plain">{{ $plain }}</code>
                        <x-copy-button :value="$plain" />
                    </div>
                    <div class="alert alert-warning mb-0">{{ __('webhooks.secret.new_once') }}</div>
                </x-card>
            </div>
        @endif

        <div class="col-lg-6">
            <form method="POST" action="{{ route('settings.api.webhooks.update') }}" novalidate>
                @csrf
                @method('PUT')
                <x-card :title="__('webhooks.target')" tone="warning">
                    <div class="mb-3">
                        <label class="form-label required" for="url">{{ __('webhooks.url') }}</label>
                        <input type="url" id="url" name="url" value="{{ old('url', $url) }}" maxlength="500" spellcheck="false" autocomplete="off" placeholder="https://example.com/hooks/owpanel.php"
                            @class(['form-control', 'is-invalid' => $errors->has('url')])>
                        @error('url')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <div class="form-hint">{{ __('webhooks.url_hint') }}</div>
                    </div>

                    <div>
                        <div class="form-label required">{{ __('webhooks.events_title') }}</div>
                        @foreach (\App\Webhooks\WebhookEvent::cases() as $event)
                            <label class="form-check">
                                <input type="checkbox" class="form-check-input" name="events[]" value="{{ $event->value }}" @checked(in_array($event->value, (array) old('events', $errors->any() ? [] : $events), true))>
                                <span class="form-check-label">{{ $event->label() }} <code class="small">{{ $event->value }}</code></span>
                            </label>
                        @endforeach
                        @error('events')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                        @error('events.*')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    </div>

                    <x-slot:footer>
                        <button type="submit" class="btn btn-warning"><x-icon name="device-floppy" class="me-1" />{{ __($configured ? 'webhooks.save' : 'webhooks.create') }}</button>
                    </x-slot:footer>
                </x-card>
            </form>
        </div>

        <div class="col-lg-6">
            <div class="row row-cards">
                <div class="col-12">
                    <x-card :title="__('webhooks.info_title')" tone="info">
                        <p>{{ __('webhooks.info_text') }}</p>
                        <p class="mb-0">{{ __('webhooks.info_retry') }}</p>
                    </x-card>
                </div>
                @if ($configured)
                    <div class="col-12">
                        <x-card :title="__('webhooks.manage')">
                            <p>{{ __('webhooks.test_hint') }}</p>
                            <form method="POST" action="{{ route('settings.api.webhooks.test') }}" class="mb-4">
                                @csrf
                                <button type="submit" class="btn btn-primary"><x-icon name="send" class="me-1" />{{ __('webhooks.test') }}</button>
                            </form>
                            <p>{{ __('webhooks.secret.renew_hint') }}</p>
                            <form method="POST" action="{{ route('settings.api.webhooks.secret') }}" class="mb-4">
                                @csrf
                                <button type="submit" class="btn btn-warning"><x-icon name="key" class="me-1" />{{ __('webhooks.secret.renew') }}</button>
                            </form>
                            <p>{{ __('webhooks.remove_hint') }}</p>
                            <form method="POST" action="{{ route('settings.api.webhooks.destroy') }}">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-outline-danger"><x-icon name="trash" class="me-1" />{{ __('webhooks.remove') }}</button>
                            </form>
                        </x-card>
                    </div>
                @endif
            </div>
        </div>

        {{-- Never the answer of the receiver, only its status. --}}
        <div class="col-12">
            <x-card :title="__('webhooks.log.title')" :flush="true">
                @if ($deliveries->isEmpty())
                    <div class="card-body text-secondary">{{ __('webhooks.log.empty') }}</div>
                @else
                    <div class="table-responsive">
                        <table class="table table-vcenter card-table">
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('webhooks.log.event') }}</th>
                                    <th scope="col">{{ __('webhooks.log.time') }}</th>
                                    <th scope="col">{{ __('webhooks.log.state') }}</th>
                                    <th scope="col">{{ __('webhooks.log.result') }}</th>
                                    <th scope="col">{{ __('webhooks.log.attempts') }}</th>
                                    <th scope="col" class="w-1"><span class="visually-hidden">{{ __('webhooks.log.actions') }}</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($deliveries as $delivery)
                                    <tr>
                                        <td>
                                            <code>{{ $delivery->type }}</code>
                                            @if ($delivery->subject())
                                                <div class="small text-secondary">{{ $delivery->subject() }}</div>
                                            @endif
                                        </td>
                                        <td><x-time :value="$delivery->created_at" /></td>
                                        <td>
                                            <x-badge :tone="['delivered' => 'ok', 'pending' => 'info', 'failed' => 'danger'][$delivery->status] ?? 'neutral'">{{ __('webhooks.states.'.$delivery->status) }}</x-badge>
                                            @if ($delivery->attempts > 0 && $delivery->next_attempt_at)
                                                <div class="small text-secondary">{{ __('webhooks.log.next') }} <x-time :value="$delivery->next_attempt_at" /></div>
                                            @endif
                                        </td>
                                        <td>
                                            @if ($delivery->last_attempt_at)
                                                {{ $delivery->error ? __('webhooks.errors.'.$delivery->error, ['status' => $delivery->http_status]) : 'HTTP '.$delivery->http_status }}
                                                <div class="small text-secondary">{{ $delivery->duration_ms }} ms</div>
                                            @else
                                                <span class="text-secondary">–</span>
                                            @endif
                                        </td>
                                        <td>{{ $delivery->attempts }}</td>
                                        <td>
                                            @if ($configured && $delivery->canResend())
                                                <form method="POST" action="{{ route('settings.api.webhooks.resend', $delivery) }}">
                                                    @csrf
                                                    <button type="submit" class="btn btn-sm btn-outline-secondary text-nowrap">{{ __('webhooks.resend') }}</button>
                                                </form>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-card>
        </div>
    </div>
</x-layouts.app>
