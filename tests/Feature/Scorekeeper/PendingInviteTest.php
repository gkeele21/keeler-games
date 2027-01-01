<?php

namespace Tests\Feature\Scorekeeper;

use App\Mail\HouseholdInvitation;
use App\Models\Scorekeeper\GameTemplate;
use App\Models\Scorekeeper\Household;
use App\Models\Scorekeeper\HouseholdInvite;
use App\Models\Scorekeeper\Player;
use App\Models\Scorekeeper\ScoredGame;
use App\Models\User;
use App\Services\Scorekeeper\ScoreGameService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class PendingInviteTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $guest;
    private Household $household;
    private Player $bert;
    private ScoredGame $game;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->startOfSecond());
        $this->owner = User::factory()->create();
        $this->guest = User::factory()->create();
        $this->household = Household::create(['name' => 'H', 'owner_user_id' => $this->owner->id]);
        $this->household->members()->attach($this->owner->id, ['role' => 'owner']);
        $this->household->members()->attach($this->guest->id, ['role' => 'guest']);

        $this->bert = $this->household->players()->create(['name' => 'Bert']);
        $tara = $this->household->players()->create(['name' => 'Tara']);
        $template = GameTemplate::create([
            'name' => 'Hearts', 'household_id' => $this->household->id, 'low_score_wins' => true, 'team_based' => false,
            'score_fields' => [['key' => 'score', 'label' => 'Score', 'counts_toward_total' => true]],
        ]);
        $this->game = app(ScoreGameService::class)->startFromTemplate($this->household, $template, [
            ['name' => 'Bert', 'player_ids' => [$this->bert->id]],
            ['name' => 'Tara', 'player_ids' => [$tara->id]],
        ], $this->owner);
    }

    public function test_waiting_invite_shows_on_the_game_and_people_pages(): void
    {
        Mail::fake();
        $this->assertInviteShown($this->owner, null);

        $this->invite('Bert@Example.com')->assertSessionHasNoErrors();

        $this->assertInviteShown($this->owner, [
            'email' => 'bert@example.com', 'sent_at' => now()->toIso8601String(),
        ]);
    }

    public function test_guests_see_an_invite_is_out_but_not_the_email(): void
    {
        Mail::fake();
        $this->invite('bert@example.com');

        $this->assertInviteShown($this->guest, [
            'email' => null, 'sent_at' => now()->toIso8601String(),
        ]);
        $this->invite('other@example.com', $this->guest)->assertForbidden();
        $this->assertSame(1, HouseholdInvite::count());
    }

    public function test_resending_keeps_the_link_and_restarts_the_clock(): void
    {
        Mail::fake();
        $this->invite('bert@example.com');
        $token = HouseholdInvite::firstOrFail()->token;

        $this->travel(10)->days();
        $this->invite('bert@example.com')->assertSessionHasNoErrors();

        Mail::assertSent(HouseholdInvitation::class, 2);
        // The second email states the new expiry date.
        Mail::assertSent(
            HouseholdInvitation::class,
            fn (HouseholdInvitation $mail) => str_contains($mail->render(), now()->addDays(14)->format('F j, Y')),
        );
        $invite = HouseholdInvite::sole();
        $this->assertSame($token, $invite->token);
        $this->assertTrue($invite->expires_at->equalTo(now()->addDays(14)));
        $this->assertInviteShown($this->owner, [
            'email' => 'bert@example.com', 'sent_at' => now()->toIso8601String(),
        ]);

        // Resending again the same day still counts as a send.
        $this->travel(5)->minutes();
        $this->invite('bert@example.com');
        $this->assertTrue($invite->fresh()->updated_at->equalTo(now()));
    }

    public function test_failed_resend_leaves_the_invite_as_it_was(): void
    {
        Mail::fake();
        $this->invite('bert@example.com');
        $before = HouseholdInvite::sole()->getAttributes();

        $this->travel(3)->days();
        Mail::shouldReceive('to')->andThrow(new TransportException('connection refused'));
        $this->invite('bert@example.com')->assertSessionHasErrors('email');
        $this->assertSame($before, HouseholdInvite::sole()->getAttributes());

        // Nor does a failed send elsewhere cancel it.
        $this->invite('new@example.com')->assertSessionHasErrors('email');
        $this->assertSame($before, HouseholdInvite::sole()->getAttributes());
    }

    public function test_a_different_address_replaces_the_earlier_invite(): void
    {
        Mail::fake();
        $tara = $this->household->players()->where('name', 'Tara')->firstOrFail();
        $this->invite('tara@example.com', player: $tara);
        $this->invite('bret@example.com');
        $wrong = HouseholdInvite::where('email', 'bret@example.com')->firstOrFail();

        $this->invite('bert@example.com')->assertSessionHasNoErrors();

        $this->assertInviteShown($this->owner, [
            'email' => 'bert@example.com', 'sent_at' => now()->toIso8601String(),
        ]);
        $typo = User::factory()->create(['email' => 'bret@example.com']);
        $this->actingAs($typo)->post(route('scorekeeper.invites.accept', $wrong->token))->assertNotFound();

        // Someone else's invite isn't touched.
        $this->assertSame(1, HouseholdInvite::pending()->where('player_id', $tara->id)->count());
    }

    public function test_expired_and_accepted_invites_are_not_shown(): void
    {
        Mail::fake();
        $this->invite('bert@example.com');
        $this->travel(15)->days();
        $this->assertInviteShown($this->owner, null);

        $this->invite('bert@example.com');
        $this->assertSame(2, HouseholdInvite::count());
        $bert = User::factory()->create(['email' => 'bert@example.com']);
        $this->actingAs($bert)
            ->post(route('scorekeeper.invites.accept', HouseholdInvite::latest('id')->firstOrFail()->token))
            ->assertRedirect();

        $this->assertTrue($this->bert->fresh()->user_id === $bert->id);
        $this->assertInviteShown($this->owner, null);
    }

    private function invite(string $email, ?User $as = null, ?Player $player = null)
    {
        return $this->actingAs($as ?? $this->owner)->post(
            route('scorekeeper.households.invites.store', $this->household),
            ['email' => $email, 'player_id' => ($player ?? $this->bert)->id],
        );
    }

    /** Bert's invite, as both pages that offer the control receive it. */
    private function assertInviteShown(User $viewer, ?array $expected): void
    {
        $this->actingAs($viewer)
            ->get(route('scorekeeper.games.show', $this->game))
            ->assertInertia(fn (Assert $page) => $page
                ->where('competitors.0.members.0.invite', $expected));

        $this->actingAs($viewer)
            ->get(route('scorekeeper.households.people', $this->household))
            ->assertInertia(fn (Assert $page) => $page
                ->where('people', fn ($people) => collect($people)
                    ->firstWhere('player_id', $this->bert->id)['invite'] == $expected));
    }
}
