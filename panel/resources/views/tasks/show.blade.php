<x-layouts.app :title="__('tasks.details.title').' · '.__('tasks.scripts.'.$task->script->value)">
    {{-- The menu of the website or server the task belongs to. --}}
    <x-slot:sidebar>
        @if ($task->site)
            @include('sites._site-menu', ['site' => $task->site])
        @else
            @include('servers._menu', ['server' => $task->server])
        @endif
    </x-slot:sidebar>

    @php($back = $task->backTarget())
    <x-page-header :title="__('tasks.scripts.'.$task->script->value)" :pretitle="__('tasks.details.title')">
        <x-slot:actions>
            <a href="{{ $back['url'] }}" class="btn btn-outline-primary">
                <x-icon name="arrow-left" class="me-1" />{{ $back['label'] }}
            </a>
        </x-slot:actions>
    </x-page-header>

    {{-- update.sh and the restore ask before they stop Mailcow; the answer goes into their terminal (E-216, E-218). --}}
    @if (in_array($task->script, [\App\Enums\ServerScript::MailcowUpdate, \App\Enums\ServerScript::MailcowRestore], true) && ! $task->isFinished())
        @can('upgrade', $task->server)
            <x-card :title="__('servers.updates.mailcow.answer_title')" class="mb-3">
                <p class="text-secondary small">{{ __('servers.updates.mailcow.answer_hint') }}</p>
                <form method="POST" action="{{ route('tasks.answer', $task) }}" class="d-flex flex-wrap gap-2 align-items-start" novalidate>
                    @csrf
                    <div class="flex-grow-1" style="min-width: 12rem">
                        <label class="visually-hidden" for="answer">{{ __('servers.updates.mailcow.answer') }}</label>
                        <input type="text" id="answer" name="answer" maxlength="200" autocomplete="off" autofocus
                            placeholder="{{ __('servers.updates.mailcow.answer_placeholder') }}"
                            @class(['form-control', 'font-monospace', 'is-invalid' => $errors->has('answer')])>
                        @error('answer')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <button type="submit" class="btn btn-primary">{{ __('servers.updates.mailcow.answer_send') }}</button>
                    <button type="submit" name="answer" value="y" class="btn btn-outline-primary">y</button>
                    <button type="submit" name="answer" value="n" class="btn btn-outline-secondary">n</button>
                </form>
            </x-card>
        @endcan
    @endif

    <livewire:task-log :task="$task" />
</x-layouts.app>
