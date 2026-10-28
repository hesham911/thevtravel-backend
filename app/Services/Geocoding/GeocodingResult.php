<?php

namespace App\Services\Geocoding;

/**
 * One place: the address a guest reads, and the point the dispatcher drives
 * to. Both or neither — a result with an address and no coordinates is not a
 * location anyone can be collected from, and coordinates with no address are
 * not something a guest can confirm.
 */
final readonly class GeocodingResult
{
    public function __construct(
        public string $address,
        public float $latitude,
        public float $longitude,
    ) {}

    /**
     * Builds a result from a provider's row, or null when the row is not a
     * usable place.
     *
     * Everything is checked rather than trusted: a provider is a third party,
     * and a row with a blank display name, a non-numeric coordinate or a
     * latitude outside the globe is a row to drop, not to hand to a booking
     * form. The same validation the frontend's own adapter applies, applied
     * here first so a bad row never reaches it.
     */
    public static function fromProviderRow(mixed $address, mixed $latitude, mixed $longitude): ?self
    {
        if (! is_string($address)) {
            return null;
        }

        $address = trim($address);

        if ($address === '' || ! is_numeric($latitude) || ! is_numeric($longitude)) {
            return null;
        }

        $latitude = (float) $latitude;
        $longitude = (float) $longitude;

        if (abs($latitude) > 90 || abs($longitude) > 180) {
            return null;
        }

        return new self($address, $latitude, $longitude);
    }

    /**
     * The shape the booking form's location adapter reads — see
     * vtravel-design/services/locationSearchService.js, whose
     * `normalizeLocation()` expects exactly these three keys.
     *
     * @return array{address: string, latitude: float, longitude: float}
     */
    public function toArray(): array
    {
        return [
            'address' => $this->address,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
        ];
    }
}
