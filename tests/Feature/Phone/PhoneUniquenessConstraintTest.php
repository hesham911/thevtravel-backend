<?php

namespace Tests\Feature\Phone;

use App\Contracts\PhoneVerificationProviderInterface;
use App\Enums\PhoneStatus;
use App\Exceptions\Phone\PhoneAlreadyExistsException;
use App\Models\PhoneNumber;
use App\Models\User;
use App\Services\Phone\PhoneNumberService;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Duplicate phone numbers must always come back as a domain error.
 *
 * PhoneNumberService checks for duplicates with a SELECT and then INSERTs, and
 * nothing stops a concurrent request from slipping between the two. The check
 * is therefore necessary for a friendly message but cannot be sufficient on its
 * own — only the database can serialize that race.
 *
 * Two layers are covered separately:
 *
 *   1. the ordinary pre-check path, which is what this schema exercises today;
 *   2. the lost-race path, where the database refuses the write and the service
 *      has to translate that refusal instead of letting a 500 escape.
 *
 * The second layer injects the database exception at the transaction boundary.
 * This project deliberately has no permanent unique index, so exercising the
 * translation without runtime DDL keeps the test isolated from the transaction
 * that RefreshDatabase uses around each test.
 */
class PhoneUniquenessConstraintTest extends TestCase
{
    use RefreshDatabase;

    private PhoneNumberService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(PhoneVerificationProviderInterface::class);

