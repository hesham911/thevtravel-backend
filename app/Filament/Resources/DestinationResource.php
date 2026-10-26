<?php

namespace App\Filament\Resources;

use App\Enums\ContentStatus;
use App\Filament\Resources\DestinationResource\Pages\CreateDestination;
use App\Filament\Resources\DestinationResource\Pages\EditDestination;
use App\Filament\Resources\DestinationResource\Pages\ListDestinations;
use App\Models\Destination;
use App\Support\Content\Forms\LocaleTabs;
use App\Support\Localization\PublicLocales;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * Destinations — the places the catalogue's destination filter offers, and
 * the cards the home page's "Popular destinations" row shows.
 *
 * Deliberately small: a destination is a name, a photo and a position. It
 * has no page of its own, so there is nothing here about SEO, body copy or
 * a public path — its card links to /journeys filtered by its slug.
 */
class DestinationResource extends Resource
{
    protected static ?string $model = Destination::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAsiaAustralia;

    protected static ?int $navigationSort = 8;

    public static function getNavigationLabel(): string
    {
        return __('admin.journeys.destinations_navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.journeys.destinations_model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.journeys.destinations_plural_model_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.cms.navigation_group_content_management');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('admin.journeys.destinations_model_label'))
                ->columns(2)
                ->schema([
                    TextInput::make('slug')
                        ->label(__('admin.journeys.field_slug'))
                        ->required()
                        ->maxLength(255)
                        ->alphaDash()
                        ->unique(Destination::class, 'slug', ignoreRecord: true),
                    TextInput::make('sort_order')
                        ->label(__('admin.journeys.field_sort_order'))
                        ->numeric()
                        ->integer()
                        ->minValue(0)
                        ->default(0),
                    Select::make('status')
                        ->label(__('admin.journeys.field_status'))
                        ->options(self::statusOptions())
                        ->required()
                        ->native(false)
                        ->default(ContentStatus::Published->value),
                ]),

            Section::make(__('admin.journeys.section_home'))
                ->columns(2)
                ->schema([
                    Toggle::make('is_featured_on_home')
                        ->label(__('admin.journeys.field_is_featured_on_home')),
                    TextInput::make('home_sort_order')
                        ->label(__('admin.journeys.field_home_sort_order'))
                        ->numeric()
                        ->integer()
                        ->minValue(0)
                        ->default(0),
                    SpatieMediaLibraryFileUpload::make('image')
                        ->label(__('admin.journeys.field_image'))
                        ->collection('image')
                        ->image()
                        ->acceptedFileTypes(config('media.image_mime_types', []))
                        ->maxSize(config('media.max_image_size_kb', 5 * 1024))
                        ->columnSpanFull(),
                ]),

            Section::make(__('admin.journeys.section_content'))
                ->schema([
                    LocaleTabs::make(
                        'destination_locales',
                        fn (string $locale): array => self::localeFields($locale),
                    ),
                ]),
        ]);
    }

    /** @return list<mixed> */
    private static function localeFields(string $locale): array
    {
        $language = PublicLocales::nativeName($locale);

        return [
            TextInput::make("name.{$locale}")
                ->label(__('admin.journeys.field_name'))
                ->validationAttribute(__('admin.journeys.field_name')." ({$language})")
                ->required($locale === PublicLocales::default())
                ->maxLength(255),
            TextInput::make("image_alt.{$locale}")
                ->label(__('admin.journeys.field_image_alt'))
                ->helperText(__('admin.journeys.field_image_alt_helper'))
                ->validationAttribute(__('admin.journeys.field_image_alt')." ({$language})")
                ->maxLength(255),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                SpatieMediaLibraryImageColumn::make('image')
                    ->label(__('admin.journeys.field_image'))
                    ->collection('image')
                    ->square()
                    ->size(48),
                TextColumn::make('name')
                    ->label(__('admin.journeys.field_name'))
                    ->getStateUsing(fn (Destination $record): string => self::translatedName($record))
                    ->description(fn (Destination $record): string => $record->slug)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query
                        ->where(function (Builder $query) use ($search): void {
                            $query->where('slug', 'like', "%{$search}%");

                            foreach (PublicLocales::content() as $locale) {
                                $query->orWhere("name->{$locale}", 'like', "%{$search}%");
                            }
                        })),
                TextColumn::make('journeys_count')
                    ->label(__('admin.journeys.column_journeys_count'))
                    ->counts('journeys')
                    ->sortable(),
                IconColumn::make('is_featured_on_home')
                    ->label(__('admin.journeys.column_featured'))
                    ->boolean()
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('admin.journeys.column_status'))
                    ->badge()
                    ->color(fn (ContentStatus $state): string => match ($state) {
                        ContentStatus::Published => 'success',
                        ContentStatus::Draft => 'warning',
                        ContentStatus::Archived => 'gray',
                    })
                    ->formatStateUsing(fn (ContentStatus $state): string => __('admin.journeys.status_'.$state->value)),
                TextColumn::make('sort_order')
                    ->label(__('admin.journeys.column_sort_order'))
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('admin.journeys.column_status'))
                    ->options(self::statusOptions()),
                TrashedFilter::make(),
            ])
            ->recordActions([EditAction::make()])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                ]),
            ])
            ->defaultSort('sort_order');
    }

    /** @return array<string, string> */
    private static function statusOptions(): array
    {
        return [
            ContentStatus::Draft->value => __('admin.journeys.status_draft'),
            ContentStatus::Published->value => __('admin.journeys.status_published'),
            ContentStatus::Archived->value => __('admin.journeys.status_archived'),
        ];
    }

    private static function translatedName(Destination $record): string
    {
        foreach ([app()->getLocale(), ...PublicLocales::stored()] as $locale) {
            $value = $record->getTranslation('name', $locale, false);

            if (filled($value)) {
                return $value;
            }
        }

        return $record->slug;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDestinations::route('/'),
            'create' => CreateDestination::route('/create'),
            'edit' => EditDestination::route('/{record}/edit'),
        ];
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()
            ->withoutGlobalScopes([SoftDeletingScope::class]);
    }
}
