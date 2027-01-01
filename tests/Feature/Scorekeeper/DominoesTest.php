<?php

namespace Tests\Feature\Scorekeeper;

use App\Models\Scorekeeper\GameTemplate;
use App\Models\Scorekeeper\Household;
use App\Models\Scorekeeper\ScoredGame;
use App\Models\User;
use App\Services\Scorekeeper\ScoreGameService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DominoesTest extends TestCase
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

    public function test_every_household_gets_a_ready_made_dominoes_template(): void
    {
        $template = GameTemplate::where('is_system', true)->where('name', 'Dominoes')->firstOrFail();

        $this->assertSame(12, $template->highest_double);
        $this->assertSame('down', $template->doubles_order);
        $this->assertTrue($template->low_score_wins);

        $players = collect(['A', 'B'])->map(fn ($n) => $this->household->players()->create(['name' => $n])->id);
        $this->actingAs($this->owner)->post(
            route('scorekeeper.households.games.store', $this->household),
            ['game_template_id' => $template->id, 'player_ids' => $players->all()],
        )->assertSessionHasNoErrors();

        $game = ScoredGame::firstOrFail();
        $this->assertSame('Dominoes', $game->base_game_type);
        $this->assertSame([12], $this->doubles($game));
    }

    public function test_the_set_and_order_can_be_chosen_when_starting_a_game(): void
    {
        $dominoes = GameTemplate::where('is_system', true)->where('name', 'Dominoes')->firstOrFail();
        $ids = collect(['A', 'B'])->map(fn ($n) => $this->household->players()->create(['name' => $n])->id)->all();
        $start = fn (GameTemplate $t, int $highest, string $order = 'up') => $this->actingAs($this->owner)->post(
            route('scorekeeper.households.games.store', $this->household),
            ['game_template_id' => $t->id, 'player_ids' => $ids, 'highest_double' => $highest, 'doubles_order' => $order],
        );

        $start($dominoes, 16)->assertSessionHasErrors('highest_double');
        $start($dominoes, 15, 'sideways')->assertSessionHasErrors('doubles_order');
        $start($dominoes, 15)->assertSessionHasNoErrors();

        $game = ScoredGame::firstOrFail();
        $this->assertSame(15, $game->highest_double);
        $this->assertSame([0], $this->doubles($game));
        $this->assertSame([12, 'down'], [$dominoes->fresh()->highest_double, $dominoes->fresh()->doubles_order]);

        // Play again keeps what was chosen.
        $game->update(['is_complete' => true]);
        $this->post(route('scorekeeper.games.play-again', $game))->assertRedirect();
        $again = ScoredGame::latest('id')->firstOrFail();
        $this->assertSame([15, 'up'], [$again->highest_double, $again->doubles_order]);

        // Picking each round leaves round 1 for the table to choose.
        $start($dominoes, 9, 'pick')->assertSessionHasNoErrors();
        $this->assertSame([null], $this->doubles(ScoredGame::latest('id')->firstOrFail()));

        // It can't turn another game into dominoes.
        $hearts = GameTemplate::create([
            'name' => 'Hearts', 'household_id' => $this->household->id, 'low_score_wins' => true, 'team_based' => false,
            'score_fields' => [['key' => 'score', 'label' => 'Score', 'counts_toward_total' => true]],
        ]);
        $start($hearts, 15)->assertSessionHasNoErrors();
        $plain = ScoredGame::latest('id')->firstOrFail();
        $this->assertSame([null, null], [$plain->highest_double, $plain->doubles_order]);
    }

    public function test_counts_down_and_stops_after_double_zero(): void
    {
        $game = $this->game('down', 2);
        $this->addRound($game)->assertSessionHasNoErrors();
        $this->assertFalse(app(ScoreGameService::class)->completionMet($game));

        $this->addRound($game)->assertSessionHasNoErrors();
        $this->assertSame([2, 1, 0], $this->doubles($game));
        $this->assertTrue(app(ScoreGameService::class)->completionMet($game));

        $this->addRound($game)->assertSessionHasErrors('double');
        $this->assertSame(3, $game->rounds()->count());
    }

    public function test_counts_up_from_zero(): void
    {
        $game = $this->game('up', 2);
        $this->addRound($game);
        $this->addRound($game);

        $this->assertSame([0, 1, 2], $this->doubles($game));
    }

    public function test_picked_doubles_must_be_unused_and_in_the_set(): void
    {
        $game = $this->game('pick', 12);
        $this->assertSame([null], $this->doubles($game));

        // Round 1 has to be settled before another round can start.
        $this->addRound($game, 11)->assertSessionHasErrors('double');
        $this->setDouble($game, 1, 11)->assertSessionHasNoErrors();

        $this->addRound($game)->assertSessionHasErrors('double');
        $this->addRound($game, 11)->assertSessionHasErrors('double');
        $this->addRound($game, 13)->assertSessionHasErrors('double');
        $this->addRound($game, 12)->assertSessionHasNoErrors();

        $this->assertSame([11, 12], $this->doubles($game));
    }

    public function test_a_corrected_double_becomes_available_again(): void
    {
        $game = $this->game('down', 12);
        $this->addRound($game);

        $this->setDouble($game, 2, 12)->assertSessionHasErrors('double');
        $this->setDouble($game, 2, 9)->assertSessionHasNoErrors();
        $this->addRound($game);

        $this->assertSame([12, 9, 11], $this->doubles($game));
    }

    public function test_only_scorekeepers_can_change_doubles_and_only_during_the_game(): void
    {
        $game = $this->game('down', 12);
        $guest = User::factory()->create();
        $this->household->members()->attach($guest->id, ['role' => 'guest']);
        $url = route('scorekeeper.games.rounds.double', [$game, $game->rounds()->first()]);

        $this->actingAs($guest)->patch($url, ['double' => 5])->assertForbidden();

        $other = $this->game('down', 12);
        $this->actingAs($this->owner)
            ->patch(route('scorekeeper.games.rounds.double', [$game, $other->rounds()->first()]), ['double' => 5])
            ->assertNotFound();

        $game->update(['is_complete' => true]);
        $this->actingAs($this->owner)->patch($url, ['double' => 5])->assertForbidden();
        $this->assertSame([12], $this->doubles($game));
    }

    public function test_scorecard_gets_the_doubles_and_other_games_have_none(): void
    {
        $this->actingAs($this->owner)
            ->get(route('scorekeeper.games.show', $this->game('up', 9)))
            ->assertInertia(fn (Assert $page) => $page
                ->where('game.highest_double', 9)
                ->where('game.doubles_order', 'up')
                ->where('rounds.0.starting_double', 0));

        $plain = $this->game(null, null);
        $this->addRound($plain)->assertSessionHasNoErrors();
        $this->assertSame([null, null], $this->doubles($plain));
        $this->setDouble($plain, 1, 5)->assertStatus(422);
    }

    public function test_play_again_starts_the_doubles_over(): void
    {
        $game = $this->game('down', 6);
        $this->addRound($game);
        $game->update(['is_complete' => true]);

        $this->actingAs($this->owner)->post(route('scorekeeper.games.play-again', $game))->assertRedirect();

        $this->assertSame([6], $this->doubles(ScoredGame::latest('id')->firstOrFail()));
    }

    public function test_template_setting_is_validated_saved_copied_and_cleared(): void
    {
        $payload = [
            'name' => 'Mexican Train', 'new_game_name' => 'Mexican Train', 'low_score_wins' => true,
            'score_fields' => [['label' => 'Score', 'counts_toward_total' => true]],
        ];
        $store = route('scorekeeper.households.templates.store', $this->household);
        $this->actingAs($this->owner);

        $this->post($store, [...$payload, 'highest_double' => 16, 'doubles_order' => 'down'])->assertSessionHasErrors('highest_double');
        $this->post($store, [...$payload, 'highest_double' => 0])->assertSessionHasErrors('doubles_order');
        $this->post($store, [...$payload, 'highest_double' => 15, 'doubles_order' => 'pick'])->assertSessionHasNoErrors();

        $template = GameTemplate::where('name', 'Mexican Train')->firstOrFail();
        $this->assertSame([15, 'pick'], [$template->highest_double, $template->doubles_order]);

        $this->post(route('scorekeeper.templates.copy', $template), ['target_household_id' => $this->household->id]);
        $copy = GameTemplate::where('name', 'Mexican Train (2)')->firstOrFail();
        $this->assertSame([15, 'pick'], [$copy->highest_double, $copy->doubles_order]);

        $this->patch(route('scorekeeper.templates.update', $template), [
            ...$payload, 'highest_double' => null, 'doubles_order' => 'pick',
        ])->assertSessionHasNoErrors();
        $template->refresh();
        $this->assertSame([null, null], [$template->highest_double, $template->doubles_order]);
    }

    private function game(?string $order, ?int $highest): ScoredGame
    {
        $template = GameTemplate::create([
            'name' => 'T'.GameTemplate::count(), 'household_id' => $this->household->id, 'low_score_wins' => true,
            'team_based' => false, 'highest_double' => $highest, 'doubles_order' => $order,
            'score_fields' => [['key' => 'score', 'label' => 'Score', 'counts_toward_total' => true]],
        ]);
        $competitors = array_map(fn ($name) => [
            'name' => $name, 'player_ids' => [$this->household->players()->create(['name' => $name])->id],
        ], ['Alice', 'Bob']);

        return app(ScoreGameService::class)
            ->startFromTemplate($this->household, $template, $competitors, $this->owner);
    }

    private function addRound(ScoredGame $game, ?int $double = null)
    {
        return $this->actingAs($this->owner)
            ->post(route('scorekeeper.games.rounds.add', $game), ['double' => $double]);
    }

    private function setDouble(ScoredGame $game, int $roundNumber, int $double)
    {
        $round = $game->rounds()->where('round_number', $roundNumber)->firstOrFail();

        return $this->actingAs($this->owner)
            ->patch(route('scorekeeper.games.rounds.double', [$game, $round]), ['double' => $double]);
    }

    private function doubles(ScoredGame $game): array
    {
        return $game->rounds()->pluck('starting_double')->all();
    }
}
