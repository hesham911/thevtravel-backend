<?php

namespace App\Filament\Resources;

use App\Enums\ContentStatus;
use App\Filament\Resources\FaqResource\Pages\CreateFaq;
use App\Filament\Resources\FaqResource\Pages\EditFaq;
use App\Filament\Resources\FaqResource\Pages\ListFaqs;
use App\Models\Faq;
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
use Filament\Forms\Components\Textarea;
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

class FaqResource extends Resource
{
    protected static ?string $model = Faq::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQuestionMarkCircle;

    protected static ?int $navigationSort = 4;

    public static function getNavigationLabel(): string
    {
        return __('admin.cms.faqs_navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.cms.faqs_model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.cms.faqs_plural_model_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.cms.navigation_group_content_management');
    }

    /**
     * A question, its answer, and the categories it is filed under.
     *
     * The text is written one language at a time — one tab per public
     * content language, each holding that language's fields and nothing else
     * (see LocaleTabs). Everything shared between languages stays outside
     * the tabs and is stored once: the categories, the order and the
     * publication state.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make(__('admin.cms.section_settings'))
                    ->schema([
                        // A question may answer more than one of the FAQ
                        // page's filter chips, so this is a list, not a
                        // choice — and it is what the page filters on.
                        Select::make('categories')
                            ->label(__('admin.cms.field_categories'))
                            ->helperText(__('admin.cms.field_categories_helper'))
                            ->relationship('categories', 'name')
                            ->getOptionLabelFromRecordUsing(fn (FaqCategory $record): string => $record->getTranslation('name', app()->getLocale()) ?: $record->slug)
                            ->multiple()
                            ->preload()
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
                    ])
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 4]),

                // In a section like every other form's, rather than loose at
                // the foot of the page.
                Section::make(__('admin.cms.section_content'))
                    ->schema([
                        LocaleTabs::make('faq_locales', fn (string $locale): array => [
                            TextInput::make("question.{$locale}")
                                ->label(__('admin.cms.field_question'))
                                ->validationAttribute(__('admin.cms.field_question').' ('.PublicLocales::nativeName($locale).')')
                                ->required($locale === PublicLocales::default())
                                ->maxLength(500),
                            Textarea::make("answer.{$locale}")
                                ->label(__('admin.cms.field_answer'))
                                ->validationAttribute(__('admin.cms.field_answer').' ('.PublicLocales::nativeName($locale).')')
                                ->helperText(__('admin.cms.field_answer_helper'))
                                ->rows(8)
                                ->maxLength(4000),
                        ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('question')
                    ->label(__('admin.cms.field_question'))
                    ->getStateUsing(fn (Faq $record): string => $record->getTranslation('question', app()->getLocale()) ?: $record->getTranslation('question', PublicLocales::default()))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('question->en', 'like', "%{$search}%")->orWhere('question->ar', 'like', "%{$search}%"))
                    ->limit(80),
                TextColumn::make('categories.name')
                    ->label(__('admin.cms.field_categories'))
                    ->badge()
                    ->getStateUsing(fn (Faq $record): array => $record->categories
                        ->map(fn (FaqCategory $category): string => $category->getTranslation('name', app()->getLocale()) ?: $category->slug)
                        ->all()),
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
                SelectFilter::make('categories')
                    ->label(__('admin.cms.field_categories'))
                    ->relationship('categories', 'slug')
                    ->multiple(),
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
            ->defaultSort('sort_order')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('categories'));
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFaqs::route('/'),
            'create' => CreateFaq::route('/create'),
            'edit' => EditFaq::route('/{record}/edit'),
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
