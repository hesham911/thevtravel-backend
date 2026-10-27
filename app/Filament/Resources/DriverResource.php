<?php

namespace App\Filament\Resources;

use App\Filament\Resources\DriverResource\Pages\CreateDriver;
use App\Filament\Resources\DriverResource\Pages\EditDriver;
use App\Filament\Resources\DriverResource\Pages\ListDrivers;
use App\Filament\Resources\DriverResource\Pages\ViewDriver;
use App\Filament\Resources\DriverResource\RelationManagers\PreviousBookingsRelationManager;
use App\Filament\Resources\DriverResource\RelationManagers\UpcomingBookingsRelationManager;
use App\Models\Driver;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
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
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * The driver roster.
 *
 * A driver and their car are one form because they are one thing in this
 * operation: the same person always arrives in the same vehicle. There is no
 * Vehicles resource and no vehicle relationship to manage.
 *
 * Drivers have no accounts. Nothing here creates a login, sends an
 * invitation or exposes a driver-facing screen — `is_active` is the only
 * switch that affects dispatch, and it affects it by making the driver
 * unavailable for new assignments while leaving every trip they have
 * already run exactly as it was.
 *
 * Bulk deletion is deliberately absent from the table: whether a driver may
 * be deleted depends on that driver's own booking history (see
 * DriverPolicy::delete), which one answer for a whole selection cannot
 * express.
 */
class DriverResource extends Resource
{
    protected static ?string $model = Driver::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getNavigationLabel(): string
    {
        return __('admin.transportation.drivers_navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.transportation.drivers_model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.transportation.drivers_plural_model_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.transportation.navigation_group');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('admin.transportation.section_driver'))
                ->columns(2)
                ->schema([
                    TextInput::make('name')
                        ->label(__('admin.transportation.field_name'))
                        ->required()
                        ->maxLength(255),
                    TextInput::make('phone_number')
                        ->label(__('admin.transportation.field_phone_number'))
                        ->tel()
                        ->required()
                        ->maxLength(32),
                    TextInput::make('whatsapp_number')
                        ->label(__('admin.transportation.field_whatsapp_number'))
                        ->tel()
                        ->maxLength(32),
                ]),

            Section::make(__('admin.transportation.section_vehicle'))
                ->description(__('admin.transportation.field_vehicle'))
                ->columns(2)
                ->schema([
                    TextInput::make('car_type')
                        ->label(__('admin.transportation.field_car_type'))
                        ->required()
                        ->maxLength(100),
                    TextInput::make('car_make_model')
                        ->label(__('admin.transportation.field_car_make_model'))
                        ->required()
                        ->maxLength(150),
                    TextInput::make('license_plate')
                        ->label(__('admin.transportation.field_license_plate'))
                        ->required()
                        ->maxLength(32),
                    TextInput::make('passenger_capacity')
                        ->label(__('admin.transportation.field_passenger_capacity'))
                        ->numeric()
                        ->required()
                        ->minValue(1)
                        ->maxValue(60),
                    TextInput::make('luggage_capacity')
                        ->label(__('admin.transportation.field_luggage_capacity'))
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(60),
                ]),

            Section::make(__('admin.transportation.section_internal'))
                ->schema([
                    Toggle::make('is_active')
                        ->label(__('admin.transportation.field_is_active'))
                        ->default(true),
                    Textarea::make('internal_notes')
                        ->label(__('admin.transportation.field_internal_notes'))
                        ->rows(3)
                        ->maxLength(2000)
                        ->columnSpanFull(),
                ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('admin.transportation.section_driver'))
                ->columns(2)
                ->schema([
                    TextEntry::make('name')->label(__('admin.transportation.field_name')),
                    IconEntry::make('is_active')
                        ->label(__('admin.transportation.field_is_active'))
                        ->boolean(),
                    TextEntry::make('phone_number')->label(__('admin.transportation.field_phone_number')),
                    TextEntry::make('whatsapp_number')
                        ->label(__('admin.transportation.field_whatsapp_number'))
                        ->placeholder('-'),
                ]),

            Section::make(__('admin.transportation.section_vehicle'))
                ->columns(2)
                ->schema([
                    TextEntry::make('car_type')->label(__('admin.transportation.field_car_type')),
                    TextEntry::make('car_make_model')->label(__('admin.transportation.field_car_make_model')),
                    TextEntry::make('license_plate')->label(__('admin.transportation.field_license_plate')),
                    TextEntry::make('passenger_capacity')->label(__('admin.transportation.field_passenger_capacity')),
                    TextEntry::make('luggage_capacity')
                        ->label(__('admin.transportation.field_luggage_capacity'))
                        ->placeholder('-'),
                ]),

            Section::make(__('admin.transportation.section_internal'))
                ->schema([
                    TextEntry::make('internal_notes')
                        ->label(__('admin.transportation.field_internal_notes'))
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
                    ->label(__('admin.transportation.field_name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('phone_number')
                    ->label(__('admin.transportation.field_phone_number'))
                    ->searchable(),
                TextColumn::make('car_make_model')
                    ->label(__('admin.transportation.field_car_make_model'))
                    ->searchable()
                    ->description(fn (Driver $record): string => $record->car_type),
                TextColumn::make('license_plate')
                    ->label(__('admin.transportation.field_license_plate'))
                    ->searchable(),
                TextColumn::make('passenger_capacity')
                    ->label(__('admin.transportation.field_passenger_capacity'))
                    ->sortable(),
                TextColumn::make('upcoming_bookings_count')
                    ->label(__('admin.transportation.field_upcoming_bookings'))
                    ->counts('upcomingBookings'),
                IconColumn::make('is_active')
                    ->label(__('admin.transportation.field_is_active'))
                    ->boolean()
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label(__('admin.transportation.filter_active')),
                SelectFilter::make('car_type')
                    ->label(__('admin.transportation.field_car_type'))
                    ->options(fn (): array => Driver::query()
                        ->distinct()
                        ->orderBy('car_type')
                        ->pluck('car_type', 'car_type')
                        ->all()),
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
            ->defaultSort('name');
    }

    public static function getRelations(): array
    {
        return [
            UpcomingBookingsRelationManager::class,
            PreviousBookingsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDrivers::route('/'),
            'create' => CreateDriver::route('/create'),
            'view' => ViewDriver::route('/{record}'),
            'edit' => EditDriver::route('/{record}/edit'),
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
