<?php

namespace App\Filament\Resources;

use App\Enums\EmploymentType;
use App\Enums\JobStatus;
use App\Enums\WorkType;
use App\Filament\Resources\JobPostingResource\Pages\CreateJobPosting;
use App\Filament\Resources\JobPostingResource\Pages\EditJobPosting;
use App\Filament\Resources\JobPostingResource\Pages\ListJobPostings;
use App\Models\JobPosting;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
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
use Illuminate\Support\Str;

class JobPostingResource extends Resource
{
    protected static ?string $model = JobPosting::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static ?int $navigationSort = 1;

    public static function getNavigationLabel(): string
    {
        return __('admin.cms.job_postings_navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.cms.job_postings_model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.cms.job_postings_plural_model_label');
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
                        TextInput::make('slug')
                            ->label(__('admin.cms.field_slug'))
                            ->required()
                            ->unique(JobPosting::class, 'slug', ignoreRecord: true)
                            ->maxLength(255),
                        Select::make('work_type')
                            ->label(__('admin.cms.field_work_type'))
                            ->options([
                                WorkType::Onsite->value => __('admin.cms.work_type_onsite'),
                                WorkType::Remote->value => __('admin.cms.work_type_remote'),
                                WorkType::Hybrid->value => __('admin.cms.work_type_hybrid'),
                            ])
                            ->required(),
                        Select::make('employment_type')
                            ->label(__('admin.cms.field_employment_type'))
                            ->options([
                                EmploymentType::FullTime->value => __('admin.cms.employment_type_full_time'),
                                EmploymentType::PartTime->value => __('admin.cms.employment_type_part_time'),
                            ])
                            ->required(),
                        Select::make('status')
                            ->label(__('admin.cms.field_status'))
                            ->options([
                                JobStatus::Open->value => __('admin.cms.job_status_open'),
                                JobStatus::Closed->value => __('admin.cms.job_status_closed'),
                            ])
                            ->required()
                            ->default(JobStatus::Open->value),
                        DateTimePicker::make('posted_at')
                            ->label(__('admin.cms.field_posted_at'))
                            ->default(now()),
                        TextInput::make('sort_order')
                            ->label(__('admin.cms.field_sort_order'))
                            ->integer()
                            ->default(0),
                    ])
                    ->columns(3),

                Tabs::make('Locales')
                    ->tabs([
                        Tab::make(__('admin.cms.tab_english'))
                            ->schema([
                                TextInput::make('title.en')
                                    ->label(__('admin.cms.field_title_en'))
                                    ->required()
                                    ->maxLength(255),
                                TextInput::make('location.en')
                                    ->label(__('admin.cms.field_location_en'))
                                    ->required()
                                    ->maxLength(255),
                                Textarea::make('company_about.en')
                                    ->label(__('admin.cms.field_company_about_en'))
                                    ->rows(3),
                                Textarea::make('description.en')
                                    ->label(__('admin.cms.field_description_en'))
                                    ->rows(4),
                                Repeater::make('min_qualifications.en')
                                    ->label(__('admin.cms.field_min_qualifications_en'))
                                    ->simple(TextInput::make('item')->required()->maxLength(255))
                                    ->reorderable(),
                                Repeater::make('preferred_qualifications.en')
                                    ->label(__('admin.cms.field_preferred_qualifications_en'))
                                    ->simple(TextInput::make('item')->required()->maxLength(255))
                                    ->reorderable(),
                            ]),
                        Tab::make(__('admin.cms.tab_arabic'))
                            ->schema([
                                TextInput::make('title.ar')
                                    ->label(__('admin.cms.field_title_ar'))
                                    ->maxLength(255),
                                TextInput::make('location.ar')
                                    ->label(__('admin.cms.field_location_ar'))
                                    ->maxLength(255),
                                Textarea::make('company_about.ar')
                                    ->label(__('admin.cms.field_company_about_ar'))
                                    ->rows(3),
                                Textarea::make('description.ar')
                                    ->label(__('admin.cms.field_description_ar'))
                                    ->rows(4),
                                Repeater::make('min_qualifications.ar')
                                    ->label(__('admin.cms.field_min_qualifications_ar'))
                                    ->simple(TextInput::make('item')->maxLength(255))
                                    ->reorderable(),
                                Repeater::make('preferred_qualifications.ar')
                                    ->label(__('admin.cms.field_preferred_qualifications_ar'))
                                    ->simple(TextInput::make('item')->maxLength(255))
                                    ->reorderable(),
                            ]),
                    ])
                    ->columnSpanFull(),

                // Optional per-posting overrides. Left blank, the public
                // detail endpoint falls back to the job title and a trimmed
                // description (see JobPosting::resolvedMetaTitle()).
                Section::make(__('admin.cms.section_seo'))
                    ->description(__('admin.cms.job_postings_seo_helper'))
                    ->schema([
                        TextInput::make('meta_title.en')
                            ->label(__('admin.cms.field_meta_title_en'))
                            ->maxLength(255),
                        TextInput::make('meta_title.ar')
                            ->label(__('admin.cms.field_meta_title_ar'))
                            ->maxLength(255),
                        TextInput::make('meta_description.en')
                            ->label(__('admin.cms.field_meta_description_en'))
                            ->maxLength(500),
                        TextInput::make('meta_description.ar')
                            ->label(__('admin.cms.field_meta_description_ar'))
                            ->maxLength(500),
                    ])
                    ->columns(2)
                    ->collapsible()
                    ->collapsed(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')
                    ->label(__('admin.cms.field_title_en'))
                    ->getStateUsing(fn (JobPosting $record): string => $record->getTranslation('title', 'en') ?: $record->getTranslation('title', 'ar'))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('title->en', 'like', "%{$search}%")->orWhere('title->ar', 'like', "%{$search}%"))
                    ->limit(60),
                TextColumn::make('work_type')
                    ->label(__('admin.cms.field_work_type'))
                    ->badge()
                    ->formatStateUsing(fn (WorkType $state): string => Str::headline($state->value)),
                TextColumn::make('applications_count')
                    ->label(__('admin.cms.job_applications_navigation_label'))
                    ->counts('applications')
                    ->sortable(),
                TextColumn::make('posted_at')
                    ->label(__('admin.cms.field_posted_at'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('admin.cms.field_status'))
                    ->badge()
                    ->color(fn (JobStatus $state): string => match ($state) {
                        JobStatus::Open => 'success',
                        JobStatus::Closed => 'gray',
                    }),
            ])
            ->filters([
                SelectFilter::make('work_type')
                    ->label(__('admin.cms.field_work_type'))
                    ->options([
                        WorkType::Onsite->value => __('admin.cms.work_type_onsite'),
                        WorkType::Remote->value => __('admin.cms.work_type_remote'),
                        WorkType::Hybrid->value => __('admin.cms.work_type_hybrid'),
                    ]),
                SelectFilter::make('status')
                    ->label(__('admin.cms.field_status'))
                    ->options([
                        JobStatus::Open->value => __('admin.cms.job_status_open'),
                        JobStatus::Closed->value => __('admin.cms.job_status_closed'),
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
            ->defaultSort('posted_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListJobPostings::route('/'),
            'create' => CreateJobPosting::route('/create'),
            'edit' => EditJobPosting::route('/{record}/edit'),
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
