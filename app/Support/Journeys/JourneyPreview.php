<?php

namespace App\Support\Journeys;

use App\Models\Journey;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

final class JourneyPreview
{
    public static function issue(Journey $journey): string
    {
        return Crypt::encryptString(json_encode(['id' => $journey->id, 'slug' => $journey->slug, 'expires' => now()->addMinutes(15)->timestamp], JSON_THROW_ON_ERROR));
    }

    public static function allows(string $token, Journey $journey): bool
    {
        try {
            $data = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return false;
        }

        return is_array($data) && ($data['id'] ?? null) === $journey->id
            && ($data['slug'] ?? null) === $journey->slug && is_int($data['expires'] ?? null)
            && $data['expires'] >= now()->timestamp && $data['expires'] <= now()->addMinutes(15)->timestamp;
    }
}