        $this->service = app(PhoneNumberService::class);
    }

    private function failNextTransactionWithUniqueConstraintViolation(): void
    {
        DB::shouldReceive('transaction')
            ->once()
            ->andThrow(new UniqueConstraintViolationException(
                'testing',
                'insert into phone_numbers (...) values (...)',
                [],
                new \PDOException('Duplicate entry', 23000),
            ));
    }

    // ─── Layer 1: the pre-check path (current schema) ─────────────────────────

    public function test_duplicate_add_for_another_owner_is_a_domain_error(): void
    {
        $ownerA = User::factory()->create();
        $ownerB = User::factory()->create();

        $this->service->addPhone($ownerA, ['phone' => '+201012345678']);

        $this->expectException(PhoneAlreadyExistsException::class);

        $this->service->addPhone($ownerB, ['phone' => '+201012345678']);
    }

    public function test_duplicate_add_for_the_same_owner_is_a_domain_error(): void
    {
        $owner = User::factory()->create();

        $this->service->addPhone($owner, ['phone' => '+201012345678']);

        $this->expectException(PhoneAlreadyExistsException::class);

        $this->service->addPhone($owner, ['phone' => '+201012345678']);
    }

    public function test_duplicate_update_is_a_domain_error(): void
    {
        $owner = User::factory()->create();

        $this->service->addPhone($owner, ['phone' => '+201012345678']);
        $second = $this->service->addPhone($owner, ['phone' => '+201098765432']);

        $this->expectException(PhoneAlreadyExistsException::class);

        $this->service->updatePhone($second, ['phone' => '+201012345678']);
    }

    /**
     * A refused duplicate must leave the records that already existed exactly
     * as they were — no half-written row, no number quietly moved.
     */
    public function test_rejected_duplicate_leaves_existing_records_consistent(): void
    {
        $owner = User::factory()->create();

        $first = $this->service->addPhone($owner, ['phone' => '+201012345678']);
        $second = $this->service->addPhone($owner, ['phone' => '+201098765432']);

        try {
            $this->service->updatePhone($second, ['phone' => '+201012345678']);
            $this->fail('Expected the duplicate update to be refused.');
        } catch (PhoneAlreadyExistsException) {
            // expected
        }

        $this->assertSame('+201012345678', $first->fresh()->e164_number);
        $this->assertSame('+201098765432', $second->fresh()->e164_number);
        $this->assertSame(2, PhoneNumber::count());
    }

    public function test_a_refused_add_creates_no_row(): void
    {
        $ownerA = User::factory()->create();
        $ownerB = User::factory()->create();

        $this->service->addPhone($ownerA, ['phone' => '+201012345678']);

        try {
            $this->service->addPhone($ownerB, ['phone' => '+201012345678']);
            $this->fail('Expected the duplicate add to be refused.');
        } catch (PhoneAlreadyExistsException) {
            // expected
        }

        $this->assertSame(1, PhoneNumber::count());
        $this->assertSame(0, $ownerB->phoneNumbers()->count());
    }

    // ─── Layer 2: the lost race, translated rather than surfaced ──────────────

    /**
     * Injecting the database refusal after the SELECT checks reproduces the
     * observable lost-race condition deterministically. What matters is that
     * the refusal comes back as the domain exception, not as a raw query error.
     */
    public function test_lost_race_on_add_surfaces_as_a_domain_error(): void
    {
        config()->set('phone.unique_globally', false);

        $ownerA = User::factory()->create();
        $ownerB = User::factory()->create();

        $this->service->addPhone($ownerA, ['phone' => '+201012345678']);

        $this->failNextTransactionWithUniqueConstraintViolation();

        $this->expectException(PhoneAlreadyExistsException::class);

        $this->service->addPhone($ownerB, ['phone' => '+201012345678']);
    }

    public function test_lost_race_on_update_surfaces_as_a_domain_error(): void
    {
        config()->set('phone.unique_globally', false);

        $ownerA = User::factory()->create();
        $ownerB = User::factory()->create();

        $this->service->addPhone($ownerA, ['phone' => '+201012345678']);
        $bPhone = $this->service->addPhone($ownerB, ['phone' => '+201098765432']);

        $this->failNextTransactionWithUniqueConstraintViolation();

        $this->expectException(PhoneAlreadyExistsException::class);

        $this->service->updatePhone($bPhone, ['phone' => '+201012345678']);
    }

    /**
     * The translated failure must not leak database vocabulary to the caller —
     * that is the difference between a handled duplicate and a 500.
     */
    public function test_lost_race_message_carries_no_database_detail(): void
    {
        config()->set('phone.unique_globally', false);

        $ownerA = User::factory()->create();
        $ownerB = User::factory()->create();

        $this->service->addPhone($ownerA, ['phone' => '+201012345678']);

        $this->failNextTransactionWithUniqueConstraintViolation();

        try {
            $this->service->addPhone($ownerB, ['phone' => '+201012345678']);
            $this->fail('Expected the lost race to be refused.');
        } catch (PhoneAlreadyExistsException $e) {
            $this->assertStringNotContainsStringIgnoringCase('SQLSTATE', $e->getMessage());
            $this->assertStringNotContainsStringIgnoringCase('unique', $e->getMessage());
            $this->assertStringContainsString('+201012345678', $e->getMessage());
        }
    }

    /**
     * A database refusal on update must leave the existing row untouched.
     */
    public function test_lost_race_on_update_leaves_the_row_untouched(): void
    {
        config()->set('phone.unique_globally', false);

        $ownerA = User::factory()->create();
        $ownerB = User::factory()->create();

        $this->service->addPhone($ownerA, ['phone' => '+201012345678']);
        $bPhone = $this->service->addPhone($ownerB, ['phone' => '+201098765432']);
        $bPhone->update(['status' => PhoneStatus::Verified, 'verified_at' => now()]);

        $this->failNextTransactionWithUniqueConstraintViolation();

        try {
            $this->service->updatePhone($bPhone, ['phone' => '+201012345678']);
            $this->fail('Expected the lost race to be refused.');
        } catch (PhoneAlreadyExistsException) {
            // expected
        }

        $bPhone->refresh();

        $this->assertSame('+201098765432', $bPhone->e164_number);
        $this->assertSame(PhoneStatus::Verified, $bPhone->status);
        $this->assertNotNull($bPhone->verified_at);
        $this->assertSame(2, PhoneNumber::count());
    }

    public function test_normal_add_and_update_still_write_successfully_without_a_test_constraint(): void
    {
        config()->set('phone.unique_globally', false);

        $owner = User::factory()->create();
        $phone = $this->service->addPhone($owner, ['phone' => '+201012345678']);

        $updated = $this->service->updatePhone($phone, ['phone' => '+201098765432']);

        $this->assertSame('+201098765432', $updated->e164_number);
        $this->assertDatabaseHas('phone_numbers', [
            'id' => $phone->id,
            'e164_number' => '+201098765432',
        ]);
    }

    public function test_unique_violation_is_a_query_exception_subclass(): void
    {
        // The catch narrows QueryException to the duplicate-key case only, so
        // unrelated database failures still propagate untouched.
        $this->assertTrue(is_subclass_of(UniqueConstraintViolationException::class, QueryException::class));
    }
}
