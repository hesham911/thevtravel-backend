<?php

namespace Database\Seeders;

use App\Enums\ContentStatus;
use App\Models\TeamMember;
use Database\Seeders\Concerns\SeedsPlaceholderImages;
use Illuminate\Database\Seeder;

/**
 * Real names/roles transcribed from the Figma design (design/About Us.png,
 * "Meet the People Behind Pulvent" slider). Only 4 members are fully visible
 * in the exported frame — the slider hints at at least one more ("M...")
 * cut off at the right edge, which the client can add later via the admin
 * panel. Arabic role translation is ours (the Figma source is English-only).
 *
 * The design shows a portrait per member that we don't have as an asset,
 * so each gets a labelled placeholder in its `photo` collection — the same
 * one Team Members → Edit uploads to — only while it has no photo, so an
 * admin upload survives a re-seed. These members feed the About Us `team`
 * section live (see the public PageSectionResource); nothing is copied
 * into the CMS.
 */
class TeamMembersSeeder extends Seeder
{
    use SeedsPlaceholderImages;

    public function run(): void
    {
        foreach ($this->data() as $index => $data) {
            // `name` is translatable, so it is stored as {"en": "..."} JSON.
            // Matching on the plain string never finds the existing row, so
            // updateOrCreate() inserted a duplicate set on every re-seed —
            // match on the JSON path instead, as the rest of the app does.
            $member = TeamMember::query()->where('name->en', $data['name'])->first()
                ?? new TeamMember(['name' => $data['name']]);

            $member->fill([
                'role' => $data['role'],
                'sort_order' => $index + 1,
                'status' => ContentStatus::Published,
            ])->save();

            $this->seedPlaceholderImage($member, $member->name, "team-{$data['slug']}-placeholder.svg", 'photo');
        }
    }

    /** @return list<array<string, mixed>> */
    private function data(): array
    {
        return [
            ['name' => 'Eng. Amr', 'slug' => 'amr', 'role' => ['en' => 'CEO', 'ar' => 'الرئيس التنفيذي']],
            ['name' => 'Sayed', 'slug' => 'sayed', 'role' => ['en' => 'Frontend Developer', 'ar' => 'مطور واجهات أمامية']],
            ['name' => 'Ahmed Hosam', 'slug' => 'ahmed-hosam', 'role' => ['en' => 'Backend Developer', 'ar' => 'مطور الواجهة الخلفية']],
            ['name' => 'Mahmoud Ali', 'slug' => 'mahmoud-ali', 'role' => ['en' => 'UI/UX Designer', 'ar' => 'مصمم واجهات وتجربة المستخدم']],
        ];
    }
}
