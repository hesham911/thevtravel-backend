<?php

namespace App\Filament\Resources;

use App\Enums\ContentStatus;
use App\Filament\Resources\InterestResource\Pages\CreateInterest;
use App\Filament\Resources\InterestResource\Pages\EditInterest;
use App\Filament\Resources\InterestResource\Pages\ListInterests;
use App\Models\Interest;
use App\Support\Content\Forms\LocaleTabs;
use App\Support\Journeys\JourneyIcon;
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

/**
 * Interests — the chips the catalogue filters on ("Culture & History",
 * "Red Sea & Snorkeling"), each with the icon the chip draws.
 *
 * As small as Destinations and for the same reason: an interest is a name,
 * an icon and a position. The icon is chosen from the set the public site
 * actually ships artwork for, never typed.
 */
class InterestResource extends Resource
{
    protected static ?string $model = Interest::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static ?int $navigationSort = 9;

    public static function getNavigationLabel(): string
    {
        return __('admin.journeys.interests_navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.journeys.interests_model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.journeys.interests_plural_model_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.cms.navigation_group_content_management');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('admin.journeys.interests_model_label'))
                ->columns(2)
                ->schema([
                    TextInput::make('slug')
                        ->label(__('admin.journeys.field_slug'))
                        ->required()
                        ->maxLength(255)
                        ->alphaDash()
                        ->unique(Interest::class, 'slug', ignoreRecord: true),
                    Select::make('icon')
                        ->label(__('admin.journeys.field_icon'))
                        ->helperText(__('admin.journeys.field_icon_helper'))
                        ->options(JourneyIcon::interestOptions())
                        ->searchable()
                        ->native(false),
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

            Section::make(__('admin.journeys.section_content'))
                ->schema([
                    LocaleTabs::make(
                        'interest_locales',
                        fn (string $locale): array => [
                            TextInput::make("name.{$locale}")
                                ->label(__('admin.journeys.field_name'))
                                ->validationAttribute(__('admin.journeys.field_name').' ('.PublicLocales::nativeName($locale).')')
                                ->required($locale === PublicLocales::default())
                                ->maxLength(255),
                        ],
                    ),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('admin.journeys.field_name'))
                    ->getStateUsing(fn (Interest $record): string => self::translatedName($record))
                    ->description(fn (Interest $record): string => $record->slug)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query
                        ->where(function (Builder $query) use ($search): void {
                            $query->where('slug', 'like', "%{$search}%");

                            foreach (PublicLocales::content() as $locale) {
                                $query->orWhere("name->{$locale}", 'like', "%{$search}%");
                            }
                        })),
                TextColumn::make('icon')
                    ->label(__('admin.journeys.field_icon'))
                    ->badge()
                    ->color('gray'),
                TextColumn::make('journeys_count')
                    ->label(__('admin.journeys.column_journeys_count'))
                    ->counts('journeys')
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

    private static function translatedName(Interest $record): string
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
            'index' => ListInterests::route('/'),
            'create' => CreateInterest::route('/create'),
            'edit' => EditInterest::route('/{record}/edit'),
        ];
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()
            ->withoutGlobalScopes([SoftDeletingScope::class]);
    }
}
