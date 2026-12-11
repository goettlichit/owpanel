<?php

namespace App\Http\Controllers;

use App\Models\Alert;
use App\Models\InboxMessage;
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
        return view('messages.index', [
            'messages' => InboxMessage::where('user_id', $request->user()->getKey())
                ->latest('created_at')->latest('id')->paginate(30),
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
