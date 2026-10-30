<?php

namespace App\Filament\Resources;

use App\Enums\ContentStatus;
use App\Filament\Resources\PageSectionItemResource\Pages\CreatePageSectionItem;
use App\Filament\Resources\PageSectionItemResource\Pages\EditPageSectionItem;
use App\Filament\Resources\PageSectionItemResource\Pages\ListPageSectionItems;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use App\Support\Filament\Forms\IconUpload;
use App\Support\Filament\Forms\ImageUpload;
use App\Support\Filament\Tables\Thumbnail;
use App\Support\Media\ContentIcon;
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

class PageSectionItemResource extends Resource
{
    protected static ?string $model = PageSectionItem::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static ?int $navigationSort = 6;

    /**
     * Hidden from the sidebar: section items are edited inline on their
     * parent section's form (PageSectionResource → SectionItemsRepeater), so
     * a global list mixing rows from every page and section would only
     * confuse the client. The resource itself stays registered — its model,
     * media, policy and routes are unchanged — for internal/direct use.
     */
    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.cms.page_section_items_navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.cms.page_section_items_model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.cms.page_section_items_plural_model_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.cms.navigation_group_content_management');
    }

    /** @return array<int, string> */
    protected static function sectionOptions(): array
    {
        return PageSection::query()
            ->with('page')
            ->get()
            ->mapWithKeys(fn (PageSection $section): array => [
                $section->id => ($section->page?->label ?? $section->page_id).' — '.$section->label,
            ])
            ->all();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make(__('admin.cms.section_settings'))
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
                    ->schema([
                        Select::make('page_section_id')
                            ->label(__('admin.cms.field_page_section'))
                            ->options(fn (): array => self::sectionOptions())
                            ->required()
                            ->searchable()
                            ->columnSpan(['default' => 1, 'sm' => 2]),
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
                        TextInput::make('link')
                            ->label(__('admin.cms.field_link'))
                            ->maxLength(255)
                            ->columnSpan(['default' => 1, 'sm' => 2]),
                        // The legacy icon slug. Kept editable because some
                        // rows written before the uploads still carry one,
                        // but it is not what the site draws — the uploaded
                        // file below is.
                        TextInput::make('icon')
                            ->label(__('admin.cms.field_icon_slug'))
                            ->helperText(__('admin.cms.field_icon_slug_helper'))
                            ->maxLength(100)
                            ->columnSpan(['default' => 1, 'sm' => 2]),
                    ]),

                // The same two slots the section's own inline editor offers,
                // so a row's mark can be set from either screen rather than
                // only from the section it belongs to.
                Section::make(__('admin.cms.section_icon'))
                    ->description(__('admin.cms.section_icon_body'))
                    ->schema([
                        IconUpload::pair(),
                    ]),

                Section::make(__('admin.cms.field_image'))
                    ->schema([
                        ImageUpload::make('image')
                            ->label(__('admin.cms.field_image'))
                            ->hiddenLabel()
                            ->columnSpanFull(),
                    ]),

                Tabs::make('Locales')
                    ->tabs([
                        Tab::make(__('admin.cms.tab_english'))
                            ->schema([
                                TextInput::make('title.en')
                                    ->label(__('admin.cms.field_title_en'))
                                    ->maxLength(255),
                                Textarea::make('description.en')
                                    ->label(__('admin.cms.field_description_en'))
                                    ->rows(4)
                                    ->maxLength(2000),
                            ]),
                        Tab::make(__('admin.cms.tab_arabic'))
                            ->schema([
                                TextInput::make('title.ar')
                                    ->label(__('admin.cms.field_title_ar'))
                                    ->maxLength(255),
                                Textarea::make('description.ar')
                                    ->label(__('admin.cms.field_description_ar'))
                                    ->rows(4)
                                    ->maxLength(2000),
                            ]),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                // A row's picture is whichever of its own collections holds
                // one: the large `image`, or — for the CMS cards whose mark
                // is an icon — its `icon_image`. Read from the record itself,
                // one collection at a time, so a row can never show another
                // row's artwork or another collection's file.
                Thumbnail::circular(
                    'image',
                    fn (PageSectionItem $record): string => $record->hasMedia('image')
                        ? 'image'
                        : ContentIcon::LIGHT_COLLECTION,
                )
                    ->label(__('admin.cms.field_image')),
                TextColumn::make('title')
                    ->label(__('admin.cms.field_title_en'))
                    ->getStateUsing(fn (PageSectionItem $record): string => $record->getTranslation('title', 'en') ?: $record->getTranslation('title', 'ar') ?: '-')
                    ->limit(60),
                TextColumn::make('pageSection.label')
                    ->label(__('admin.cms.field_page_section'))
                    ->getStateUsing(fn (PageSectionItem $record): string => ($record->pageSection?->page?->label ?? '').' — '.($record->pageSection?->label ?? ''))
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
                SelectFilter::make('page_section_id')
                    ->label(__('admin.cms.field_page_section'))
                    ->options(fn (): array => self::sectionOptions()),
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
            // Manually arranged: a section's rows are drawn in `sort_order`,
            // so the list shows them in the order a visitor meets them.
            ->defaultSort('sort_order');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPageSectionItems::route('/'),
            'create' => CreatePageSectionItem::route('/create'),
            'edit' => EditPageSectionItem::route('/{record}/edit'),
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
