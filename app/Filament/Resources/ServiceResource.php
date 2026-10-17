<?php

namespace App\Filament\Resources;

use App\Enums\ContentStatus;
use App\Filament\Resources\ServiceResource\Pages\CreateService;
use App\Filament\Resources\ServiceResource\Pages\EditService;
use App\Filament\Resources\ServiceResource\Pages\ListServices;
use App\Models\Service;
use App\Models\ServiceCategory;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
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

class ServiceResource extends Resource
{
    protected static ?string $model = Service::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWrenchScrewdriver;

    protected static ?int $navigationSort = 2;

    public static function getNavigationLabel(): string
    {
        return __('admin.cms.services_navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.cms.services_model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.cms.services_plural_model_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.cms.navigation_group_services_projects');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        Select::make('service_category_id')
                            ->label(__('admin.cms.field_category'))
                            ->options(ServiceCategory::query()->whereNotNull('name')->pluck('name', 'id')->map(fn ($name) => is_array($name) ? ($name['en'] ?? $name['ar'] ?? '') : $name))
                            ->required()
                            ->searchable()
                            ->columnSpan(2),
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
                        TextInput::make('cta_link')
                            ->label(__('admin.cms.field_cta_link'))
                            ->maxLength(255)
                            ->columnSpan(2),
                    ])
                    ->columns(4),

                // One upload per place the service appears on the site. Each
                // field is its own singleFile collection, so replacing one
                // never touches the other. The legacy `image` upload is not
                // exposed here: it keeps serving the main-image slot as a
                // fallback (Service::mainImage()) until a main image is uploaded.
                Section::make(__('admin.cms.service_images_section'))
                    ->description(__('admin.cms.service_images_section_description'))
                    ->schema([
                        SpatieMediaLibraryFileUpload::make(Service::MEDIA_VECTOR)
                            ->label(__('admin.cms.field_service_vector'))
                            ->helperText(__('admin.cms.field_service_vector_helper'))
                            ->collection(Service::MEDIA_VECTOR)
                            ->image()
                            ->acceptedFileTypes(config('media.image_mime_types', []))
                            ->maxSize(config('media.max_image_size_kb', 5 * 1024)),
                        SpatieMediaLibraryFileUpload::make(Service::MEDIA_MAIN_IMAGE)
                            ->label(__('admin.cms.field_service_main_image'))
                            ->helperText(__('admin.cms.field_service_main_image_helper'))
                            ->hint(fn (?Service $record): ?string => $record?->usesLegacyImageForMain() ? __('admin.cms.service_main_legacy_image_hint') : null)
                            ->hintColor('warning')
                            ->collection(Service::MEDIA_MAIN_IMAGE)
                            ->image()
                            ->acceptedFileTypes(config('media.image_mime_types', []))
                            ->maxSize(config('media.max_image_size_kb', 5 * 1024)),
                    ])
                    // The form schema is a 2-column grid, so the section must
                    // span both columns; inside it the slots pair up on md+
                    // and stack on small screens.
                    ->columnSpanFull()
                    ->columns([
                        'default' => 1,
                        'md' => 2,
                    ]),

                Tabs::make('Locales')
                    ->tabs([
                        Tab::make(__('admin.cms.tab_english'))
                            ->schema([
                                TextInput::make('title.en')
                                    ->label(__('admin.cms.field_title_en'))
                                    ->required()
                                    ->maxLength(255),
                                Textarea::make('description.en')
                                    ->label(__('admin.cms.field_description_en'))
                                    ->rows(3),
                                Repeater::make('features.en')
                                    ->label(__('admin.cms.field_features').' (English)')
                                    ->simple(
                                        TextInput::make('feature')->required()->maxLength(255),
                                    )
                                    ->reorderable()
                                    ->addActionLabel(__('admin.cms.field_features')),
                            ]),
                        Tab::make(__('admin.cms.tab_arabic'))
                            ->schema([
                                TextInput::make('title.ar')
                                    ->label(__('admin.cms.field_title_ar'))
                                    ->maxLength(255),
                                Textarea::make('description.ar')
                                    ->label(__('admin.cms.field_description_ar'))
                                    ->rows(3),
                                Repeater::make('features.ar')
                                    ->label(__('admin.cms.field_features').' (Arabic)')
                                    ->simple(
                                        TextInput::make('feature')->required()->maxLength(255),
                                    )
                                    ->reorderable()
                                    ->addActionLabel(__('admin.cms.field_features')),
                            ]),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                // Thumbnail = the main image (the photo the Services page
                // block shows); a service that still relies on its legacy
                // upload keeps showing that one instead of an empty cell.
                SpatieMediaLibraryImageColumn::make('main_image')
                    ->label(__('admin.cms.field_service_main_image'))
                    ->collection(fn (Service $record): string => $record->hasMedia(Service::MEDIA_MAIN_IMAGE)
                        ? Service::MEDIA_MAIN_IMAGE
                        : Service::MEDIA_LEGACY_IMAGE)
                    ->visibility('public')
                    ->circular(),
                TextColumn::make('title')
                    ->label(__('admin.cms.field_title_en'))
                    ->getStateUsing(fn (Service $record): string => $record->getTranslation('title', 'en') ?: $record->getTranslation('title', 'ar'))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('title->en', 'like', "%{$search}%")->orWhere('title->ar', 'like', "%{$search}%"))
                    ->limit(60),
                TextColumn::make('category.name')
                    ->label(__('admin.cms.field_category'))
                    ->getStateUsing(fn (Service $record): string => $record->category?->getTranslation('name', 'en') ?? '-')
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
                SelectFilter::make('service_category_id')
                    ->label(__('admin.cms.field_category'))
                    ->relationship('category', 'name'),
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
            'index' => ListServices::route('/'),
            'create' => CreateService::route('/create'),
            'edit' => EditService::route('/{record}/edit'),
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
