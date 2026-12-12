<?php

namespace App\Http\Controllers;

use App\Models\Alert;
use App\Models\InboxMessage;
use App\Notify\MessageText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Nachrichten (E-253): every message an administrator got by mail or push,
 * with its whole text and the link to the object. Each administrator sees
 * only his own messages.
 */
class MessageController extends Controller
{
    public function index(Request $request): View
    {
        // What is still open: the number on the app icon (E-119, E-257).
        $open = Alert::whereNull('resolved_at')->orderBy('opened_at')->get()->map(function (Alert $alert) use ($request): array {
            $event = $alert->event->value;
            $data = is_array($alert->data) ? $alert->data : [];
            $url = is_string($data['url'] ?? null) ? $data['url'] : null;
            $base = rtrim(url('/'), '/').'/';

            return [
                'title' => MessageText::title(['event' => $event, 'state' => 'raised', 'key' => $alert->key, 'params' => (array) ($data['params'] ?? []), 'url' => $url]),
                'since' => $alert->opened_at,
                'message' => InboxMessage::where('user_id', $request->user()->getKey())->where('key', $alert->key)->latest('created_at')->first(),
                'url' => $url !== null && str_starts_with($url, $base) ? $url : null,
            ];
        });

        return view('messages.index', [
            'messages' => InboxMessage::where('user_id', $request->user()->getKey())
                ->latest('created_at')->latest('id')->paginate(30),
            'open' => $open,
        ]);
    }

    public function show(Request $request, string $message): View
    {
        $entry = InboxMessage::where('user_id', $request->user()->getKey())->findOrFail($message);
        if ($entry->read_at === null) {
            $entry->forceFill(['read_at' => now()])->save();
        }
        $alert = Alert::firstWhere('key', $entry->key);

        return view('messages.show', [
            'entry' => $entry,
            // Whether the problem is still there, for messages of a problem.
            'alert' => $entry->state === 'raised' ? $alert : null,
        ]);
    }

    public function readAll(Request $request): RedirectResponse
    {
        InboxMessage::where('user_id', $request->user()->getKey())->whereNull('read_at')->update(['read_at' => now()]);

        return redirect()->route('messages.index')->with('status', __('inbox.all_read'));
    }
}
