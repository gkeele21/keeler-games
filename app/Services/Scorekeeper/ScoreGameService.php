<?php

namespace App\Services\Scorekeeper;

use App\Models\Scorekeeper\GameTemplate;
use App\Models\Scorekeeper\Household;
use App\Models\Scorekeeper\Round;
use App\Models\Scorekeeper\RoundScore;
use App\Models\Scorekeeper\ScoredGame;
use App\Models\User;
use App\Notifications\AddedToScoredGame;
use Illuminate\Support\Facades\DB;

class ScoreGameService
{
    /**
     * Start a game from a template, snapshotting its config (score fields,
     * team flag, scoring rules) so later template edits never rewrite this
     * game. Each competitor is a scoring column: one player for an individual
     * game, one team (with N players) for a team game.
     *
     * @param  array<int, array{name: string, player_ids: array<int>}>  $competitors
     */
    public function startFromTemplate(
        Household $household,
        GameTemplate $template,
        array $competitors,
        User $creator,
        ?string $playedAt = null,
        ?int $highestDouble = null,
        ?string $doublesOrder = null,
    ): ScoredGame {
        return $this->createGame([
            'household_id'           => $household->id,
            'game_template_id'       => $template->id,
            'template_name_snapshot' => $template->name,
            'base_game_type'         => $template->gameType?->name,
            'target_score'           => $template->target_score,
            'low_score_wins'         => $template->low_score_wins,
            'max_rounds'             => $template->max_rounds,
            // The template's dominoes settings are defaults; a game can differ.
            'highest_double'         => $template->highest_double === null
                ? null
                : $highestDouble ?? $template->highest_double,
            'doubles_order'          => $template->highest_double === null
                ? null
                : $doublesOrder ?? $template->doubles_order,
            'score_fields'           => $template->score_fields,
            'team_based'             => $template->team_based,
            'allow_self_scoring'     => (bool) $template->allow_self_scoring,
        ], $competitors, $creator, $playedAt);
    }

    /**
     * Start a fresh game with the same rules, players/teams and order as an
     * earlier one. The rules come from that game's own snapshot rather than
     * its template, which may have been edited or deleted since.
     *
     * @param  array<int, array{name: string, player_ids: array<int>}>  $competitors  see rematchCompetitors()
     */
    public function startRematch(
        ScoredGame $previous,
        array $competitors,
        User $creator,
        ?string $playedAt = null,
    ): ScoredGame {
        return $this->createGame($previous->only([
            'household_id',
            'game_template_id',
            'template_name_snapshot',
            'base_game_type',
            'target_score',
            'low_score_wins',
            'max_rounds',
            'highest_double',
            'doubles_order',
            'score_fields',
            'team_based',
            'allow_self_scoring',
        ]), $competitors, $creator, $playedAt);
    }

