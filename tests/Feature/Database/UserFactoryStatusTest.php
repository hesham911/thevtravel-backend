<?php

namespace Tests\Feature\Database;

use App\Enums\AccountStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A factory-built user must land in a status the application can interpret.
 *
 * The `users.status` column carries a default that a real registration relies
 * on, but a factory that never mentions the attribute leaves it out of the
 * INSERT entirely — and a driver that does not apply the column default stores
 * NULL. NULL is a state no production row can hold, and any "is this account
 * active?" check has to refuse it, so tests built on such a user drift away
 * from the accounts they are meant to stand in for.
 */
class UserFactoryStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_factory_user_has_a_non_null_status(): void
    {
        $this->assertNotNull(User::factory()->create()->getRawOriginal('status'));
    }

    public function test_factory_user_status_is_a_valid_account_status(): void
    {
        $user = User::factory()->create();

        $this->assertInstanceOf(AccountStatus::class, $user->status);
        $this->assertContains($user->status, AccountStatus::cases());
    }

    public function test_factory_user_status_matches_the_column_default(): void
    {
        $this->assertSame(AccountStatus::Pending, User::factory()->create()->status);
    }

    public function test_status_is_persisted_and_survives_a_reload(): void
    {
        $user = User::factory()->create();

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'status' => AccountStatus::Pending->value,
        ]);

        $this->assertSame(AccountStatus::Pending, $user->fresh()->status);
    }

    /**
     * The default must remain a default, not a fixed value.
     */
    public function test_an_explicit_status_still_wins(): void
    {
        $user = User::factory()->create(['status' => AccountStatus::Active]);

        $this->assertSame(AccountStatus::Active, $user->fresh()->status);
    }

    public function test_making_a_user_without_persisting_also_sets_status(): void
    {
        $this->assertSame(AccountStatus::Pending, User::factory()->make()->status);
    }
}
