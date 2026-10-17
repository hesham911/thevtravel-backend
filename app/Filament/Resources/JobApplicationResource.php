<?php

namespace App\Filament\Resources;

use App\Enums\JobApplicationStatus;
use App\Filament\Resources\JobApplicationResource\Pages\EditJobApplication;
use App\Filament\Resources\JobApplicationResource\Pages\ListJobApplications;
use App\Filament\Resources\JobApplicationResource\Pages\ViewJobApplication;
use App\Models\JobApplication;
use App\Models\JobPosting;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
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

class JobApplicationResource extends Resource
{
    protected static ?string $model = JobApplication::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?int $navigationSort = 2;

    public static function getNavigationLabel(): string
    {
        return __('admin.cms.job_applications_navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.cms.job_applications_model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.cms.job_applications_plural_model_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.cms.navigation_group_careers_team');
    }

    private static function statusOptions(): array
    {
        return [
            JobApplicationStatus::New->value => __('admin.cms.job_application_status_new'),
            JobApplicationStatus::Reviewed->value => __('admin.cms.job_application_status_reviewed'),
            JobApplicationStatus::Shortlisted->value => __('admin.cms.job_application_status_shortlisted'),
            JobApplicationStatus::Rejected->value => __('admin.cms.job_application_status_rejected'),
            JobApplicationStatus::Hired->value => __('admin.cms.job_application_status_hired'),
        ];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('admin.cms.section_basic'))
                    ->schema([
                        TextInput::make('full_name')->label(__('admin.cms.field_full_name'))->disabled(),
                        TextInput::make('phone_number')->label(__('admin.cms.field_phone_number'))->disabled(),
                        TextInput::make('linkedin_url')->label(__('admin.cms.field_linkedin_url'))->disabled(),
                        TextInput::make('expected_salary')->label(__('admin.cms.field_expected_salary'))->disabled(),
                        TextInput::make('notice_period')->label(__('admin.cms.field_notice_period'))->disabled(),
                    ])
                    ->columns(2),

                Section::make('Admin Review')
                    ->schema([
                        Select::make('status')
                            ->label(__('admin.cms.field_status'))
                            ->options(self::statusOptions())
                            ->required(),
                        Textarea::make('admin_note')
                            ->label(__('admin.cms.field_admin_note'))
                            ->rows(3)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('admin.cms.section_basic'))
                    ->schema([
                        TextEntry::make('jobPosting.title')
                            ->label(__('admin.cms.field_job_posting'))
                            ->getStateUsing(fn (JobApplication $record): string => $record->jobPosting?->getTranslation('title', 'en') ?? '-'),
                        TextEntry::make('full_name')->label(__('admin.cms.field_full_name')),
                        TextEntry::make('phone_number')->label(__('admin.cms.field_phone_number')),
                        TextEntry::make('linkedin_url')->label(__('admin.cms.field_linkedin_url'))->placeholder('-'),
                        TextEntry::make('expected_salary')->label(__('admin.cms.field_expected_salary'))->placeholder('-'),
                        TextEntry::make('notice_period')->label(__('admin.cms.field_notice_period'))->placeholder('-'),
                        TextEntry::make('notify_future_openings')
                            ->label(__('admin.cms.field_notify_future_openings'))
                            ->formatStateUsing(fn (bool $state): string => $state ? 'Yes' : 'No'),
                        TextEntry::make('cv_url')
                            ->label(__('admin.cms.field_cv'))
                            ->getStateUsing(fn (JobApplication $record): ?string => $record->getFirstMediaUrl('cv') ?: null)
                            ->placeholder('-')
                            ->url(fn (JobApplication $record): ?string => $record->getFirstMediaUrl('cv') ?: null)
                            ->openUrlInNewTab(),
                        TextEntry::make('status')
                            ->label(__('admin.cms.field_status'))
                            ->badge()
                            ->color(fn (JobApplicationStatus $state): string => match ($state) {
                                JobApplicationStatus::New => 'info',
                                JobApplicationStatus::Reviewed => 'warning',
                                JobApplicationStatus::Shortlisted => 'primary',
                                JobApplicationStatus::Hired => 'success',
                                JobApplicationStatus::Rejected => 'danger',
                            }),
                        TextEntry::make('created_at')->label('Applied At')->dateTime(),
                    ])
                    ->columns(2),

                Section::make('Admin Review')
                    ->schema([
                        TextEntry::make('admin_note')->label(__('admin.cms.field_admin_note'))->placeholder('-')->columnSpanFull(),
                        TextEntry::make('reviewedBy.name')->label(__('admin.cms.field_reviewed_by'))->placeholder('-'),
                        TextEntry::make('reviewed_at')->label(__('admin.cms.field_reviewed_at'))->dateTime()->placeholder('-'),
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
                TextColumn::make('jobPosting.title')
                    ->label(__('admin.cms.field_job_posting'))
                    ->getStateUsing(fn (JobApplication $record): string => $record->jobPosting?->getTranslation('title', 'en') ?? '-'),
                TextColumn::make('phone_number')
                    ->label(__('admin.cms.field_phone_number'))
                    ->searchable(),
                TextColumn::make('status')
                    ->label(__('admin.cms.field_status'))
                    ->badge()
                    ->color(fn (JobApplicationStatus $state): string => match ($state) {
                        JobApplicationStatus::New => 'info',
                        JobApplicationStatus::Reviewed => 'warning',
                        JobApplicationStatus::Shortlisted => 'primary',
                        JobApplicationStatus::Hired => 'success',
                        JobApplicationStatus::Rejected => 'danger',
                    }),
                TextColumn::make('created_at')
                    ->label('Applied At')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('job_posting_id')
                    ->label(__('admin.cms.field_job_posting'))
                    ->options(fn (): array => JobPosting::query()->get()->mapWithKeys(fn (JobPosting $job): array => [$job->id => $job->getTranslation('title', 'en')])->all()),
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
            ->defaultSort('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListJobApplications::route('/'),
            'view' => ViewJobApplication::route('/{record}'),
            'edit' => EditJobApplication::route('/{record}/edit'),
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
