<?php

namespace Tests\Feature\Scorekeeper;

use App\Models\Scorekeeper\GameTemplate;
use App\Models\Scorekeeper\Household;
use App\Models\Scorekeeper\ScoredGame;
use App\Models\User;
use App\Services\Scorekeeper\ScoreGameService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlayAgainTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->household = Household::create(['name' => 'H', 'owner_user_id' => $this->owner->id]);
        $this->household->members()->attach($this->owner->id, ['role' => 'owner']);
    }

    public function test_starts_a_fresh_game_with_the_same_players_in_the_same_order(): void
    {
        [$alice, $bob, $cara] = $this->players('Alice', 'Bob', 'Cara');
        $game = $this->finishedGame([
            ['name' => 'Alice', 'player_ids' => [$alice->id]],
            ['name' => 'Bob', 'player_ids' => [$bob->id]],
            ['name' => 'Cara', 'player_ids' => [$cara->id]],
        ]);
        // Rearranged during play: the new game follows the final order.
        $order = $game->competitors()->pluck('id')->all();
        $game->update(['is_complete' => false]);
        $this->actingAs($this->owner)->post(
            route('scorekeeper.games.competitors.reorder', $game),
            ['competitor_ids' => [$order[2], $order[0], $order[1]]],
        )->assertSessionHasNoErrors();
        $game->update(['is_complete' => true]);

        $response = $this->actingAs($this->owner)
            ->post(route('scorekeeper.games.play-again', $game), ['played_at' => '2027-01-01']);

        $new = $this->newestGame();
        $this->assertNotSame($game->id, $new->id);
        $response->assertRedirect(route('scorekeeper.games.show', $new));
        $this->assertSame(
            [[$cara->id], [$alice->id], [$bob->id]],
            $new->competitors->map(fn ($c) => $c->players->pluck('id')->all())->all(),
        );
        $this->assertFalse($new->is_complete);
        $this->assertNull($new->ended_at);
        $this->assertSame('2027-01-01', $new->started_at->toDateString());
        $this->assertSame($this->owner->id, $new->created_by_user_id);

        // Round 1 is ready and blank; the finished game keeps its score.
        $this->assertSame([1], $new->rounds->pluck('round_number')->all());
        $this->assertSame(0, $new->rounds->first()->scores()->count());
        $this->assertTrue($game->fresh()->is_complete);
        $this->assertSame(1, $game->rounds()->firstOrFail()->scores()->count());
    }

    public function test_keeps_teams_and_their_members(): void
    {
        [$a, $b, $c, $d] = $this->players('A', 'B', 'C', 'D');
        $game = $this->finishedGame([
            ['name' => 'Reds', 'player_ids' => [$a->id, $c->id]],
            ['name' => 'Blues', 'player_ids' => [$b->id, $d->id]],
        ], ['team_based' => true]);

        $this->playAgain($game)->assertSessionHasNoErrors();

        $new = $this->newestGame();
        $this->assertTrue($new->team_based);
        $this->assertSame(['Reds', 'Blues'], $new->competitors->pluck('name')->all());
        $this->assertEqualsCanonicalizing([$a->id, $c->id], $new->competitors[0]->players->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$b->id, $d->id], $new->competitors[1]->players->pluck('id')->all());
    }

    public function test_uses_the_finished_games_rules_even_if_the_template_changed_or_is_gone(): void
    {
        $game = $this->finishedTwoPlayerGame(['target_score' => 500, 'low_score_wins' => true, 'allow_self_scoring' => true]);

        $game->template->update(['name' => 'Renamed', 'target_score' => 50, 'low_score_wins' => false]);
        $this->playAgain($game)->assertSessionHasNoErrors();
        $this->assertSameRules($game, $this->newestGame());

        $game->template->delete();
        $this->playAgain($game->fresh())->assertSessionHasNoErrors();
        $this->assertSameRules($game, $this->newestGame());
        $this->assertSame(3, ScoredGame::count());
    }

    public function test_includes_one_off_guests_and_notifies_linked_players(): void
    {
        $member = User::factory()->create();
        $this->household->members()->attach($member->id, ['role' => 'member']);
        $linked = $this->household->players()->create(['name' => 'Mel', 'user_id' => $member->id]);
        $guest = $this->household->players()->create(['name' => 'Visitor', 'is_guest' => true]);
        $game = $this->finishedGame([
            ['name' => 'Mel', 'player_ids' => [$linked->id]],
            ['name' => 'Visitor', 'player_ids' => [$guest->id]],
        ]);

        $this->playAgain($game)->assertSessionHasNoErrors();

        $new = $this->newestGame();
        $this->assertSame(['Mel', 'Visitor'], $new->competitors->pluck('name')->all());
        $this->assertSame([$new->id], $member->notifications->pluck('data.game_id')->all());
    }

    public function test_leaves_out_deleted_players_and_needs_two_left(): void
    {
        [$alice, $bob, $cara] = $this->players('Alice', 'Bob', 'Cara');
        $game = $this->finishedGame([
            ['name' => 'Alice', 'player_ids' => [$alice->id]],
            ['name' => 'Bob', 'player_ids' => [$bob->id]],
            ['name' => 'Cara', 'player_ids' => [$cara->id]],
        ]);

        $bob->delete();
        $this->playAgain($game)->assertSessionHasNoErrors();
        $this->assertSame(['Alice', 'Cara'], $this->newestGame()->competitors->pluck('name')->all());

        $cara->delete();
        $this->playAgain($game)->assertSessionHasErrors('play_again');
        $this->assertSame(2, ScoredGame::count());
    }

    public function test_only_scorekeepers_can_play_again_and_only_once_finished(): void
    {
        $game = $this->finishedTwoPlayerGame();
        $guest = User::factory()->create();
        $this->household->members()->attach($guest->id, ['role' => 'guest']);

        foreach ([$guest, User::factory()->create()] as $user) {
            $this->actingAs($user)
                ->post(route('scorekeeper.games.play-again', $game))
                ->assertForbidden();
        }

        $game->update(['is_complete' => false]);
        $this->playAgain($game)->assertForbidden();
        $this->assertSame(1, ScoredGame::count());
    }

    private function playAgain(ScoredGame $game)
    {
        return $this->actingAs($this->owner)->post(route('scorekeeper.games.play-again', $game));
    }

    private function newestGame(): ScoredGame
    {
        return ScoredGame::latest('id')->firstOrFail();
    }

    private function players(string ...$names): array
    {
        return array_map(fn ($name) => $this->household->players()->create(['name' => $name]), $names);
    }

    private function finishedTwoPlayerGame(array $rules = []): ScoredGame
    {
        [$alice, $bob] = $this->players('Alice', 'Bob');

        return $this->finishedGame([
            ['name' => 'Alice', 'player_ids' => [$alice->id]],
            ['name' => 'Bob', 'player_ids' => [$bob->id]],
        ], $rules);
    }

    private function finishedGame(array $competitors, array $rules = []): ScoredGame
    {
        $template = GameTemplate::create([
            'name' => 'Cribbage', 'household_id' => $this->household->id, 'is_system' => false,
            'low_score_wins' => false, 'team_based' => false,
            'score_fields' => [['key' => 'score', 'label' => 'Score', 'counts_toward_total' => true]],
            ...$rules,
        ]);

        $service = app(ScoreGameService::class);
        $game = $service->startFromTemplate($this->household, $template, $competitors, $this->owner, '2026-12-25');
        $service->recordScores($game->rounds()->firstOrFail(), [
            $game->competitors()->firstOrFail()->id => ['score' => 10],
        ]);
        $service->complete($game);

        return $game;
    }

    private function assertSameRules(ScoredGame $expected, ScoredGame $actual): void
    {
        $rules = ['template_name_snapshot', 'base_game_type', 'target_score', 'low_score_wins',
            'max_rounds', 'score_fields', 'team_based', 'allow_self_scoring'];

        $this->assertEquals($expected->only($rules), $actual->only($rules));
    }
}
