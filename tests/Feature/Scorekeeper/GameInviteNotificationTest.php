<?php

namespace Tests\Feature\Scorekeeper;

use App\Models\Scorekeeper\GameTemplate;
use App\Models\Scorekeeper\Household;
use App\Models\Scorekeeper\Player;
use App\Models\User;
use App\Notifications\AddedToScoredGame;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class GameInviteNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_starting_a_game_notifies_linked_household_members_but_not_the_creator(): void
    {
        [$owner, $household, $ownerPlayer] = $this->household();
        [$member, $memberPlayer] = $this->member($household, 'member');
        $guestPlayer = $household->players()->create(['name' => 'No Account']);

        $this->startGame($owner, $household, [$ownerPlayer->id, $memberPlayer->id, $guestPlayer->id]);

        $this->assertSame(1, $member->unreadNotifications()->count());
        $notice = $member->unreadNotifications()->first();
        $this->assertSame(AddedToScoredGame::class, $notice->type);
        $this->assertSame('Cribbage', $notice->data['game_name']);
        $this->assertSame($owner->name, $notice->data['added_by']);
        $this->assertSame(0, $owner->notifications()->count());
    }

    public function test_linked_account_outside_the_household_is_not_notified(): void
    {
        [$owner, $household, $ownerPlayer] = $this->household();
        $outsider = User::factory()->create();
        $linked = $household->players()->create(['name' => 'Friend', 'user_id' => $outsider->id]);

        $this->startGame($owner, $household, [$ownerPlayer->id, $linked->id]);

        $this->assertSame(0, $outsider->notifications()->count());
    }

    public function test_adding_a_player_mid_game_notifies_them(): void
    {
        [$owner, $household, $ownerPlayer] = $this->household();
        $other = $household->players()->create(['name' => 'Other']);
        $game = $this->startGame($owner, $household, [$ownerPlayer->id, $other->id]);
        [$member, $memberPlayer] = $this->member($household, 'guest');

        $this->actingAs($owner)
            ->post(route('scorekeeper.games.competitors.store', $game), ['player_id' => $memberPlayer->id])
            ->assertRedirect();

        $this->assertSame(1, $member->unreadNotifications()->count());
    }

    public function test_invites_are_shared_with_every_page_and_open_goes_to_the_game(): void
    {
        [$owner, $household, $ownerPlayer] = $this->household();
        [$member, $memberPlayer] = $this->member($household, 'member');
        $game = $this->startGame($owner, $household, [$ownerPlayer->id, $memberPlayer->id]);
        $notice = $member->unreadNotifications()->first();

        $this->actingAs($member)->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('gameInvites', 1)
                ->where('gameInvites.0.id', $notice->id)
                ->where('gameInvites.0.game_name', 'Cribbage')
                ->where('gameInvites.0.url', route('notifications.open', $notice->id)));

        $this->actingAs($member)->get(route('notifications.open', $notice->id))
            ->assertRedirect(route('scorekeeper.games.show', $game));

        $this->assertSame(0, $member->unreadNotifications()->count());
    }

    public function test_dismissing_marks_the_invite_read(): void
    {
        [$owner, $household, $ownerPlayer] = $this->household();
        [$member, $memberPlayer] = $this->member($household, 'member');
        $this->startGame($owner, $household, [$ownerPlayer->id, $memberPlayer->id]);
        $notice = $member->unreadNotifications()->first();

        $this->actingAs($member)->post(route('notifications.dismiss', $notice->id))->assertRedirect();

        $this->assertSame(0, $member->unreadNotifications()->count());
    }

    public function test_viewing_the_game_clears_its_invite(): void
    {
        [$owner, $household, $ownerPlayer] = $this->household();
        [$member, $memberPlayer] = $this->member($household, 'member');
        $game = $this->startGame($owner, $household, [$ownerPlayer->id, $memberPlayer->id]);

        $this->actingAs($member)->get(route('scorekeeper.games.show', $game))->assertOk();

        $this->assertSame(0, $member->unreadNotifications()->count());
    }

    public function test_cannot_open_or_dismiss_someone_elses_notice(): void
    {
        [$owner, $household, $ownerPlayer] = $this->household();
        [$member, $memberPlayer] = $this->member($household, 'member');
        $this->startGame($owner, $household, [$ownerPlayer->id, $memberPlayer->id]);
        $notice = $member->unreadNotifications()->first();

        $this->actingAs($owner)->get(route('notifications.open', $notice->id))->assertNotFound();
        $this->actingAs($owner)->post(route('notifications.dismiss', $notice->id))->assertNotFound();
        $this->assertSame(1, $member->unreadNotifications()->count());
    }

    public function test_opening_an_invite_for_a_deleted_game_goes_to_the_dashboard(): void
    {
        [$owner, $household, $ownerPlayer] = $this->household();
        [$member, $memberPlayer] = $this->member($household, 'member');
        $game = $this->startGame($owner, $household, [$ownerPlayer->id, $memberPlayer->id]);
        $notice = $member->unreadNotifications()->first();
        $game->delete();

        $this->actingAs($member)->get(route('notifications.open', $notice->id))
            ->assertRedirect(route('dashboard'));
    }

    /** @return array{0: User, 1: Household, 2: Player} */
    private function household(): array
    {
        $owner = User::factory()->create();
        $household = Household::create(['name' => 'Keelers', 'owner_user_id' => $owner->id]);
        $household->members()->attach($owner->id, ['role' => 'owner']);

        return [$owner, $household, $household->ensureRosterPlayer($owner)];
    }

    /** @return array{0: User, 1: Player} */
    private function member(Household $household, string $role): array
    {
        $user = User::factory()->create();
        $household->members()->attach($user->id, ['role' => $role]);

        return [$user, $household->ensureRosterPlayer($user)];
    }

    /** @param array<int> $playerIds */
    private function startGame(User $user, Household $household, array $playerIds)
    {
        $template = GameTemplate::create([
            'name' => 'Cribbage', 'household_id' => $household->id, 'is_system' => false,
            'low_score_wins' => false, 'team_based' => false,
            'score_fields' => [['key' => 'score', 'label' => 'Score', 'counts_toward_total' => true]],
        ]);

        $this->actingAs($user)
            ->post(route('scorekeeper.households.games.store', $household), [
                'game_template_id' => $template->id,
                'player_ids'       => $playerIds,
            ])
            ->assertRedirect();

        return $household->scoredGames()->latest('id')->firstOrFail();
    }
}
