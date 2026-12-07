<?php

namespace App\Filament\Resources;

use App\Filament\Resources\TourGuideResource\Pages\CreateTourGuide;
use App\Filament\Resources\TourGuideResource\Pages\EditTourGuide;
use App\Filament\Resources\TourGuideResource\Pages\ListTourGuides;
use App\Filament\Resources\TourGuideResource\Pages\ViewTourGuide;
use App\Filament\Resources\TourGuideResource\RelationManagers\JourneyDeparturesRelationManager;
use App\Models\TourGuide;
use App\Support\Journeys\GuideLanguages;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * The tour guide roster.
 *
 * Guides have no accounts: nothing here creates a login, sends an
 * invitation or exposes a guide-facing screen, exactly as with drivers.
 * `is_active` is the only switch that affects assignment, and it affects it
 * by making the guide unavailable for new journeys while leaving every one
 * they have already worked exactly as it was.
 *
 * A guide holds no balance. What the company agreed to pay them, and
 * whether it has, belongs to the booking that incurred it — so their
 * financial history here is the list of their journeys, each carrying its
 * own fee and payment, rather than a ledger of its own.
 *
 * Bulk deletion is deliberately absent: whether a guide may be deleted
 * depends on their own journey history (see TourGuidePolicy::delete), which
 * one answer for a whole selection cannot express.
 */
class TourGuideResource extends Resource
{
    protected static ?string $model = TourGuide::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getNavigationLabel(): string
    {
        return __('admin.tour_guides.plural_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.tour_guides.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.tour_guides.plural_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.journey_bookings.navigation_group');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make(__('admin.tour_guides.section_profile'))
                ->columns(2)
                ->schema([
                    TextInput::make('name')
                        ->label(__('admin.tour_guides.name'))
                        ->required()
                        ->maxLength(255),
                    TextInput::make('phone_number')
                        ->label(__('admin.tour_guides.phone_number'))
                        ->tel()
                        ->maxLength(32),
                    TextInput::make('whatsapp_number')
                        ->label(__('admin.tour_guides.whatsapp_number'))
                        ->tel()
                        ->maxLength(32),
                    TextInput::make('email')
                        ->label(__('admin.tour_guides.email'))
                        ->email()
                        ->maxLength(255),
                    Select::make('languages')
                        ->label(__('admin.tour_guides.languages'))
                        ->multiple()
                        // The same vocabulary a journey's guide languages
                        // use, so a guide and a journey can be compared.
                        ->options(GuideLanguages::options())
                        ->columnSpanFull(),
                ]),

            // Its own label: this block is the guide's internal notes, not a
            // booking's lifecycle, which is what it was borrowing.
            Section::make(__('admin.tour_guides.section_internal'))
                ->schema([
                    Toggle::make('is_active')
                        ->label(__('admin.tour_guides.is_active'))
                        ->default(true),
                    Textarea::make('internal_notes')
                        ->label(__('admin.tour_guides.internal_notes'))
                        ->rows(4)
                        ->maxLength(2000)
                        ->columnSpanFull(),
                ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->extraAttributes(['class' => 'thevtravel-details'])
            ->components([
                Section::make(__('admin.tour_guides.section_profile'))
                    ->columns(['sm' => 2, 'xl' => 3])
                    ->schema([
                        TextEntry::make('name')->extraAttributes(['dir' => 'auto'])->label(__('admin.tour_guides.name')),
                        IconEntry::make('is_active')->label(__('admin.tour_guides.is_active'))->boolean(),
                        TextEntry::make('phone_number')->extraAttributes(['dir' => 'ltr'])->label(__('admin.tour_guides.phone_number'))->placeholder('-'),
                        TextEntry::make('whatsapp_number')->extraAttributes(['dir' => 'auto'])->label(__('admin.tour_guides.whatsapp_number'))->placeholder('-'),
                        TextEntry::make('email')->extraAttributes(['dir' => 'ltr'])->label(__('admin.tour_guides.email'))->placeholder('-'),
                        TextEntry::make('languages_summary')->extraAttributes(['dir' => 'auto'])->label(__('admin.tour_guides.languages'))->placeholder('-'),
                        TextEntry::make('internal_notes')->extraAttributes(['dir' => 'auto'])
                            ->label(__('admin.tour_guides.internal_notes'))
                            ->placeholder('-')
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('admin.tour_guides.name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('phone_number')
                    ->label(__('admin.tour_guides.phone_number'))
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('languages_summary')
                    ->label(__('admin.tour_guides.languages'))
                    ->toggleable(),
                TextColumn::make('journey_departures_count')
                    ->label(__('admin.journey_departures.plural_label'))
                    ->counts('journeyDepartures')
                    ->sortable(),
                TextColumn::make('upcoming_journey_departures_count')
                    ->label(__('admin.tour_guides.upcoming_journeys'))
                    ->counts('upcomingJourneyDepartures'),
                IconColumn::make('is_active')
                    ->label(__('admin.tour_guides.is_active'))
                    ->boolean()
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label(__('admin.tour_guides.is_active')),
                TrashedFilter::make(),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    RestoreBulkAction::make(),
                ]),
            ])
            // Newest guide first, as on the driver roster; the name
            // column stays sortable for an alphabetical look-up.
            ->defaultSort('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [
            JourneyDeparturesRelationManager::class,
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes([SoftDeletingScope::class]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTourGuides::route('/'),
            'create' => CreateTourGuide::route('/create'),
            'view' => ViewTourGuide::route('/{record}'),
            'edit' => EditTourGuide::route('/{record}/edit'),
        ];
    }
}
