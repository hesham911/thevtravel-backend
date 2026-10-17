<?php

namespace App\Filament\Resources;

use App\Enums\ContentStatus;
use App\Filament\Resources\ServiceCategoryResource\Pages\CreateServiceCategory;
use App\Filament\Resources\ServiceCategoryResource\Pages\EditServiceCategory;
use App\Filament\Resources\ServiceCategoryResource\Pages\ListServiceCategories;
use App\Models\ServiceCategory;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class ServiceCategoryResource extends Resource
{
    protected static ?string $model = ServiceCategory::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static ?int $navigationSort = 3;

    public static function getNavigationLabel(): string
    {
        return __('admin.cms.service_categories_navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.cms.service_categories_model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.cms.service_categories_plural_model_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.cms.navigation_group_services_projects');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make('Locales')
                    ->tabs([
                        Tab::make(__('admin.cms.tab_english'))
                            ->schema([
                                TextInput::make('name.en')
                                    ->label(__('admin.cms.field_name_en'))
                                    ->required()
                                    ->maxLength(255),
                            ]),
                        Tab::make(__('admin.cms.tab_arabic'))
                            ->schema([
                                TextInput::make('name.ar')
                                    ->label(__('admin.cms.field_name_ar'))
                                    ->maxLength(255),
                            ]),
                    ])
                    ->columnSpanFull(),

                Section::make()
                    ->schema([
                        TextInput::make('key')
                            ->label(__('admin.cms.field_key'))
                            ->required()
                            ->unique(ServiceCategory::class, 'key', ignoreRecord: true)
                            ->maxLength(255),
                        Select::make('status')
                            ->label(__('admin.cms.field_status'))
                            ->options([
                                ContentStatus::Draft->value => __('admin.cms.status_draft'),
                                ContentStatus::Published->value => __('admin.cms.status_published'),
                                ContentStatus::Archived->value => __('admin.cms.status_archived'),
                            ])
                            ->required()
                            ->default(ContentStatus::Published->value),
                        TextInput::make('sort_order')
                            ->label(__('admin.cms.field_sort_order'))
                            ->integer()
                            ->default(0),
                    ])
                    ->columns(3),

                // One upload per place the category appears on the site: the
                // Home hero slide and the category card vector. Each field is
                // its own singleFile collection, so replacing one never touches
                // the other. The legacy `image` upload is not exposed here: it
                // keeps serving the hero slide as a fallback
                // (ServiceCategory::heroImage()) until a hero image is uploaded.
                // The Home technology-banner slider's background/foreground
                // are NOT category images — they live on that section's own
                // slide rows (SectionItemsRepeater).
                Section::make(__('admin.cms.category_images_section'))
                    ->description(__('admin.cms.category_images_section_description'))
                    ->schema([
                        SpatieMediaLibraryFileUpload::make(ServiceCategory::MEDIA_HERO_IMAGE)
                            ->label(__('admin.cms.field_category_hero_image'))
                            ->helperText(__('admin.cms.field_category_hero_image_helper'))
                            ->hint(fn (?ServiceCategory $record): ?string => $record?->usesLegacyImageForHero() ? __('admin.cms.category_hero_legacy_image_hint') : null)
                            ->hintColor('warning')
                            ->collection(ServiceCategory::MEDIA_HERO_IMAGE)
                            ->image()
                            ->acceptedFileTypes(config('media.image_mime_types', []))
                            ->maxSize(config('media.max_image_size_kb', 5 * 1024)),
                        SpatieMediaLibraryFileUpload::make(ServiceCategory::MEDIA_VECTOR)
                            ->label(__('admin.cms.field_category_vector'))
                            ->helperText(__('admin.cms.field_category_vector_helper'))
                            ->collection(ServiceCategory::MEDIA_VECTOR)
                            ->image()
                            ->acceptedFileTypes(config('media.image_mime_types', []))
                            ->maxSize(config('media.max_image_size_kb', 5 * 1024)),
                    ])
                    // The form schema is a 2-column grid, so the section must
                    // span both columns; inside it the two slots sit side by
                    // side on md+ and stack on small screens.
                    ->columnSpanFull()
                    ->columns([
                        'default' => 1,
                        'md' => 2,
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                // Thumbnail = the vector, the category's card identity. No
                // fallback: showing the hero photo here would misrepresent
                // it as the vector, so a category without one stays empty.
                SpatieMediaLibraryImageColumn::make('vector')
                    ->label(__('admin.cms.field_category_vector'))
                    ->collection(ServiceCategory::MEDIA_VECTOR)
                    ->visibility('public')
                    ->circular(),
                TextColumn::make('name')
                    ->label(__('admin.cms.field_name_en'))
                    ->getStateUsing(fn (ServiceCategory $record): string => $record->getTranslation('name', 'en') ?: $record->getTranslation('name', 'ar'))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('name->en', 'like', "%{$search}%")->orWhere('name->ar', 'like', "%{$search}%"))
                    ->sortable(),
                TextColumn::make('key')
                    ->label(__('admin.cms.field_key'))
                    ->searchable(),
                TextColumn::make('services_count')
                    ->label(__('admin.cms.services_navigation_label'))
                    ->counts('services')
                    ->sortable(),
                TextColumn::make('sort_order')
                    ->label(__('admin.cms.field_sort_order'))
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('admin.cms.field_status'))
                    ->badge()
                    ->color(fn (ContentStatus $state): string => match ($state) {
                        ContentStatus::Published => 'success',
                        ContentStatus::Draft => 'warning',
                        ContentStatus::Archived => 'gray',
                    }),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('admin.cms.field_status'))
                    ->options([
                        ContentStatus::Draft->value => __('admin.cms.status_draft'),
                        ContentStatus::Published->value => __('admin.cms.status_published'),
                        ContentStatus::Archived->value => __('admin.cms.status_archived'),
                    ]),
                TrashedFilter::make(),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                ]),
            ])
            ->defaultSort('sort_order');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListServiceCategories::route('/'),
            'create' => CreateServiceCategory::route('/create'),
            'edit' => EditServiceCategory::route('/{record}/edit'),
        ];
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }
}
