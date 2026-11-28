<?php

namespace App\Notifications;

use App\Models\Scorekeeper\ScoredGame;
use App\Models\User;
use Illuminate\Notifications\Notification;

/**
 * "You've been added to a game" — stored in the database and surfaced as a
 * site-wide toast (see the gameInvites shared prop) until the person opens or
 * dismisses it.
 */
class AddedToScoredGame extends Notification
{
    public function __construct(
        private ScoredGame $game,
        private User $addedBy,
    ) {
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'game_id'        => $this->game->id,
            'game_name'      => $this->game->template_name_snapshot,
            'household_name' => $this->game->household?->name,
            'added_by'       => $this->addedBy->name,
        ];
    }
}
