<?php

namespace Tests\Feature\Scorekeeper;

use App\Models\Scorekeeper\GameTemplate;
use App\Models\Scorekeeper\Household;
use App\Models\Scorekeeper\Player;
use App\Models\Scorekeeper\ScoredGame;
use App\Models\User;
use App\Services\Scorekeeper\ScoreGameService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlayerRenameTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Household $household;
    private Player $misspelled;
    private Player $ben;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->household = Household::create(['name' => 'Home', 'owner_user_id' => $this->owner->id]);
        $this->household->members()->attach($this->owner->id, ['role' => 'owner']);
        $this->misspelled = $this->household->players()->create(['name' => 'Gradma']);
        $this->ben = $this->household->players()->create(['name' => 'Ben']);
    }

    /** @param  array<int, array{name: string, player_ids: array<int>}>  $competitors */
    private function startGame(array $competitors, bool $teamBased = false): ScoredGame
    {
        $template = GameTemplate::firstOrCreate(['name' => 'Cards', 'household_id' => $this->household->id], [
            'is_system' => false,
            'low_score_wins' => false, 'team_based' => $teamBased, 'allow_self_scoring' => false,
            'score_fields' => [['key' => 'score', 'label' => 'Score', 'counts_toward_total' => true]],
        ]);

        return app(ScoreGameService::class)
            ->startFromTemplate($this->household, $template, $competitors, $this->owner);
    }

    private function rename(string $name, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)
            ->patch(route('scorekeeper.players.update', $this->misspelled), ['name' => $name]);
    }

    public function test_renaming_updates_the_roster_and_past_and_current_games(): void
    {
        $columns = [
            ['name' => 'Gradma', 'player_ids' => [$this->misspelled->id]],
            ['name' => 'Ben', 'player_ids' => [$this->ben->id]],
        ];
        $current = $this->startGame($columns);
        $finished = $this->startGame($columns);
        $finished->update(['is_complete' => true, 'ended_at' => now()]);

        $this->rename('Grandma')->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('Grandma', $this->misspelled->fresh()->name);
        $this->assertSame('Ben', $this->ben->fresh()->name);
        $this->assertSame(['Grandma', 'Ben'], $current->competitors()->pluck('name')->all());
        $this->assertSame(['Grandma', 'Ben'], $finished->competitors()->pluck('name')->all());
    }

    public function test_renaming_leaves_team_names_alone(): void
    {
        // Even a one-person team named after its player keeps its name.
        $game = $this->startGame([
            ['name' => 'Gradma', 'player_ids' => [$this->misspelled->id]],
            ['name' => 'Blue', 'player_ids' => [$this->ben->id]],
        ], teamBased: true);

        $this->rename('Grandma')->assertSessionHasNoErrors();

        $this->assertSame(['Gradma', 'Blue'], $game->competitors()->pluck('name')->all());
    }

    public function test_renaming_a_linked_player_does_not_touch_their_account(): void
    {
        $user = User::factory()->create(['first_name' => 'Pat', 'last_name' => 'Smith']);
        $this->misspelled->update(['user_id' => $user->id]);

        $this->rename('Patty')->assertSessionHasNoErrors();

        $this->assertSame('Patty', $this->misspelled->fresh()->name);
        $this->assertSame('Pat', $user->fresh()->first_name);
    }

    public function test_a_blank_name_is_rejected(): void
    {
        $this->rename('   ')->assertSessionHasErrors('name');

        $this->assertSame('Gradma', $this->misspelled->fresh()->name);
    }

    public function test_someone_outside_the_household_cannot_rename(): void
    {
        $this->rename('Hacked', User::factory()->create())->assertForbidden();

        $this->assertSame('Gradma', $this->misspelled->fresh()->name);
    }
}
