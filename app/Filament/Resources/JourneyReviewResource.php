<?php

namespace App\Filament\Resources;

use App\Actions\Journeys\ModerateJourneyReview;
use App\Actions\Journeys\SetReviewPhotoSelection;
use App\Actions\Journeys\SetReviewPhotoVisibility;
use App\Enums\Journeys\JourneyReviewStatus;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Filament\Resources\JourneyReviewResource\Pages\CreateJourneyReview;
use App\Filament\Resources\JourneyReviewResource\Pages\EditJourneyReview;
use App\Filament\Resources\JourneyReviewResource\Pages\ListJourneyReviews;
use App\Filament\Resources\JourneyReviewResource\Pages\ViewJourneyReview;
use App\Models\Admin;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyReview;
use App\Support\Filament\Forms\ImageUpload;
use App\Support\Journeys\JourneyLabel;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Journey reviews — the ones customers send in and the ones the company
 * writes itself — and the decisions a moderator makes about them.
 *
 * Both kinds are rows in one table with one moderation path, so there is no
 * second "testimonials" system with publication rules of its own. Which is
 * which is recorded on the row (`created_by_admin_id`) rather than guessed
 * from a missing booking, because a moderator may write one up for a real
 * booking too.
 *
 * Nothing here can edit what a CUSTOMER wrote. Their rating and comment have
 * no form field on this resource and no edit action — publishing a review
 * must never change what it says. A review the company wrote is its own
 * copy and is editable.
 *
 * Publication is two decisions, not one:
 *
 *   the Reviews tab     the words — publish / hide / reject.
 *   Traveler Moments    the photographs — released separately, so a hidden
 *                       comment does not pull its pictures off the gallery
 *                       and a published photograph does not drag its
 *                       comment onto the tab.
 *
 * Two distinctions the screen keeps visible, because collapsing either is
 * how a company ends up making a false claim:
 *
 *   published vs verified   publishing says "we will show this"; verified
 *                           says the journey was actually performed. The
 *                           second is read from the booking and is shown as
 *                           its own column.
 *   chosen vs publishable   a customer choosing a favourite photograph is
 *                           not permission to print it. Publication is
 *                           approved photograph by photograph, and only
 *                           where the customer consented.
 */
class JourneyReviewResource extends Resource
{
    protected static ?string $model = JourneyReview::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedStar;

    protected static ?int $navigationSort = 2;

    public static function getNavigationLabel(): string
    {
        return __('admin.journey_reviews.plural_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.journey_reviews.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.journey_reviews.plural_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.journey_bookings.navigation_group');
    }

    public static function getNavigationBadge(): ?string
    {
        $pending = static::getModel()::query()
            ->where('status', JourneyReviewStatus::Pending->value)
            ->count();

        return $pending === 0 ? null : (string) $pending;
    }

