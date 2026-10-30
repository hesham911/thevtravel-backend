<?php

namespace App\Filament\Resources;

use App\Enums\NewsletterStatus;
use App\Filament\Resources\NewsletterSubscriberResource\Pages\EditNewsletterSubscriber;
use App\Filament\Resources\NewsletterSubscriberResource\Pages\ListNewsletterSubscribers;
use App\Models\NewsletterSubscriber;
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

class NewsletterSubscriberResource extends Resource
{
    protected static ?string $model = NewsletterSubscriber::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAtSymbol;

    protected static ?int $navigationSort = 23;

    public static function getNavigationLabel(): string
    {
        return __('admin.cms.newsletter_subscribers_navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.cms.newsletter_subscribers_model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.cms.newsletter_subscribers_plural_model_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.cms.navigation_group_marketing');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make(__('admin.cms.section_settings'))
                    ->schema([
                        TextInput::make('email')
                            ->label(__('admin.cms.field_email'))
                            ->email()
                            ->disabled(),
                        Select::make('status')
                            ->label(__('admin.cms.field_status'))
                            ->options([
                                NewsletterStatus::Subscribed->value => 'Subscribed',
                                NewsletterStatus::Unsubscribed->value => 'Unsubscribed',
                            ])
                            ->required(),
                    ])
                    ->columns(2),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('email')
                    ->label(__('admin.cms.field_email'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('admin.cms.field_status'))
                    ->badge()
                    ->color(fn (NewsletterStatus $state): string => match ($state) {
                        NewsletterStatus::Subscribed => 'success',
                        NewsletterStatus::Unsubscribed => 'gray',
                    }),
                TextColumn::make('subscribed_at')
                    ->label(__('admin.cms.field_subscribed_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('admin.cms.field_status'))
                    ->options([
                        NewsletterStatus::Subscribed->value => 'Subscribed',
                        NewsletterStatus::Unsubscribed->value => 'Unsubscribed',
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
            'index' => ListNewsletterSubscribers::route('/'),
            'edit' => EditNewsletterSubscriber::route('/{record}/edit'),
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
