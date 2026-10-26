<?php

namespace App\Filament\Resources;

use App\Content\ContentIcons;
use App\Enums\ContentStatus;
use App\Filament\Resources\FaqCategoryResource\Pages\CreateFaqCategory;
use App\Filament\Resources\FaqCategoryResource\Pages\EditFaqCategory;
use App\Filament\Resources\FaqCategoryResource\Pages\ListFaqCategories;
use App\Models\FaqCategory;
use App\Support\Content\Forms\LocaleTabs;
use App\Support\Localization\PublicLocales;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class FaqCategoryResource extends Resource
{
    protected static ?string $model = FaqCategory::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFolderOpen;

    protected static ?int $navigationSort = 5;

    public static function getNavigationLabel(): string
    {
        return __('admin.cms.faq_categories_navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.cms.faq_categories_model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.cms.faq_categories_plural_model_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.cms.navigation_group_content_management');
    }

    /**
     * A filter chip on the FAQ page: its name in each public content
     * language, the mark it draws, and where it sits among the others.
     *
     * The slug is what a question's category is matched on and what the
     * frontend's links carry, so it is shared across languages and changing
     * it changes what those links mean.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                LocaleTabs::make('faq_category_locales', fn (string $locale): array => [
                    TextInput::make("name.{$locale}")
                        ->label(__('admin.cms.field_name'))
                        ->validationAttribute(__('admin.cms.field_name').' ('.PublicLocales::nativeName($locale).')')
                        ->required($locale === PublicLocales::default())
                        ->maxLength(255),
                    TextInput::make("description.{$locale}")
                        ->label(__('admin.cms.field_description'))
                        ->validationAttribute(__('admin.cms.field_description').' ('.PublicLocales::nativeName($locale).')')
                        ->maxLength(500),
                ]),

                Section::make()
                    ->schema([
                        TextInput::make('slug')
                            ->label(__('admin.cms.field_slug'))
                            ->helperText(__('admin.cms.field_category_slug_helper'))
                            ->required()
                            ->unique(FaqCategory::class, 'slug', ignoreRecord: true)
                            ->maxLength(255),
                        Select::make('icon')
                            ->label(__('admin.cms.field_icon'))
                            ->helperText(__('admin.cms.field_category_icon_helper'))
                            ->options(ContentIcons::options())
                            ->searchable()
                            ->native(false)
                            ->placeholder(__('admin.cms.field_icon_none')),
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
                    ->columns(4),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('admin.cms.field_name'))
                    ->getStateUsing(fn (FaqCategory $record): string => $record->getTranslation('name', app()->getLocale()) ?: $record->getTranslation('name', PublicLocales::default()))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('name->en', 'like', "%{$search}%")->orWhere('name->ar', 'like', "%{$search}%"))
                    ->sortable(),
                TextColumn::make('slug')
                    ->label(__('admin.cms.field_slug'))
                    ->searchable(),
                TextColumn::make('icon')
                    ->label(__('admin.cms.field_icon'))
                    ->badge()
                    ->placeholder('—'),
                TextColumn::make('faqs_count')
                    ->label(__('admin.cms.faqs_plural_model_label'))
                    ->counts('faqs')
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
            'index' => ListFaqCategories::route('/'),
            'create' => CreateFaqCategory::route('/create'),
            'edit' => EditFaqCategory::route('/{record}/edit'),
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