    /**
     * The write-up form. Used only for a review the company authors itself:
     * a customer's words reach this resource already written and are never
     * put in an input.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make(__('admin.journey_reviews.label'))
                ->columns(['default' => 1, 'sm' => 2])
                ->schema([
                    Select::make('journey_id')
                        ->label(__('admin.journey_reviews.journey'))
                        // The same resolver as every other journey
                        // selector. This one asked for the English title
                        // and fell back to an Arabic one that cannot
                        // exist — Arabic is not a journey content locale —
                        // so a journey without an English title had no
                        // label at all.
                        ->options(fn (): array => JourneyLabel::options(Journey::query()))
                        ->searchable()
                        ->required()
                        ->native(false),
                    TextInput::make('display_name')
                        ->label(__('admin.journey_reviews.display_name'))
                        ->required()
                        ->maxLength(64),
                    Select::make('rating')
                        ->label(__('admin.journey_reviews.rating'))
                        ->options([5 => '★★★★★', 4 => '★★★★', 3 => '★★★', 2 => '★★', 1 => '★'])
                        ->required()
                        ->native(false),
                    DateTimePicker::make('reviewed_at')
                        ->label(__('admin.journey_reviews.reviewed_at'))
                        ->helperText(__('admin.journey_reviews.reviewed_at_hint'))
                        ->seconds(false),
                    Textarea::make('comment')
                        ->label(__('admin.journey_reviews.comment'))
                        ->rows(4)
                        ->maxLength(2000)
                        ->columnSpanFull(),
                    // Optional, and checked against the journey: naming a
                    // booking is what lets a written-up review be verified,
                    // so it must be a booking of this very journey.
                    Select::make('journey_booking_id')
                        ->label(__('admin.journey_reviews.booking_optional'))
                        ->helperText(__('admin.journey_reviews.booking_optional_hint'))
                        ->options(fn (callable $get): array => JourneyBooking::query()
                            ->when($get('journey_id'), fn ($query, $journeyId) => $query->where('journey_id', $journeyId))
                            ->when(! $get('journey_id'), fn ($query) => $query->whereRaw('1 = 0'))
                            ->orderByDesc('id')
                            ->limit(100)
                            ->pluck('reference', 'id')
                            ->all())
                        ->searchable()
                        ->native(false)
                        ->columnSpanFull(),
                    SpatieMediaLibraryFileUpload::make('admin_photos')
                        ->label(__('admin.journey_reviews.admin_photos'))
                        ->helperText(__('admin.journey_reviews.admin_photos_hint'))
                        ->collection(JourneyReview::ADMIN_PHOTO_COLLECTION)
                        ->multiple()
                        ->reorderable()
                        ->image()
                        // Thumbnails in a grid rather than one full-width
                        // panel per photo: a review with six of them was six
                        // screens of form.
                        ->panelLayout('grid')
                        ->imagePreviewHeight(ImageUpload::PREVIEW_HEIGHT)
                        ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                        ->maxSize(config('media.max_image_size_kb', 5 * 1024))
                        ->columnSpanFull(),
                ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->extraAttributes(['class' => 'thevtravel-details'])
            ->components([
                Tabs::make(__('admin.view_tabs.details'))
                    ->id('journey-review-details')
                    ->contained(false)
                    ->scrollable(false)
                    ->persistTabInQueryString('details-tab')
                    ->tabs([
                        Tab::make(__('admin.view_tabs.review'))
                            ->key('review')
                            ->schema([
                                Section::make(__('admin.journey_reviews.label'))
                                    ->columns(['sm' => 2, 'xl' => 3])
                                    ->schema([
                                        TextEntry::make('rating')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.journey_reviews.rating'))
                                            ->formatStateUsing(fn (int $state): string => str_repeat('★', $state).str_repeat('☆', 5 - $state)),
                                        TextEntry::make('status')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.transportation.field_status'))
                                            ->badge()
                                            ->formatStateUsing(fn (JourneyReviewStatus $state): string => $state->label())
                                            ->color(fn (JourneyReviewStatus $state): string => $state->color()),
                                        IconEntry::make('is_verified')
                                            ->label(__('admin.journey_reviews.verified'))
                                            ->state(fn (JourneyReview $record): bool => $record->isVerified())
                                            ->boolean()
                                            ->helperText(__('admin.journey_reviews.verified_hint')),
                                        TextEntry::make('display_name')->extraAttributes(['dir' => 'auto'])->label(__('admin.journey_reviews.display_name')),
                                        TextEntry::make('submitted_at')->extraAttributes(['dir' => 'ltr'])->label(__('admin.journey_reviews.submitted_at'))->dateTime('Y-m-d H:i'),
                                        TextEntry::make('journey.title')->extraAttributes(['dir' => 'auto'])->label(__('admin.journey_reviews.journey')),
                                        TextEntry::make('comment')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.journey_reviews.comment'))
                                            ->placeholder('-')
                                            ->columnSpanFull(),
                                    ]),
                            ]),
                        Tab::make(__('admin.view_tabs.moderation'))
                            ->key('moderation')
                            ->schema([
                                Section::make(__('admin.journey_reviews.section_moderation'))
                                    ->columns(['sm' => 2, 'xl' => 3])
                                    ->schema([
                                        TextEntry::make('booking.reference')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_reviews.booking'))
                                            ->url(fn (JourneyReview $record): ?string => $record->booking === null
                                                ? null
                                                : JourneyBookingResource::getUrl('view', ['record' => $record->booking])),
                                        TextEntry::make('created_by_admin_id')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.journey_reviews.created_by'))
                                            ->badge()
                                            ->state(fn (JourneyReview $record): string => $record->isAdminAuthored()
                                                ? __('admin.journey_reviews.created_by_admin')
                                                : __('admin.journey_reviews.created_by_customer')),
                                        TextEntry::make('photos_public')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.journey_reviews.photos_public'))
                                            ->badge()
                                            ->state(fn (JourneyReview $record): string => $record->showsPhotosPublicly()
                                                ? __('admin.journey_reviews.photos_public_yes')
                                                : __('admin.journey_reviews.photos_public_no'))
                                            ->color(fn (JourneyReview $record): string => $record->showsPhotosPublicly() ? 'success' : 'gray')
                                            ->helperText(__('admin.journey_reviews.photos_public_hint')),
                                        TextEntry::make('photo_consent')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.journey_reviews.photos_published'))
                                            ->state(fn (JourneyReview $record): string => $record->hasPhotoPublicationConsent()
                                                ? __('admin.journey_reviews.photo_consent_given')
                                                : __('admin.journey_reviews.photo_consent_missing'))
                                            ->columnSpan(['sm' => 2]),
                                        TextEntry::make('moderation_notes')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.journey_reviews.moderation_notes'))
                                            ->placeholder('-')
                                            ->columnSpanFull(),
                                    ]),
                            ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('journey.title')
                    ->label(__('admin.journey_reviews.journey'))
                    ->limit(28)
                    ->searchable(),
                TextColumn::make('display_name')
                    ->label(__('admin.journey_reviews.display_name'))
                    ->searchable(),
                TextColumn::make('rating')
                    ->label(__('admin.journey_reviews.rating'))
                    ->formatStateUsing(fn (int $state): string => str_repeat('★', $state))
                    ->sortable(),
                TextColumn::make('comment')
                    ->label(__('admin.journey_reviews.comment'))
                    ->limit(50)
                    ->toggleable(),
                TextColumn::make('status')
                    ->label(__('admin.journey_reviews.status_pending'))
                    ->badge()
                    ->formatStateUsing(fn (JourneyReviewStatus $state): string => $state->label())
                    ->color(fn (JourneyReviewStatus $state): string => $state->color())
                    ->sortable(),
                TextColumn::make('created_by_admin_id')
                    ->label(__('admin.journey_reviews.created_by'))
                    ->badge()
                    ->state(fn (JourneyReview $record): string => $record->isAdminAuthored()
                        ? __('admin.journey_reviews.created_by_admin')
                        : __('admin.journey_reviews.created_by_customer'))
                    ->color(fn (JourneyReview $record): string => $record->isAdminAuthored() ? 'info' : 'gray'),
                IconColumn::make('is_verified')
                    ->label(__('admin.journey_reviews.verified'))
                    ->state(fn (JourneyReview $record): bool => $record->isVerified())
                    ->boolean(),
                // The other publication switch, beside the review's own, so
                // a moderator can see at a glance that they are not the
                // same thing.
                TextColumn::make('photos_public')
                    ->label(__('admin.journey_reviews.photos_public'))
                    ->badge()
                    ->state(fn (JourneyReview $record): string => $record->showsPhotosPublicly()
                        ? __('admin.journey_reviews.photos_public_yes')
                        : __('admin.journey_reviews.photos_public_no'))
                    ->color(fn (JourneyReview $record): string => $record->showsPhotosPublicly() ? 'success' : 'gray'),
                TextColumn::make('photos_count')
                    ->label(__('admin.journey_reviews.photos'))
                    ->counts('photos'),
                TextColumn::make('submitted_at')
                    ->label(__('admin.journey_reviews.submitted_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('admin.journey_reviews.status_pending'))
                    ->options(JourneyReviewStatus::options()),
                TernaryFilter::make('photos_public')
                    ->label(__('admin.journey_reviews.photos_public')),
                TernaryFilter::make('created_by_admin_id')
                    ->label(__('admin.journey_reviews.created_by'))
                    ->placeholder(__('admin.journey_reviews.plural_label'))
                    ->trueLabel(__('admin.journey_reviews.created_by_admin'))
                    ->falseLabel(__('admin.journey_reviews.created_by_customer'))
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('created_by_admin_id'),
                        false: fn (Builder $query): Builder => $query->whereNull('created_by_admin_id'),
                        blank: fn (Builder $query): Builder => $query,
                    ),
            ])
            ->recordActions([
                self::publish(),
                self::hide(),
                self::reject(),
                self::releasePhotos(),
                self::withholdPhotos(),
            ])
            // `created_at`, not `submitted_at`: a review written by an
            // admin has no submitted_at at all, and a NULL sorts apart from
            // the customer reviews rather than among them by age.
            ->defaultSort('created_at', 'desc');
    }

    public static function publish(): Action
    {
        return self::moderation('publishReview', JourneyReviewStatus::Published, __('admin.journey_reviews.action_publish'), Heroicon::OutlinedCheckCircle, 'success');
    }

    public static function hide(): Action
    {
        return self::moderation('hideReview', JourneyReviewStatus::Hidden, __('admin.journey_reviews.action_hide'), Heroicon::OutlinedEyeSlash, 'gray');
    }

    public static function reject(): Action
    {
        return self::moderation('rejectReview', JourneyReviewStatus::Rejected, __('admin.journey_reviews.action_reject'), Heroicon::OutlinedXCircle, 'danger');
    }

    /**
     * Choosing which of the booking's photographs belong to this review,
     * and which of those the public may see.
     *
     * The second list is the one that puts a photograph of somebody's
     * family on a public page, so it is a separate choice from attaching
     * it, and the action refuses to publish anything at all unless the
     * customer's consent is on file.
     */
    public static function managePhotos(): Action
    {
        return Action::make('manageReviewPhotos')
            ->label(__('admin.journey_reviews.action_manage_photos'))
            ->icon(Heroicon::OutlinedPhoto)
            ->color('info')
            ->fillForm(fn (JourneyReview $record): array => [
                'attached' => $record->photos->pluck('media_id')->map(fn ($id): int => (int) $id)->all(),
                'published' => $record->photos->where('is_published', true)
                    ->pluck('media_id')->map(fn ($id): int => (int) $id)->all(),
            ])
            ->schema(fn (JourneyReview $record): array => [
                CheckboxList::make('attached')
                    ->label(__('admin.journey_reviews.photos_admin_selection'))
                    ->options(self::photoOptions($record))
                    ->columns(2)
                    ->helperText(__('admin.journey_reviews.photos_customer_selection')),
                CheckboxList::make('published')
                    ->label(__('admin.journey_reviews.photos_published'))
                    ->options(self::photoOptions($record))
                    ->columns(2)
                    ->disabled(! $record->hasPhotoPublicationConsent())
                    ->helperText($record->hasPhotoPublicationConsent()
                        ? __('admin.journey_reviews.photo_consent_given')
                        : __('admin.journey_reviews.photo_consent_missing')),
            ])
            ->visible(fn (JourneyReview $record): bool => (bool) auth('admin')->user()?->can('moderate', $record))
            ->action(function (JourneyReview $record, array $data): void {
                $admin = auth('admin')->user();

                if (! $admin instanceof Admin) {
                    return;
                }

                try {
                    app(SetReviewPhotoSelection::class)->handle(
                        $record,
                        $admin,
                        array_map('intval', $data['attached'] ?? []),
                        array_map('intval', $data['published'] ?? []),
                    );
                } catch (JourneyBookingException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title(__('admin.journey_reviews.action_manage_photos'))->success()->send();
            });
    }

    /**
     * Releases the review's photographs to Traveler Moments. A separate
     * decision from publishing the words — see the class docblock — so it
     * is a separate action with its own label rather than a side effect of
     * one of the moderation buttons.
     */
    public static function releasePhotos(): Action
    {
        return self::photoVisibility(
            'releaseReviewPhotos',
            true,
            __('admin.journey_reviews.action_release_photos'),
            Heroicon::OutlinedPhoto,
            'success',
        );
    }

    public static function withholdPhotos(): Action
    {
        return self::photoVisibility(
            'withholdReviewPhotos',
            false,
            __('admin.journey_reviews.action_withhold_photos'),
            Heroicon::OutlinedEyeSlash,
            'gray',
        );
    }

    /** Editing is offered only for a review the company wrote itself. */
    public static function edit(): Action
    {
        return Action::make('editReview')
            ->label(__('admin.journey_reviews.action_create'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('primary')
            ->url(fn (JourneyReview $record): string => self::getUrl('edit', ['record' => $record]))
            ->visible(fn (JourneyReview $record): bool => $record->isAdminAuthored()
                && (bool) auth('admin')->user()?->can('update', $record));
    }

    private static function photoVisibility(string $name, bool $public, string $label, $icon, string $color): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->requiresConfirmation()
            ->visible(fn (JourneyReview $record): bool => (bool) auth('admin')->user()?->can('moderate', $record)
                && (bool) $record->photos_public !== $public)
            ->action(function (JourneyReview $record) use ($public, $label): void {
                $admin = auth('admin')->user();

                if (! $admin instanceof Admin) {
                    return;
                }

                try {
                    app(SetReviewPhotoVisibility::class)->handle($record, $admin, $public);
                } catch (JourneyBookingException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title($label)->success()->send();
            });
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['journey', 'booking', 'photos', 'media']);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListJourneyReviews::route('/'),
            'create' => CreateJourneyReview::route('/create'),
            'view' => ViewJourneyReview::route('/{record}'),
            // Guarded twice: the policy refuses a customer's review and the
            // page aborts on one, so the route existing is not permission.
            'edit' => EditJourneyReview::route('/{record}/edit'),
        ];
    }

    private static function moderation(string $name, JourneyReviewStatus $status, string $label, $icon, string $color): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->schema([
                Textarea::make('notes')
                    ->label(__('admin.journey_reviews.moderation_notes'))
                    ->rows(2)
                    ->maxLength(1000),
            ])
            ->visible(fn (JourneyReview $record): bool => (bool) auth('admin')->user()?->can('moderate', $record)
                && $record->status !== $status)
            ->action(function (JourneyReview $record, array $data) use ($status, $label): void {
                $admin = auth('admin')->user();

                if (! $admin instanceof Admin) {
                    return;
                }

                try {
                    app(ModerateJourneyReview::class)->handle($record, $admin, $status, $data['notes'] ?? null);
                } catch (JourneyBookingException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title($label)->success()->send();
            });
    }

    /**
     * The booking's photographs, labelled so a moderator can tell which
     * ones the customer chose themselves.
     *
     * @return array<int, string>
     */
    private static function photoOptions(JourneyReview $review): array
    {
        $chosen = $review->photos
            ->where('selected_by_customer', true)
            ->pluck('media_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        // Both sources: the booking's photographs, and anything uploaded
        // onto a review the company wrote itself.
        return $review->availableMedia()
            ->mapWithKeys(fn (Media $media): array => [
                $media->getKey() => $media->file_name
                    .(in_array((int) $media->getKey(), $chosen, strict: true)
                        ? ' — '.__('admin.journey_reviews.photos_customer_selection')
                        : ''),
            ])
            ->all();
    }
}
