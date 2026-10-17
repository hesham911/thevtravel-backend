<?php

namespace App\Filament\Resources;

use App\Enums\ContentStatus;
use App\Filament\Resources\ProjectResource\Pages\CreateProject;
use App\Filament\Resources\ProjectResource\Pages\EditProject;
use App\Filament\Resources\ProjectResource\Pages\ListProjects;
use App\Models\Project;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class ProjectResource extends Resource
{
    protected static ?string $model = Project::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBriefcase;

    protected static ?int $navigationSort = 1;

    public static function getNavigationLabel(): string
    {
        return __('admin.cms.projects_navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.cms.projects_model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.cms.projects_plural_model_label');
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
                        TextInput::make('client_name')
                            ->label(__('admin.cms.field_client_name'))
                            ->required()
                            ->maxLength(255),
                        TextInput::make('slug')
                            ->label(__('admin.cms.field_slug'))
                            ->required()
                            ->unique(Project::class, 'slug', ignoreRecord: true)
                            ->maxLength(255),
                        TextInput::make('external_url')
                            ->label(__('admin.cms.field_external_url'))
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
                        Toggle::make('is_featured')
                            ->label(__('admin.cms.field_is_featured')),
                        SpatieMediaLibraryFileUpload::make('cover')
                            ->label(__('admin.cms.field_cover'))
                            ->collection('cover')
                            ->image()
                            ->acceptedFileTypes(config('media.image_mime_types', []))
                            ->maxSize(config('media.max_image_size_kb', 5 * 1024))
                            ->columnSpanFull(),
                        SpatieMediaLibraryFileUpload::make('gallery')
                            ->label(__('admin.cms.field_gallery'))
                            ->collection('gallery')
                            ->image()
                            ->multiple()
                            ->reorderable()
                            ->acceptedFileTypes(config('media.image_mime_types', []))
                            ->maxSize(config('media.max_image_size_kb', 5 * 1024))
                            ->columnSpanFull(),
                    ])
                    ->columns(3),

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
                                    ->rows(4),
                            ]),
                        Tab::make(__('admin.cms.tab_arabic'))
                            ->schema([
                                TextInput::make('title.ar')
                                    ->label(__('admin.cms.field_title_ar'))
                                    ->maxLength(255),
                                Textarea::make('description.ar')
                                    ->label(__('admin.cms.field_description_ar'))
                                    ->rows(4),
                            ]),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('cover')
                    ->label(__('admin.cms.field_cover'))
                    ->state(fn (Project $record): ?string => $record->getFirstMediaUrl('cover') ?: null),
                TextColumn::make('client_name')
                    ->label(__('admin.cms.field_client_name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('slug')
                    ->label(__('admin.cms.field_slug'))
                    ->searchable(),
                TextColumn::make('title')
                    ->label(__('admin.cms.field_title_en'))
                    ->getStateUsing(fn (Project $record): string => $record->getTranslation('title', 'en') ?: $record->getTranslation('title', 'ar'))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('title->en', 'like', "%{$search}%")->orWhere('title->ar', 'like', "%{$search}%"))
                    ->limit(60),
                IconColumn::make('is_featured')
                    ->label(__('admin.cms.field_is_featured'))
                    ->boolean(),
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
                TernaryFilter::make('is_featured')
                    ->label(__('admin.cms.field_is_featured')),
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
            'index' => ListProjects::route('/'),
            'create' => CreateProject::route('/create'),
            'edit' => EditProject::route('/{record}/edit'),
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
