<?php

namespace App\Services\Media;

use App\Support\Media\PublicMediaUrl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Generic, reusable wrapper around Spatie Media Library so models only need
 * to implement HasMedia + register their collections — upload, replace,
 * delete, and URL-payload logic lives here instead of being duplicated
 * across controllers/Filament resources.
 */
class MediaUploadService
{
    public function upload(HasMedia $model, UploadedFile|string $file, string $collection, array $customProperties = []): Media
    {
        return $model
            ->addMedia($file)
            ->withCustomProperties($customProperties)
            ->toMediaCollection($collection);
    }

    /**
     * @param  array<int, UploadedFile|string>  $files
     * @return Collection<int, Media>
     */
    public function uploadMultiple(HasMedia $model, array $files, string $collection, array $customProperties = []): Collection
    {
        return collect($files)->map(
            fn (UploadedFile|string $file): Media => $this->upload($model, $file, $collection, $customProperties)
        );
    }

    /**
     * Replace whatever is in the collection with a single new file.
     *
     * The previous file is never cleared up front. Clearing first and
     * uploading second leaves the model with NO file at all whenever the
     * upload that follows fails — a rejected validation, a disk write error, a
     * failed conversion or any Media Library exception would silently destroy
     * an image the caller only meant to change.
     *
     * So the order is inverted: the new file is stored FIRST, and the previous
     * one is removed only once that has demonstrably succeeded. If the upload
     * throws, it throws before anything was deleted and the old image is still
     * there, untouched.
     *
     * The prune reads the collection back from a FRESH subject rather than
     * from $model's own relation, which the upload may have left stale — the
     * same thing Media Library does internally for its single-file limit. That
     * makes the result deterministic instead of dependent on whether Spatie's
     * own pruning ran first: for a ->singleFile() collection there is normally
     * nothing left to do here, and for any other collection this is what
     * performs the replacement. Either way the collection is never left holding
     * two active files, and never left holding none.
     *
     * Storage exceptions are deliberately not caught: a failed upload must
     * surface through the project's normal error handling.
     */
    public function replace(HasMedia $model, UploadedFile|string $file, string $collection, array $customProperties = []): Media
    {
        $media = $this->upload($model, $file, $collection, $customProperties);

        /** @var HasMedia $fresh */
        $fresh = $model->fresh();

        $fresh->getMedia($collection)
            ->reject(fn (Media $previous): bool => $previous->getKey() === $media->getKey())
            ->each(fn (Media $previous) => $this->delete($previous));

        // The caller's instance may still be holding the pre-upload relation;
        // drop it so the response renders the file that is actually stored.
        if ($model instanceof Model && $model->relationLoaded('media')) {
            $model->unsetRelation('media');
        }

        return $media;
    }

    public function clearCollection(HasMedia $model, string $collection): void
    {
        $model->clearMediaCollection($collection);
    }

    public function delete(Media $media): bool
    {
        return $media->delete();
    }

    public function deleteFromCollection(HasMedia $model, string $collection, int $mediaId): bool
    {
        $media = $model->getMedia($collection)->firstWhere('id', $mediaId);

        return $media ? $this->delete($media) : false;
    }

    /**
     * Public CMS media is consumed by a separate frontend host, so every URL
     * this service hands out is absolute.
     *
     * getFullUrl() alone is not enough: it resolves a host-relative disk url
     * against the CURRENT request, so PublicMediaUrl pins the authority to
     * APP_URL instead. Media already stored with an absolute url is untouched.
     */
    public function getUrl(HasMedia $model, string $collection, ?string $conversion = null): ?string
    {
        $media = $model->getFirstMedia($collection);

        if (! $media instanceof Media) {
            return null;
        }

        return $this->publicUrl($media, $conversion);
    }

    /** @return array<int, string> */
    public function getUrls(HasMedia $model, string $collection, ?string $conversion = null): array
    {
        return $model->getMedia($collection)
            ->map(fn (Media $media): string => $this->publicUrl($media, $conversion))
            ->values()
            ->all();
    }

    /** @return array{id: int, name: string, file_name: string, mime_type: ?string, size: int, url: string, collection: string} */
    public function toPayload(Media $media, ?string $conversion = null): array
    {
        return [
            'id' => $media->id,
            'name' => $media->name,
            'file_name' => $media->file_name,
            'mime_type' => $media->mime_type,
            'size' => $media->size,
            'url' => $this->publicUrl($media, $conversion),
            'collection' => $media->collection_name,
        ];
    }

    /**
     * The absolute, frontend-usable URL for one media row.
     *
     * The single place this service turns a Media record into a URL, so the
     * disk a row happens to sit on can never leak into an API response as a
     * host-relative path.
     */
    private function publicUrl(Media $media, ?string $conversion = null): string
    {
        return (string) PublicMediaUrl::make(
            $conversion ? $media->getFullUrl($conversion) : $media->getFullUrl(),
        );
    }

    /** @return array<int, array{id: int, name: string, file_name: string, mime_type: ?string, size: int, url: string, collection: string}> */
    public function collectionToPayload(HasMedia $model, string $collection, ?string $conversion = null): array
    {
        return $model->getMedia($collection)
            ->map(fn (Media $media): array => $this->toPayload($media, $conversion))
            ->all();
    }
}
