<?php

namespace Tests\Feature\Landing;

use App\Models\TeamMember;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The production upgrade for team members: rows created while `name` was a
 * plain string column must keep their name (as English) once the column
 * becomes translatable JSON.
 */
class TeamMemberNameMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const MIGRATION = '2026_09_20_150706_convert_team_members_name_to_json';

    public function test_legacy_plain_string_names_are_preserved_as_english(): void
    {
        Artisan::call('migrate:rollback', ['--step' => 1, '--no-interaction' => true]);

        $this->assertSame(
            0,
            DB::table('migrations')->where('migration', self::MIGRATION)->count(),
            'The name migration must be the latest one so a single step rolls it back.',
        );

        $legacyId = DB::table('team_members')->insertGetId([
            'name' => 'Eng. Amr',
            'role' => json_encode(['en' => 'CEO', 'ar' => 'الرئيس التنفيذي']),
            'sort_order' => 1,
            'status' => 'published',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Artisan::call('migrate', ['--no-interaction' => true]);

        $this->assertSame(['en' => 'Eng. Amr'], json_decode(DB::table('team_members')->where('id', $legacyId)->value('name'), true));

        $member = TeamMember::query()->findOrFail($legacyId);

        $this->assertSame('Eng. Amr', $member->getTranslation('name', 'en'));
        $this->assertSame('Eng. Amr', $member->getTranslation('name', 'ar'));
        $this->assertSame('CEO', $member->getTranslation('role', 'en'));

        $this->getJson('/api/about-us?lang=ar')
            ->assertOk()
            ->assertJsonPath('data.team.0.name', 'Eng. Amr');
    }
}
