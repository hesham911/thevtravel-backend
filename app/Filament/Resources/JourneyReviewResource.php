<?php

namespace App\Filament\Resources;

use App\Actions\Journeys\ModerateJourneyReview;
use App\Actions\Journeys\SetReviewPhotoSelection;
use App\Enums\Journeys\JourneyReviewStatus;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Filament\Resources\JourneyReviewResource\Pages\ListJourneyReviews;
use App\Filament\Resources\JourneyReviewResource\Pages\ViewJourneyReview;
use App\Models\Admin;
use App\Models\JourneyReview;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Customer reviews, and the decisions a moderator makes about them.
 *
 * Nothing here can edit what a customer wrote. The rating and the comment
 * have no form field anywhere in this resource, and the actions below touch
 * only the moderation columns and the photo selection — publishing a review
 * must never change what it says.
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

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('admin.journey_reviews.label'))
                ->columns(3)
                ->schema([
                    TextEntry::make('rating')
                        ->label(__('admin.journey_reviews.rating'))
                        ->formatStateUsing(fn (int $state): string => str_repeat('★', $state).str_repeat('☆', 5 - $state)),
                    TextEntry::make('status')
                        ->label(__('admin.journey_reviews.status_pending'))
                        ->badge()
                        ->formatStateUsing(fn (JourneyReviewStatus $state): string => $state->label())
                        ->color(fn (JourneyReviewStatus $state): string => $state->color()),
                    IconEntry::make('is_verified')
                        ->label(__('admin.journey_reviews.verified'))
                        ->state(fn (JourneyReview $record): bool => $record->isVerified())
                        ->boolean()
                        ->helperText(__('admin.journey_reviews.verified_hint')),
                    TextEntry::make('display_name')->label(__('admin.journey_reviews.display_name')),
                    TextEntry::make('submitted_at')->label(__('admin.journey_reviews.submitted_at'))->dateTime(),
                    TextEntry::make('journey.title')->label(__('admin.journey_reviews.journey')),
                    TextEntry::make('comment')
                        ->label(__('admin.journey_reviews.comment'))
                        ->placeholder('-')
                        ->columnSpanFull(),
                    TextEntry::make('booking.reference')
                        ->label(__('admin.journey_reviews.booking'))
                        ->url(fn (JourneyReview $record): ?string => $record->booking === null
                            ? null
                            : JourneyBookingResource::getUrl('view', ['record' => $record->booking])),
                    TextEntry::make('photo_consent')
                        ->label(__('admin.journey_reviews.photos_published'))
                        ->state(fn (JourneyReview $record): string => $record->hasPhotoPublicationConsent()
                            ? __('admin.journey_reviews.photo_consent_given')
                            : __('admin.journey_reviews.photo_consent_missing'))
                        ->columnSpan(2),
                    TextEntry::make('moderation_notes')
                        ->label(__('admin.journey_reviews.moderation_notes'))
                        ->placeholder('-')
                        ->columnSpanFull(),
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
                IconColumn::make('is_verified')
                    ->label(__('admin.journey_reviews.verified'))
                    ->state(fn (JourneyReview $record): bool => $record->isVerified())
                    ->boolean(),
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
            ])
            ->recordActions([
                self::publish(),
                self::hide(),
                self::reject(),
            ])
            ->defaultSort('submitted_at', 'desc');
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

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['journey', 'booking', 'photos']);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListJourneyReviews::route('/'),
            'view' => ViewJourneyReview::route('/{record}'),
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
        $booking = $review->booking;

        if ($booking === null) {
            return [];
        }

        $chosen = $review->photos
            ->where('selected_by_customer', true)
            ->pluck('media_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return $booking->photos()
            ->mapWithKeys(fn (Media $media): array => [
                $media->getKey() => $media->file_name
                    .(in_array($media->getKey(), $chosen, strict: true)
                        ? ' — '.__('admin.journey_reviews.photos_customer_selection')
                        : ''),
            ])
            ->all();
    }
}
