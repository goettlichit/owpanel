{{--
    Terminal of update.sh or a Mailcow restore (E-276), filled by
    resources/js/terminal.js. wire:ignore: Livewire renews the rest of the
    page every second and must leave it alone. Typing needs the right to
    update the server; everyone else only watches.
--}}
@php($types = ! $task->isFinished() && auth()->user()->can('upgrade', $task->server))
<div wire:ignore data-ow-terminal data-url="{{ route('tasks.terminal', $task) }}" @if ($types) data-answer-url="{{ route('tasks.answer', $task) }}" data-token="{{ csrf_token() }}" @endif
    data-texts="{{ json_encode(__('tasks.terminal.js'), JSON_UNESCAPED_UNICODE) }}">
    <div class="ow-terminal" data-ow-screen aria-label="{{ __('tasks.terminal.title') }}"></div>
    <div class="ow-terminal-bar">
        <div class="flex-fill small" data-ow-terminal-status role="status"></div>
        @if ($types)
            <div class="d-flex flex-wrap gap-2" data-ow-terminal-keys>
                <button type="button" class="btn btn-sm btn-outline-primary" data-ow-key="y">y</button>
                <button type="button" class="btn btn-sm btn-outline-primary" data-ow-key="n">n</button>
                <button type="button" class="btn btn-sm btn-outline-primary" data-ow-key="">Enter</button>
                <button type="button" class="btn btn-sm btn-outline-danger" data-ow-interrupt>{{ __('tasks.terminal.interrupt') }}</button>
            </div>
        @endif
    </div>
</div>
