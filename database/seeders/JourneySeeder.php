<?php

namespace Database\Seeders;

use App\Enums\ContentStatus;
use App\Enums\JourneyContentGroup;
use App\Models\Destination;
use App\Models\Interest;
use App\Models\Journey;
use App\Models\JourneyContentItem;
use App\Models\JourneyGalleryImage;
use App\Models\JourneyRelatedLink;
use App\Support\Content\Import\SeededTranslations;
use Database\Seeders\Concerns\SeedsContentIcons;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Spatie\MediaLibrary\HasMedia;

/**
 * Imports the journey catalogue the public site already publishes: 37
 * journeys, the 12 destinations and 6 interests their filters are built
 * from, and — for the one journey the fixtures actually describe in full —
 * its features, itinerary, inclusions, gallery and practical information,
 * in the five public content languages.
 *
 * The content is database/data/journeys.php, generated from the frontend's
 * own fixtures and translation table. Nothing is invented here: a
 * catalogue entry the fixtures describe with a title, a price and a line of
 * description gets exactly that, and no itinerary.
 *
 * Scoped and idempotent, by the same rules HowBookingWorksSeeder follows:
 *
 *  - Rows are matched by slug. A journey that already exists keeps its
 *    shared settings — price, destination, ordering, status, featured flag:
 *    those are an admin's to decide after the first import.
 *  - A language is written once, the first time — see SeededTranslations.
 *    After that the field is the administrator's: rewritten, translated
 *    further, or deliberately cleared, it is left alone. A row imported
 *    before a language existed still gains that language on the run that
 *    introduces it.
 *  - A photo is attached only while its collection is empty, so changing
 *    text in Filament never disturbs an upload and re-running never stacks
 *    duplicate media. The same rule covers the icon artwork an interest
 *    chip and a content card now draw instead of an icon name — see
 *    Concerns\SeedsContentIcons.
 *  - Ordered child rows (feature cards, itinerary stops, gallery photos…)
 *    are created only while their slot — the list plus its position — is
 *    empty, so an edited card is never recreated or overwritten.
 *  - It touches no other module's rows and calls no other seeder.
 */
class JourneySeeder extends Seeder
{
    use SeedsContentIcons;

    /** Real project artwork, copied into this repository so the import needs no sibling checkout. */
    private const ASSET_PATH = __DIR__.'/assets/journeys';

    /** @var array<string, int> slug => id, filled as rows are resolved. */
    private array $destinationIds = [];

    /** @var array<string, int> */
    private array $interestIds = [];

    /** @var array<string, Journey> */
    private array $journeys = [];

    public function __construct(private readonly SeededTranslations $translations = new SeededTranslations) {}

    public function run(): void
    {
        $data = require database_path('data/journeys.php');

        foreach ($data['interests'] as $interest) {
            $this->seedInterest($interest);
        }

        foreach ($data['destinations'] as $destination) {
            $this->seedDestination($destination);
        }

        foreach ($data['journeys'] as $journey) {
            $this->seedJourney($journey);
        }

        // Related journeys are linked in a second pass: a journey can only
        // point at one that already exists.
        foreach ($data['journeys'] as $journey) {
            $this->seedRelated($journey);
        }
    }

    /** @param  array<string, mixed>  $data */
    private function seedInterest(array $data): void
    {
        $interest = Interest::withTrashed()->firstWhere('slug', $data['slug']);

        if ($interest === null) {
            $interest = Interest::create([
                'slug' => $data['slug'],
                'name' => $data['name'],
                'icon' => $data['icon'],
                'sort_order' => $data['sort_order'],
                'status' => ContentStatus::Published,
            ]);
            $this->translations->markCreated($interest, ['name' => $data['name']]);
        } else {
            $this->fillOnce($interest, ['name' => $data['name']]);
        }

        // The chip's mark is uploaded artwork, so a chip imported before the
        // uploads existed gains the file its slug stood for — once, and
        // never over an admin's own upload.
        $this->seedContentIcon($interest);

        $this->interestIds[$data['slug']] = $interest->id;
    }

