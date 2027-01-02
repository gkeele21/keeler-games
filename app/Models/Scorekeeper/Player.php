<?php

namespace App\Models\Scorekeeper;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;

class Player extends Model
{
    use HasFactory;

    protected $fillable = ['household_id', 'name', 'user_id', 'is_guest'];

    protected function casts(): array
    {
        return ['is_guest' => 'boolean'];
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The game columns (or teams) this player has been part of.
     */
    public function competitors(): BelongsToMany
    {
        return $this->belongsToMany(
            ScoredGameCompetitor::class,
            'competitor_player',
            'player_id',
            'competitor_id',
        );
    }

    /**
     * Correct this player's name everywhere it shows. Individual games copy
     * the name onto their column when they start, so those copies change too,
     * finished games included. Team names are their own thing and stay put.
     */
    public function rename(string $name): void
    {
        DB::transaction(function () use ($name) {
            $this->update(['name' => $name]);

            ScoredGameCompetitor::query()
                ->whereIn('id', $this->competitors()
                    ->whereHas('scoredGame', fn ($game) => $game->where('team_based', false))
                    ->pluck('competitors.id'))
                ->update(['name' => $name]);
        });
    }
}