    /**
     * The players/teams of a game in column order, ready to start another one.
     * Columns whose players have all since been deleted from the roster are
     * left out, because nobody is there to play them.
     *
     * @return array<int, array{name: string, player_ids: array<int>}>
     */
    public function rematchCompetitors(ScoredGame $game): array
    {
        return $game->competitors()->with('players')->get()
            ->filter(fn ($c) => $c->players->isNotEmpty())
            ->map(fn ($c) => [
                // Individual columns follow the player's current name.
                'name'       => $game->team_based ? $c->name : $c->players->first()->name,
                'player_ids' => $c->players->pluck('id')->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * Who played the household's most recent game, in playing order, so the
     * New Game screen can offer the same group again. Null when there is no
     * earlier game or its players have all left the roster.
     *
     * @return array{team_based: bool, competitors: array<int, array{name: string, players: array<int, array{id: int, name: string}>}>}|null
     */
    public function lastGroup(Household $household): ?array
    {
        // Same "newest" as the games list: play date first, so recording an
        // old game doesn't make it the last one played.
        $game = $household->scoredGames()
            ->with('competitors.players')
            ->orderByDesc('started_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        $competitors = $game?->competitors
            ->filter(fn ($c) => $c->players->isNotEmpty())
            ->map(fn ($c) => [
                'name'    => $c->name,
                'players' => $c->players->map->only(['id', 'name'])->values()->all(),
            ])
            ->values()
            ->all();

        return $competitors
            ? ['team_based' => $game->team_based, 'competitors' => $competitors]
            : null;
    }

    /**
     * @param  array<string, mixed>  $config  the game's snapshotted identity and rules
     * @param  array<int, array{name: string, player_ids: array<int>}>  $competitors
     */
    private function createGame(array $config, array $competitors, User $creator, ?string $playedAt): ScoredGame
    {
        return DB::transaction(function () use ($config, $competitors, $creator, $playedAt) {
            $game = ScoredGame::create([
                ...$config,
                // Play date: backdatable so past game nights can be recorded.
                'started_at'         => $playedAt ? \Carbon\Carbon::parse($playedAt) : now(),
                'is_complete'        => false,
                'created_by_user_id' => $creator->id,
            ]);

            $order = 1;
            foreach ($competitors as $competitor) {
                $game->competitors()
                    ->create(['name' => $competitor['name'], 'display_order' => $order++])
                    ->players()
                    ->attach($competitor['player_ids']);
            }

            // Every game starts with round 1 ready for scoring.
            $this->addRound($game);

            return $game;
        });
    }

    /**
     * Tell the people behind these roster players that they've been added to
     * the game. Only accounts that belong to the household get one (anyone
     * else couldn't open the game), and never the person doing the adding.
     *
     * @param  array<int>  $playerIds
     */
    public function notifyAddedPlayers(ScoredGame $game, array $playerIds, User $addedBy): void
    {
        $userIds = $game->household->players()
            ->whereIn('players.id', $playerIds)
            ->whereNotNull('user_id')
            ->where('user_id', '!=', $addedBy->id)
            ->pluck('user_id');

        $game->household->members()
            ->whereIn('users.id', $userIds)
            ->get()
            ->each->notify(new AddedToScoredGame($game, $addedBy));
    }

    /**
     * @param  int|null  $double  the double picked for the round, in a dominoes
     *                            game where they're picked. In-order games work
     *                            out their own, and round 1 of a picked game is
     *                            created without one until the players choose.
     */
    public function addRound(ScoredGame $game, ?int $double = null): Round
    {
        $next = ($game->rounds()->max('round_number') ?? 0) + 1;

        return $game->rounds()->create([
            'round_number'    => $next,
            'starting_double' => $game->picksDoubles() ? $double : $this->nextDouble($game),
        ]);
    }

    /** The double an in-order dominoes game plays next; null when none is left. */
    private function nextDouble(ScoredGame $game): ?int
    {
        $unused = $game->unusedDoubles();
        if ($unused === []) {
            return null;
        }

        return $game->doubles_order === 'up' ? min($unused) : max($unused);
    }

    /**
     * Merge each competitor's submitted field values into a round. Only the
     * fields present in $byCompetitor are touched; a null value clears that
     * one field. Absent fields keep whatever is already stored, so two people
     * scoring the same round from different phones can't erase each other.
     *
     * @param  array<int, array<string, int|string|null>>  $byCompetitor  [competitorId => [fieldKey => value]]
     */
    public function recordScores(Round $round, array $byCompetitor): void
    {
        DB::transaction(function () use ($round, $byCompetitor) {
            foreach ($byCompetitor as $competitorId => $values) {
                // Merge into what's stored instead of replacing it. A save
                // carries only the cells that device edited, so any field it
                // left out has to keep the value another player may have
                // saved from their own phone seconds earlier. A field sent as
                // null is an explicit clear. The row lock stops two
                // simultaneous merges from losing one of the updates.
                $existing = RoundScore::where('round_id', $round->id)
                    ->where('competitor_id', (int) $competitorId)
                    ->lockForUpdate()
                    ->first();

                $merged = $existing?->values ?? [];
                foreach ($values as $key => $value) {
                    if ($value === null || $value === '') {
                        unset($merged[$key]);
                    } else {
                        $merged[$key] = (int) $value;
                    }
                }

                if ($existing) {
                    $existing->update(['values' => $merged]);

                    continue;
                }

                RoundScore::create([
                    'round_id'      => $round->id,
                    'competitor_id' => (int) $competitorId,
                    'values'        => $merged,
                ]);
            }
        });
    }

    /**
     * Running total per competitor — sums only score fields flagged
     * counts_toward_total.
     *
     * @return array<int, int>
     */
    public function totals(ScoredGame $game): array
    {
        $game->loadMissing(['competitors', 'rounds.scores']);
        $countingKeys = $this->countingKeys($game);

        $sums = [];
        foreach ($game->competitors as $competitor) {
            $sums[$competitor->id] = 0;
        }
        foreach ($game->rounds as $round) {
            foreach ($round->scores as $score) {
                $values = $score->values ?? [];
                foreach ($countingKeys as $key) {
                    $sums[$score->competitor_id] =
                        ($sums[$score->competitor_id] ?? 0) + (int) ($values[$key] ?? 0);
                }
            }
        }

        return $sums;
    }

    /**
     * Per-competitor, per-field running subtotal (all fields, for display).
     *
     * @return array<int, array<string, int>>
     */
    public function fieldSubtotals(ScoredGame $game): array
    {
        $game->loadMissing(['competitors', 'rounds.scores']);
        $keys = array_map(fn ($f) => $f['key'], $game->score_fields ?? []);

        $out = [];
        foreach ($game->competitors as $competitor) {
            $out[$competitor->id] = array_fill_keys($keys, 0);
        }
        foreach ($game->rounds as $round) {
            foreach ($round->scores as $score) {
                $values = $score->values ?? [];
                foreach ($keys as $key) {
                    $out[$score->competitor_id][$key] =
                        ($out[$score->competitor_id][$key] ?? 0) + (int) ($values[$key] ?? 0);
                }
            }
        }

        return $out;
    }

    /**
     * Competitors ranked best-first (respecting low_score_wins).
     *
     * @return array<int, array{competitor_id:int, name:string, total:int, rank:int}>
     */
    public function standings(ScoredGame $game): array
    {
        $totals = $this->totals($game);
        $competitors = $game->competitors->keyBy('id');

        $rows = [];
        foreach ($totals as $competitorId => $total) {
            $rows[] = [
                'competitor_id' => $competitorId,
                'name'          => $competitors[$competitorId]->name ?? '—',
                'total'         => $total,
            ];
        }

        usort($rows, fn ($a, $b) => $game->low_score_wins
            ? $a['total'] <=> $b['total']
            : $b['total'] <=> $a['total']);

        $rank = 0;
        $prev = null;
        foreach ($rows as $i => &$row) {
            if ($prev === null || $row['total'] !== $prev) {
                $rank = $i + 1;
            }
            $row['rank'] = $rank;
            $prev = $row['total'];
        }

        return $rows;
    }

    public function completionMet(ScoredGame $game): bool
    {
        $totals = $this->totals($game);

        if ($game->target_score !== null && count($totals) > 0 && max($totals) >= $game->target_score) {
            return true;
        }

        if ($game->max_rounds !== null && $game->rounds()->count() >= $game->max_rounds) {
            return true;
        }

        // Dominoes: every double has had its round.
        if ($game->usesDoubles() && $game->unusedDoubles() === []) {
            return true;
        }

        return false;
    }

    public function complete(ScoredGame $game): void
    {
        $game->update([
            'is_complete' => true,
            'ended_at'    => now(),
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function countingKeys(ScoredGame $game): array
    {
        return array_values(array_map(
            fn ($f) => $f['key'],
            array_filter(
                $game->score_fields ?? [],
                fn ($f) => $f['counts_toward_total'] ?? false,
            ),
        ));
    }

    /**
     * Scorecard display names: first name only — extended with just enough of
     * the last name (letter by letter) to tell same-named people apart.
     *
     * @param  \Illuminate\Support\Collection  $players
     * @return array<int, string>  [player_id => display name]
     */
    public function displayNames($players): array
    {
        $parsed = $players->unique('id')->map(function ($p) {
            $parts = preg_split('/\s+/', trim($p->name)) ?: [];
            $first = array_shift($parts) ?: $p->name;

            return ['id' => $p->id, 'first' => $first, 'last' => implode('', $parts)];
        })->values();

        $out = [];
        foreach ($parsed->groupBy(fn ($n) => mb_strtolower($n['first'])) as $group) {
            if ($group->count() === 1) {
                $out[$group->first()['id']] = $group->first()['first'];
                continue;
            }

            // Same first name: extend last-name prefixes together until the
            // group is unambiguous (or we run out of letters).
            $maxLen = $group->max(fn ($n) => mb_strlen($n['last']));
            $len = 1;
            while ($len < $maxLen) {
                $candidates = $group->map(
                    fn ($n) => mb_strtolower(mb_substr($n['last'], 0, $len)),
                );
                if ($candidates->unique()->count() === $group->count()) {
                    break;
                }
                $len++;
            }

            foreach ($group as $n) {
                $suffix = mb_substr($n['last'], 0, $len);
                $out[$n['id']] = $n['first'].($suffix !== '' ? ' '.$suffix : '');
            }
        }

        return $out;
    }
}
