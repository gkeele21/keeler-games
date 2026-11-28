<?php

namespace App\Http\Controllers;

use App\Models\Scorekeeper\ScoredGame;
use App\Notifications\AddedToScoredGame;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    /**
     * Follow a notice's link: mark it read, then go to what it's about.
     */
    public function open(Request $request, string $notification): RedirectResponse
    {
        $notice = $request->user()->notifications()->findOrFail($notification);
        $notice->markAsRead();

        if ($notice->type === AddedToScoredGame::class) {
            $gameId = $notice->data['game_id'] ?? null;

            return $gameId && ScoredGame::whereKey($gameId)->exists()
                ? redirect()->route('scorekeeper.games.show', $gameId)
                : redirect()->route('dashboard')->with('error', 'That game no longer exists.');
        }

        return redirect()->route('dashboard');
    }

    public function dismiss(Request $request, string $notification): RedirectResponse
    {
        $request->user()->notifications()->findOrFail($notification)->markAsRead();

        return back();
    }
}
