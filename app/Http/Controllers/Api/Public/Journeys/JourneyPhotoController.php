<?php

namespace App\Http\Controllers\Api\Public\Journeys;

use App\Http\Controllers\Controller;
use App\Models\JourneyBooking;
use App\Models\JourneyReviewPhoto;
use App\Support\Journeys\ReviewToken;
use Illuminate\Http\Response;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Serves booking photographs, each through the one rule that makes it
 * showable.
 *
 * These files are on the private disk and have no public URL at all. That
 * is the point: media-library paths are sequential, and a photograph of a
 * family on holiday must not be reachable by counting upwards. Every byte
 * served here passes a check first.
 *
 * Two doors, each with its own rule:
 *
 *   forReview   the customer's own review page. The token in the URL must
 *               open a booking that still allows review access, and the
 *               photo must belong to that booking.
 *   published   a photograph released to Traveler Moments. It must be
 *               approved for display one at a time by a moderator, on a
 *               review whose photographs have been released, and — where
 *               the photograph belongs to a customer's booking — whose
 *               customer consented to publication. The review's own status
 *               is NOT part of it: words and photographs are released
 *               separately, so a hidden comment does not pull its pictures
 *               offline.
 *
 * Anything else is a 404 — never a 403, which would confirm that a file
 * exists.
 */
class JourneyPhotoController extends Controller
{
    /** A booking photo, for the holder of that booking's review link. */
    public function forReview(string $token, Media $media): BinaryFileResponse
    {
        if (! ReviewToken::matches($token)) {
            throw new NotFoundHttpException;
        }

        $booking = JourneyBooking::query()->where('review_token', $token)->first();

        if ($booking === null || ! $booking->allowsReviewAccess()) {
            throw new NotFoundHttpException;
        }

        if ((int) $media->model_id !== (int) $booking->getKey()
            || $media->model_type !== $booking->getMorphClass()
            || $media->collection_name !== JourneyBooking::PHOTO_COLLECTION) {
            throw new NotFoundHttpException;
        }

        return $this->stream($media, 'private, max-age=600');
    }

    /** A photo a moderator released to Traveler Moments. */
    public function published(Media $media): BinaryFileResponse
    {
        $approved = JourneyReviewPhoto::query()
            ->where('media_id', $media->getKey())
            ->where('is_published', true)
            // The same condition the collage itself is built from, so a
            // photograph can never be fetchable while absent from the page,
            // or the other way round.
            ->whereHas('review', fn ($query) => $query->withPublicPhotos())
            ->exists();

        if (! $approved) {
            throw new NotFoundHttpException;
        }

        return $this->stream($media, 'public, max-age=86400');
    }

    private function stream(Media $media, string $cacheControl): BinaryFileResponse
    {
        $path = $media->getPath();

        if (! is_file($path)) {
            throw new NotFoundHttpException;
        }

        return response()->file($path, [
            'Content-Type' => $media->mime_type,
            'Cache-Control' => $cacheControl,
            // Shown in the page, never offered as a download prompt.
            'Content-Disposition' => 'inline; filename="'.addslashes($media->file_name).'"',
            'X-Content-Type-Options' => 'nosniff',
        ])->setStatusCode(Response::HTTP_OK);
    }
}
