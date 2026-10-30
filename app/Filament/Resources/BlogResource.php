<?php

namespace App\Filament\Resources;

use App\Enums\ContentStatus;
use App\Filament\Resources\BlogResource\Pages\CreateBlog;
use App\Filament\Resources\BlogResource\Pages\EditBlog;
use App\Filament\Resources\BlogResource\Pages\ListBlogs;
use App\Models\Blog;
use App\Models\BlogCategory;
use App\Support\Filament\Forms\ImageUpload;
use App\Support\Filament\Tables\Thumbnail;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class BlogResource extends Resource
{
    protected static ?string $model = Blog::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedNewspaper;

    protected static ?int $navigationSort = 2;

    public static function getNavigationLabel(): string
    {
        return __('admin.cms.blogs_navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.cms.blogs_model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.cms.blogs_plural_model_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.cms.navigation_group_content_management');
    }

    /**
     * Hidden from the sidebar: the Blog module stays fully functional —
     * routes, resource pages, and authorization are unchanged — but the
     * admin panel no longer advertises it in the navigation.
     */
    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    /**
     * Whether the current admin may change a post's publication state —
     * publish, archive, or set published_at. Held separately from
     * content.update, which only covers editing the post's content.
     *
     * The publication-state fields are gated on this, as are the publish and
     * archive actions on EditBlog, and both Blog pages re-check it before
     * writing.
     */
    public static function canManagePublicationState(): bool
    {
        return (bool) auth('admin')->user()?->holdsPermission('content.publish');
    }

    /**
     * The publication-state attributes an admin without content.publish may
     * never write. Used by CreateBlog and EditBlog to strip them from a
     * submitted payload.
     *
     * @return array<int, string>
     */
    public static function publicationStateAttributes(): array
    {
        return ['status', 'published_at'];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Tabs::make('Locales')
                    ->tabs([
                        Tab::make(__('admin.cms.tab_english'))
                            // The headline and its excerpt are one line of
                            // fields; the body below them takes the width.
                            ->columns(['default' => 1, 'lg' => 2])
                            ->schema([
                                TextInput::make('title.en')
                                    ->label(__('admin.cms.field_title_en'))
                                    ->required()
                                    ->maxLength(255),
                                TextInput::make('excerpt.en')
                                    ->label(__('admin.cms.field_excerpt_en'))
                                    ->maxLength(500),
                                RichEditor::make('content.en')
                                    ->label(__('admin.cms.field_content_en'))
                                    ->columnSpanFull(),
                                TextInput::make('meta_title.en')
                                    ->label(__('admin.cms.field_meta_title_en'))
                                    ->maxLength(255),
                                TextInput::make('meta_description.en')
                                    ->label(__('admin.cms.field_meta_description_en'))
                                    ->maxLength(500),
                            ]),
                        Tab::make(__('admin.cms.tab_arabic'))
                            ->columns(['default' => 1, 'lg' => 2])
                            ->schema([
                                TextInput::make('title.ar')
                                    ->label(__('admin.cms.field_title_ar'))
                                    ->maxLength(255),
                                TextInput::make('excerpt.ar')
                                    ->label(__('admin.cms.field_excerpt_ar'))
                                    ->maxLength(500),
                                RichEditor::make('content.ar')
                                    ->label(__('admin.cms.field_content_ar'))
                                    ->columnSpanFull(),
                                TextInput::make('meta_title.ar')
                                    ->label(__('admin.cms.field_meta_title_ar'))
                                    ->maxLength(255),
                                TextInput::make('meta_description.ar')
                                    ->label(__('admin.cms.field_meta_description_ar'))
                                    ->maxLength(500),
                            ]),
                    ])
                    ->columnSpanFull(),

                Section::make(__('admin.cms.section_cover_image'))
                    ->schema([
                        ImageUpload::make('cover')
                            ->label(__('admin.cms.field_cover'))
                            ->hiddenLabel()
                            ->columnSpanFull(),
                    ]),

                Section::make(__('admin.cms.section_publish'))
                    ->schema([
                        Select::make('blog_category_id')
                            ->label(__('admin.cms.field_category'))
                            ->options(BlogCategory::query()->whereNotNull('name')->pluck('name', 'id')->map(fn ($name) => is_array($name) ? ($name['en'] ?? $name['ar'] ?? '') : $name))
                            ->nullable()
                            ->searchable(),
                        TextInput::make('slug')
                            ->label(__('admin.cms.field_slug'))
                            ->required()
                            ->unique(Blog::class, 'slug', ignoreRecord: true)
                            ->maxLength(255),
                        // Publication state is gated on content.publish, not
                        // content.update: an editor may rewrite a post without
                        // being able to put it live. Disabling keeps the current
                        // value visible and still dehydrated, and CreateBlog /
                        // EditBlog re-assert it server-side so a crafted
                        // Livewire payload cannot set it either.
                        Select::make('status')
                            ->label(__('admin.cms.field_status'))
                            ->options([
                                ContentStatus::Draft->value => __('admin.cms.status_draft'),
                                ContentStatus::Published->value => __('admin.cms.status_published'),
                                ContentStatus::Archived->value => __('admin.cms.status_archived'),
                            ])
                            ->required()
                            ->default(ContentStatus::Draft->value)
                            ->disabled(fn (): bool => ! static::canManagePublicationState()),
                        DateTimePicker::make('published_at')
                            ->label(__('admin.cms.field_published_at'))
                            ->nullable()
                            ->disabled(fn (): bool => ! static::canManagePublicationState()),
                    ])
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 4]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Thumbnail::square('cover', 'cover')
                    ->label(__('admin.cms.field_cover')),
                TextColumn::make('title')
                    ->label(__('admin.cms.field_title_en'))
                    ->getStateUsing(fn (Blog $record): string => $record->getTranslation('title', 'en') ?: $record->getTranslation('title', 'ar'))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('title->en', 'like', "%{$search}%")->orWhere('title->ar', 'like', "%{$search}%"))
                    ->limit(60),
                TextColumn::make('category.name')
                    ->label(__('admin.cms.field_category'))
                    ->getStateUsing(fn (Blog $record): string => $record->category?->getTranslation('name', 'en') ?? '-')
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('admin.cms.field_status'))
                    ->badge()
                    ->color(fn (ContentStatus $state): string => match ($state) {
                        ContentStatus::Published => 'success',
                        ContentStatus::Draft => 'warning',
                        ContentStatus::Archived => 'gray',
                    }),
                TextColumn::make('published_at')
                    ->label(__('admin.cms.field_published_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('blog_category_id')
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
            ->defaultSort('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBlogs::route('/'),
            'create' => CreateBlog::route('/create'),
            'edit' => EditBlog::route('/{record}/edit'),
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
