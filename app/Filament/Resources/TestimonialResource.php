<?php

namespace App\Filament\Resources;

use App\Enums\ContentStatus;
use App\Filament\Resources\TestimonialResource\Pages\CreateTestimonial;
use App\Filament\Resources\TestimonialResource\Pages\EditTestimonial;
use App\Filament\Resources\TestimonialResource\Pages\ListTestimonials;
use App\Models\Testimonial;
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
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class TestimonialResource extends Resource
{
    protected static ?string $model = Testimonial::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleBottomCenterText;

    protected static ?int $navigationSort = 6;

    public static function getNavigationLabel(): string
    {
        return __('admin.cms.testimonials_navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.cms.testimonials_model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.cms.testimonials_plural_model_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.cms.navigation_group_content_management');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextInput::make('author_name')
                            ->label(__('admin.cms.field_author_name'))
                            ->required()
                            ->maxLength(255),
                        TextInput::make('author_role.en')
                            ->label(__('admin.cms.field_author_role_en'))
                            ->maxLength(255),
                        TextInput::make('author_role.ar')
                            ->label(__('admin.cms.field_author_role_ar'))
                            ->maxLength(255),
                        Select::make('rating')
                            ->label(__('admin.cms.field_rating'))
                            ->options([1 => '1', 2 => '2', 3 => '3', 4 => '4', 5 => '5'])
                            ->required()
                            ->default(5),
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
                        Textarea::make('review.en')
                            ->label(__('admin.cms.field_review_en'))
                            ->required()
                            ->maxLength(140)
                            // English letters only: \p{Latin} is deliberately avoided so
                            // accented letters (é, ñ, ç, ü) are rejected alongside Arabic.
                            ->rules(['regex:/^[A-Za-z\p{N}\p{P}\p{Zs}\r\n]+$/u'])
                            ->validationMessages([
                                'max' => __('admin.cms.field_review_en_max_error'),
                                'regex' => __('admin.cms.field_review_en_charset_error'),
                            ])
                            ->rows(3)
                            ->columnSpanFull(),
                        Textarea::make('review.ar')
                            ->label(__('admin.cms.field_review_ar'))
                            ->maxLength(140)
                            ->rules(['regex:/^[\p{Arabic}\p{N}\p{P}\p{Zs}\r\n]+$/u'])
                            ->validationMessages([
                                'max' => __('admin.cms.field_review_ar_max_error'),
                                'regex' => __('admin.cms.field_review_ar_charset_error'),
                            ])
                            ->rows(3)
                            ->columnSpanFull(),
                        SpatieMediaLibraryFileUpload::make('avatar')
                            ->label(__('admin.cms.field_avatar'))
                            ->collection('avatar')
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
                SpatieMediaLibraryImageColumn::make('avatar')
                    ->label(__('admin.cms.field_avatar'))
                    ->collection('avatar')
                    ->visibility('public')
                    ->circular(),
                TextColumn::make('author_name')
                    ->label(__('admin.cms.field_author_name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('review')
                    ->label(__('admin.cms.field_review_en'))
                    ->getStateUsing(fn (Testimonial $record): string => $record->getTranslation('review', 'en') ?: $record->getTranslation('review', 'ar'))
                    ->limit(60),
                TextColumn::make('rating')
                    ->label(__('admin.cms.field_rating'))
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
            'index' => ListTestimonials::route('/'),
            'create' => CreateTestimonial::route('/create'),
            'edit' => EditTestimonial::route('/{record}/edit'),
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
