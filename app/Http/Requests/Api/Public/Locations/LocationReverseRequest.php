<?php

namespace App\Http\Requests\Api\Public\Locations;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A reverse lookup for a point the guest chose on the map.
 *
 * The bounds are the globe's, not Egypt's: the country bias belongs to the
 * provider query (config/geocoding.php), and refusing a coordinate outside
 * Egypt here would break the map the moment anyone panned off the edge of
 * it.
 */
class LocationReverseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ];
    }

    public function latitude(): float
    {
        return (float) $this->validated()['latitude'];
    }

    public function longitude(): float
    {
        return (float) $this->validated()['longitude'];
    }
}