    /** @param  array<string, mixed>  $data */
    private function seedDestination(array $data): void
    {
        $destination = Destination::withTrashed()->firstWhere('slug', $data['slug']);

        if ($destination === null) {
            $destination = Destination::create([
                'slug' => $data['slug'],
                'name' => $data['name'],
                'image_alt' => $data['image_alt'],
                'is_featured_on_home' => $data['is_featured_on_home'],
                'home_sort_order' => $data['home_sort_order'],
                'sort_order' => $data['sort_order'],
                'status' => ContentStatus::Published,
            ]);
            $this->translations->markCreated($destination, array_filter([
                'name' => $data['name'],
                'image_alt' => is_array($data['image_alt']) ? $data['image_alt'] : null,
            ]));
        } else {
            $this->fillOnce($destination, array_filter([
                'name' => $data['name'],
                'image_alt' => is_array($data['image_alt']) ? $data['image_alt'] : null,
            ]));
        }

        if ($data['image'] !== null) {
            $this->attachImage($destination, 'image', $data['image']);
        }

        $this->destinationIds[$data['slug']] = $destination->id;
    }

    /** @param  array<string, mixed>  $data */
    private function seedJourney(array $data): void
    {
        $journey = Journey::withTrashed()->firstWhere('slug', $data['slug']);

        if ($journey === null) {
            $journey = Journey::create([
                'slug' => $data['slug'],
                'destination_id' => $this->destinationIds[$data['destination']] ?? null,
                'interest_id' => $this->interestIds[$data['interest']] ?? null,
                'country_code' => $data['country_code'],
                'base_adult_price' => $data['base_adult_price'],
                'currency' => $data['currency'],
                'guide_languages' => $data['guide_languages'],
                'tags' => $data['tags'],
                'image_position' => $data['image_position'],
                'is_featured' => $data['is_featured'],
                'featured_sort_order' => $data['featured_sort_order'],
                'sort_order' => $data['sort_order'],
                'status' => ContentStatus::Published,
                ...$this->translatableAttributes($data),
            ]);
            $this->translations->markCreated($journey, $this->translatableAttributes($data));
        } else {
            $this->fillOnce($journey, $this->translatableAttributes($data));
        }

        $this->attachImage($journey, 'cover', $data['image']);

        if (isset($data['itinerary_poster'])) {
            $this->attachImage($journey, 'itinerary_poster', $data['itinerary_poster']);
        }

        $this->seedContentItems($journey, JourneyContentGroup::Feature, $data['features'] ?? []);
        $this->seedContentItems($journey, JourneyContentGroup::ItineraryStop, $data['itinerary_stops'] ?? []);
        $this->seedContentItems($journey, JourneyContentGroup::Included, $data['included'] ?? []);
        $this->seedContentItems($journey, JourneyContentGroup::GoodToKnow, $data['good_to_know'] ?? []);
        $this->seedGallery($journey, $data['gallery'] ?? []);

        $this->journeys[$data['slug']] = $journey;
    }

    /**
     * The journey's translatable columns, taking only the keys this entry
     * actually has — a catalogue entry with no itinerary leaves the
     * itinerary heading and introduction untouched rather than blanking
     * them.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, array<string, string>>
     */
    private function translatableAttributes(array $data): array
    {
        $attributes = [
            'title', 'short_description', 'location_label', 'duration_label',
            'group_label', 'badge', 'image_alt', 'overview',
            'itinerary_heading', 'itinerary_intro', 'itinerary_media_title',
            'included_heading', 'included_intro', 'gallery_intro',
            'good_to_know_heading', 'good_to_know_intro',
            'meta_title', 'meta_description',
        ];

        $values = [];

        foreach ($attributes as $attribute) {
            if (is_array($data[$attribute] ?? null) && $data[$attribute] !== []) {
                $values[$attribute] = $data[$attribute];
            }
        }

        return $values;
    }

