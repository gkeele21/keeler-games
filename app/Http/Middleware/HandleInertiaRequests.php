<?php

namespace App\Http\Middleware;

use App\Notifications\AddedToScoredGame;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user(),
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                // PropOff join/guest flows
                'info' => fn () => $request->session()->get('info'),
                'magic_link' => fn () => $request->session()->get('magic_link'),
                'show_magic_link' => fn () => $request->session()->get('show_magic_link'),
                'step' => fn () => $request->session()->get('step'),
                'verifyEntry' => fn () => $request->session()->get('verifyEntry'),
            ],
            // "You've been added to a game" notices, shown as toasts until
            // opened or dismissed. Layouts poll just this prop.
            'gameInvites' => fn () => $request->user()
                ?->unreadNotifications()
                ->where('type', AddedToScoredGame::class)
                ->latest()
                ->limit(5)
                ->get()
                ->map(fn ($n) => [
                    'id'             => $n->id,
                    'game_name'      => $n->data['game_name'] ?? 'a game',
                    'household_name' => $n->data['household_name'] ?? null,
                    'added_by'       => $n->data['added_by'] ?? null,
                    'url'            => route('notifications.open', $n->id),
                ])
                ->values() ?? [],
            // Scorekeeper household switcher (band dropdown).
            'households' => fn () => $request->user()
                ?->households()
                ->orderBy('households.name')
                ->get(['households.id', 'households.name']) ?? [],
        ];
    }
}
