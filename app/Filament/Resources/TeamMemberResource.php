<?php

namespace App\Filament\Resources;

use App\Enums\ContentStatus;
use App\Filament\Resources\TeamMemberResource\Pages\CreateTeamMember;
use App\Filament\Resources\TeamMemberResource\Pages\EditTeamMember;
use App\Filament\Resources\TeamMemberResource\Pages\ListTeamMembers;
use App\Models\TeamMember;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class TeamMemberResource extends Resource
{
    protected static ?string $model = TeamMember::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?int $navigationSort = 3;

    public static function getNavigationLabel(): string
    {
        return __('admin.cms.team_members_navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.cms.team_members_model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.cms.team_members_plural_model_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.cms.navigation_group_careers_team');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextInput::make('name.en')
                            ->label(__('admin.cms.field_name_en'))
                            ->required()
                            ->maxLength(255),
                        TextInput::make('name.ar')
                            ->label(__('admin.cms.field_name_ar'))
                            ->extraInputAttributes(['dir' => 'rtl'])
                            ->maxLength(255),
                        TextInput::make('role.en')
                            ->label(__('admin.cms.field_role_en'))
                            ->required()
                            ->maxLength(255),
                        TextInput::make('role.ar')
                            ->label(__('admin.cms.field_role_ar'))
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
                        KeyValue::make('social_links')
                            ->label(__('admin.cms.field_social_links'))
                            ->keyLabel('Platform')
                            ->valueLabel('URL')
                            ->columnSpanFull(),
                        SpatieMediaLibraryFileUpload::make('photo')
                            ->label(__('admin.cms.field_photo'))
                            ->collection('photo')
                            ->image()
                            ->acceptedFileTypes(config('media.image_mime_types', []))
                            ->maxSize(config('media.max_image_size_kb', 5 * 1024))
                            ->columnSpanFull(),
                    ])
                    ->columns(3),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('photo')
                    ->label(__('admin.cms.field_photo'))
                    ->state(fn (TeamMember $record): ?string => $record->getFirstMediaUrl('photo') ?: null)
                    ->circular(),
                TextColumn::make('name')
                    ->label(__('admin.cms.field_name_en'))
                    ->getStateUsing(fn (TeamMember $record): string => $record->getTranslation('name', 'en') ?: $record->getTranslation('name', 'ar'))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('name->en', 'like', "%{$search}%")->orWhere('name->ar', 'like', "%{$search}%"))
                    ->sortable(),
                TextColumn::make('role')
                    ->label(__('admin.cms.field_role_en'))
                    ->getStateUsing(fn (TeamMember $record): string => $record->getTranslation('role', 'en') ?: $record->getTranslation('role', 'ar')),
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
            'index' => ListTeamMembers::route('/'),
            'create' => CreateTeamMember::route('/create'),
            'edit' => EditTeamMember::route('/{record}/edit'),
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
