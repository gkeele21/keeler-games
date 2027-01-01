<?php

namespace Tests\Feature\Scorekeeper;

use App\Models\Scorekeeper\GameTemplate;
use App\Models\Scorekeeper\Household;
use App\Models\Scorekeeper\ScoredGame;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class NewGameScreenTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->household = $this->newHousehold();
    }

    public function test_playing_order_is_the_order_players_were_added(): void
    {
        [$alice, $bob, $cara] = $this->players('Alice', 'Bob', 'Cara');

        $this->start(['player_ids' => [$cara->id, $alice->id, $bob->id]]);

        $this->assertSame(
            ['Cara', 'Alice', 'Bob'],
            ScoredGame::firstOrFail()->competitors->pluck('name')->all(),
        );
    }

    public function test_offers_the_last_group_in_playing_order(): void
    {
        [$alice, $bob, $cara] = $this->players('Alice', 'Bob', 'Cara');
        $this->start(['player_ids' => [$cara->id, $alice->id]]);

        $this->screen()->assertInertia(fn (Assert $page) => $page
            ->component('Scorekeeper/ScoredGames/Create')
            ->where('lastGroup.team_based', false)
            ->has('lastGroup.competitors', 2)
            ->where('lastGroup.competitors.0.players', [['id' => $cara->id, 'name' => 'Cara']])
            ->where('lastGroup.competitors.1.players', [['id' => $alice->id, 'name' => 'Alice']]));
    }

    public function test_last_group_keeps_teams(): void
    {
        [$a, $b, $c] = $this->players('A', 'B', 'C');
        $this->start(['teams' => [
            ['name' => 'Reds', 'player_ids' => [$c->id]],
            ['name' => 'Blues', 'player_ids' => [$a->id, $b->id]],
        ]], teamBased: true);

        $this->screen()->assertInertia(fn (Assert $page) => $page
            ->where('lastGroup.team_based', true)
            ->where('lastGroup.competitors.0.name', 'Reds')
            ->where('lastGroup.competitors.1.name', 'Blues')
            ->has('lastGroup.competitors.1.players', 2));
    }

    public function test_recording_an_old_game_does_not_change_the_last_group(): void
    {
        [$alice, $bob, $cara] = $this->players('Alice', 'Bob', 'Cara');
        $this->start(['player_ids' => [$alice->id, $bob->id], 'played_at' => '2026-12-30']);
        $this->start(['player_ids' => [$cara->id, $bob->id], 'played_at' => '2026-06-01']);

        $this->screen()->assertInertia(fn (Assert $page) => $page
            ->where('lastGroup.competitors.0.players.0.name', 'Alice'));
    }

    public function test_last_group_leaves_out_deleted_players(): void
    {
        [$alice, $bob, $cara] = $this->players('Alice', 'Bob', 'Cara');
        $this->start(['player_ids' => [$alice->id, $bob->id, $cara->id]]);
        $bob->delete();

        $this->screen()->assertInertia(fn (Assert $page) => $page
            ->has('lastGroup.competitors', 2)
            ->where('lastGroup.competitors.1.players.0.name', 'Cara'));
    }

    public function test_no_last_group_without_a_game_in_this_household(): void
    {
        $mine = $this->household;
        $this->household = $this->newHousehold();
        [$alice, $bob] = $this->players('Alice', 'Bob');
        $this->start(['player_ids' => [$alice->id, $bob->id]]);
        $this->household = $mine;

        $this->screen()->assertInertia(fn (Assert $page) => $page->where('lastGroup', null));
    }

    private function newHousehold(): Household
    {
        $household = Household::create(['name' => 'H', 'owner_user_id' => $this->owner->id]);
        $household->members()->attach($this->owner->id, ['role' => 'owner']);

        return $household;
    }

    private function players(string ...$names): array
    {
        return array_map(
            fn ($name) => $this->household->players()->create(['name' => $name]),
            $names,
        );
    }

    private function start(array $payload, bool $teamBased = false): void
    {
        $template = GameTemplate::firstOrCreate(['name' => 'Hearts', 'household_id' => $this->household->id], [
            'is_system' => false,
            'low_score_wins' => true, 'team_based' => $teamBased,
            'score_fields' => [['key' => 'score', 'label' => 'Score', 'counts_toward_total' => true]],
        ]);

        $this->actingAs($this->owner)
            ->post(
                route('scorekeeper.households.games.store', $this->household),
                ['game_template_id' => $template->id, ...$payload],
            )
            ->assertSessionHasNoErrors()
            ->assertRedirect();
    }

    private function screen(): TestResponse
    {
        return $this->actingAs($this->owner)
            ->get(route('scorekeeper.households.games.create', $this->household))
            ->assertOk();
    }
}
