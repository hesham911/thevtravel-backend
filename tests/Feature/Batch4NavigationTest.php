<?php

namespace Tests\Feature;

use App\Filament\Resources\DriverResource;
use App\Filament\Resources\JourneyBookingResource;
use App\Filament\Resources\JourneyDepartureResource;
use App\Filament\Resources\JourneyResource;
use App\Filament\Resources\JourneyReviewResource;
use App\Filament\Resources\TourGuideResource;
use Filament\Facades\Filament;
use Tests\TestCase;

class Batch4NavigationTest extends TestCase
{
    public function test_dashboard_and_planning_labels_are_complete_in_both_admin_languages(): void
    {
        $english = require resource_path('lang/en/operations.php');
        $arabic = require resource_path('lang/ar/operations.php');
        $this->assertSame(array_keys($english), array_keys($arabic));
        foreach (array_keys($english) as $key) {
            $this->assertNotSame('operations.'.$key, __('operations.'.$key, locale: 'en'));
            $this->assertNotSame('operations.'.$key, __('operations.'.$key, locale: 'ar'));
        }
    }

    public function test_operational_resources_are_registered_once_with_localized_groups_and_preserved_routes(): void
    {
        $panel = Filament::getPanel('admin');
        Filament::setCurrentPanel($panel);
        $resources = $panel->getResources();
        $this->assertSame($resources, array_unique($resources));

        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            foreach ([JourneyResource::class, JourneyBookingResource::class, JourneyDepartureResource::class, JourneyReviewResource::class] as $resource) {
                $this->assertContains($resource, $resources);
                $this->assertSame(__('operations.navigation_journeys'), $resource::getNavigationGroup());
                $this->assertNotEmpty($resource::getUrl('index'));
            }
            foreach ([DriverResource::class, TourGuideResource::class] as $resource) {
                $this->assertContains($resource, $resources);
                $this->assertSame(__('operations.navigation_providers'), $resource::getNavigationGroup());
            }
            $this->assertNotSame('operations.journey_catalogue', JourneyResource::getNavigationLabel());
            $this->assertSame([
                __('operations.navigation_journeys'),
                __('admin.transportation.navigation_group'),
                __('operations.navigation_providers'),
                __('admin.cms.navigation_group_content_management'),
                __('admin.cms.navigation_group_support'),
                __('admin.cms.navigation_group_marketing'),
                __('admin.cms.navigation_group_settings'),
            ], array_map(fn ($group) => $group->getLabel(), $panel->getNavigationGroups()));
        }
    }
}