    /**
     * One of the journey's ordered card lists. A row is written only while
     * its slot — this list, this position — is still empty, so a card an
     * admin rewrote, reordered or deleted is left exactly as it is.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function seedContentItems(Journey $journey, JourneyContentGroup $group, array $items): void
    {
        foreach ($items as $item) {
            $existing = JourneyContentItem::query()
                ->where('journey_id', $journey->id)
                ->where('group', $group)
                ->where('sort_order', $item['sort_order'])
                ->first();

            if ($existing === null) {
                $created = JourneyContentItem::create([
                    'journey_id' => $journey->id,
                    'group' => $group,
                    'icon' => $item['icon'] ?? null,
                    'time_label' => $item['time_label'] ?? null,
                    'title' => $item['title'],
                    'description' => $item['description'],
                    'sort_order' => $item['sort_order'],
                ]);

                $this->translations->markCreated($created, [
                    'title' => $item['title'],
                    'description' => $item['description'],
                ]);

                // The card's mark is uploaded artwork. A row the data gives
                // no slug for — every itinerary stop — stays without one,
                // and the design draws its square empty.
                $this->seedContentIcon($created);

                continue;
            }

            $this->fillOnce($existing, [
                'title' => $item['title'],
                'description' => $item['description'],
            ]);

            // A card written before the uploads existed gains the file its
            // own slug stands for, never the one the data would write.
            $this->seedContentIcon($existing);
        }
    }

    /** @param  list<array<string, mixed>>  $photos */
    private function seedGallery(Journey $journey, array $photos): void
    {
        foreach ($photos as $photo) {
            $existing = JourneyGalleryImage::query()
                ->where('journey_id', $journey->id)
                ->where('sort_order', $photo['sort_order'])
                ->first();

            if ($existing === null) {
                $existing = JourneyGalleryImage::create([
                    'journey_id' => $journey->id,
                    'alt' => $photo['alt'],
                    'sort_order' => $photo['sort_order'],
                ]);
                $this->translations->markCreated($existing, ['alt' => $photo['alt']]);
            } else {
                $this->fillOnce($existing, ['alt' => $photo['alt']]);
            }

            $this->attachImage($existing, 'image', $photo['image']);
        }
    }

    /**
     * "You might also like". Written only while the journey has no list at
     * all, so an admin's own selection and its order are never reshuffled
     * by a re-run.
     *
     * @param  array<string, mixed>  $data
     */
    private function seedRelated(array $data): void
    {
        $journey = $this->journeys[$data['slug']] ?? null;

        if ($journey === null || $journey->relatedLinks()->exists()) {
            return;
        }

        $sortOrder = 0;

        foreach ($data['related'] ?? [] as $relatedSlug) {
            $related = $this->journeys[$relatedSlug] ?? null;

            if ($related === null || $related->id === $journey->id) {
                continue;
            }

            JourneyRelatedLink::create([
                'journey_id' => $journey->id,
                'related_journey_id' => $related->id,
                'sort_order' => ++$sortOrder,
            ]);
        }
    }

    /**
     * Attaches a real project photo, but only while the collection is
     * empty: an admin's upload is never replaced, and re-running never
     * stacks a second copy behind the first.
     */
    private function attachImage(HasMedia&Model $model, string $collection, string $fileName): void
    {
        if ($model->hasMedia($collection)) {
            return;
        }

        $path = self::ASSET_PATH.'/'.$fileName;

        if (! is_file($path)) {
            $this->command?->warn("Journey import: missing image {$fileName}, skipped.");

            return;
        }

        $model->addMedia($path)
            ->preservingOriginal()
            ->usingFileName($fileName)
            ->toMediaCollection($collection);
    }

    /**
     * Offers this row each language it has not been offered yet, and saves
     * it if that changed anything. A language the import has already had
     * its turn at is left alone, however it looks now — see
     * SeededTranslations.
     *
     * @param  array<string, array<string, string>>  $attributes  attribute => [locale => value]
     */
    private function fillOnce(Model $model, array $attributes): void
    {
        $changed = false;

        foreach ($attributes as $attribute => $translations) {
            $changed = $this->translations->fillOnce($model, $attribute, $translations) || $changed;
        }

        if ($changed) {
            $model->save();
        }
    }
}
