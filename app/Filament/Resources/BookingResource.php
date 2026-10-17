<?php

namespace App\Filament\Resources;

use App\Enums\BookingStatus;
use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\BookingResource\Pages\ListBookings;
use App\Filament\Resources\BookingResource\Pages\ViewBooking;
use App\Models\Booking;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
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

class BookingResource extends Resource
{
    protected static ?string $model = Booking::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?int $navigationSort = 1;

    public static function getNavigationLabel(): string
    {
        return __('admin.cms.bookings_navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.cms.bookings_model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.cms.bookings_plural_model_label');
    }

    /**
     * Bookings is a standalone sidebar item (no group), pinned right after
     * the Dashboard so the operational queue stays visible at a glance.
     */
    public static function getNavigationGroup(): ?string
    {
        return null;
    }

    private static function statusOptions(): array
    {
        return [
            BookingStatus::Pending->value => __('admin.cms.booking_status_pending'),
            BookingStatus::Confirmed->value => __('admin.cms.booking_status_confirmed'),
            BookingStatus::Cancelled->value => __('admin.cms.booking_status_cancelled'),
            BookingStatus::Completed->value => __('admin.cms.booking_status_completed'),
        ];
    }

    private static function statusColor(BookingStatus $state): string
    {
        return match ($state) {
            BookingStatus::Pending => 'warning',
            BookingStatus::Confirmed => 'success',
            BookingStatus::Cancelled => 'danger',
            BookingStatus::Completed => 'gray',
        };
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('admin.cms.section_basic'))
                    ->schema([
                        TextInput::make('full_name')->label(__('admin.cms.field_full_name'))->disabled(),
                        TextInput::make('email')->label(__('admin.cms.field_email'))->disabled(),
                        TextInput::make('phone_number')->label(__('admin.cms.field_phone_number'))->disabled(),
                    ])
                    ->columns(3),

                Section::make('Admin')
                    ->schema([
                        Select::make('status')
                            ->label(__('admin.cms.field_status'))
                            ->options(self::statusOptions())
                            ->required(),
                    ]),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('admin.cms.section_basic'))
                    ->schema([
                        TextEntry::make('full_name')->label(__('admin.cms.field_full_name')),
                        TextEntry::make('email')->label(__('admin.cms.field_email')),
                        TextEntry::make('phone_number')->label(__('admin.cms.field_phone_number')),
                        TextEntry::make('scheduled_at')->label(__('admin.cms.field_scheduled_at'))->dateTime(),
                        TextEntry::make('duration_minutes')->label(__('admin.cms.field_duration_minutes')),
                        TextEntry::make('notes')->label(__('admin.cms.field_notes'))->placeholder('-')->columnSpanFull(),
                        TextEntry::make('status')
                            ->label(__('admin.cms.field_status'))
                            ->badge()
                            ->color(fn (BookingStatus $state): string => self::statusColor($state)),
                        TextEntry::make('confirmedBy.name')->label(__('admin.cms.field_confirmed_by'))->placeholder('-'),
                    ])
                    ->columns(2),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('full_name')
                    ->label(__('admin.cms.field_full_name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('email')
                    ->label(__('admin.cms.field_email'))
                    ->searchable(),
                TextColumn::make('scheduled_at')
                    ->label(__('admin.cms.field_scheduled_at'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('admin.cms.field_status'))
                    ->badge()
                    ->color(fn (BookingStatus $state): string => self::statusColor($state)),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('admin.cms.field_status'))
                    ->options(self::statusOptions()),
                TrashedFilter::make(),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                ]),
            ])
            ->defaultSort('scheduled_at', 'asc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBookings::route('/'),
            'view' => ViewBooking::route('/{record}'),
            'edit' => EditBooking::route('/{record}/edit'),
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
