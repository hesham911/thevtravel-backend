<?php

namespace App\Http\Resources\Api\Public;

use App\Enums\SettingValueType;
use App\Services\Localization\ArrayLocalizer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\App;

class SettingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'key' => $this->key,
            'value' => $this->resolveValue(),
            'group' => $this->group,
        ];
    }

    private function resolveValue(): mixed
    {
        // A JSON setting is either a bilingual {"en","ar"} leaf or a nested
        // structure (e.g. the footer's quick links, a list of {label, url}
        // with a bilingual label); ArrayLocalizer resolves both shapes to the
        // request locale, recursing into lists.
        // A value that isn't valid JSON (a row seeded as a plain string before
        // its key became bilingual, or a malformed edit) is passed through
        // as-is rather than nulled out.
        if ($this->value_type === SettingValueType::Json) {
            $decoded = json_decode((string) $this->value, true);

            if (is_array($decoded)) {
                return app(ArrayLocalizer::class)->localize(['value' => $decoded], App::getLocale())['value'];
            }

            return $decoded ?? $this->value;
        }

        // Image settings store a path on the public disk (bilingual JSON for
        // the logos, resolved for the request locale); the public API contract
        // is a single browser-usable URL, not a raw storage path.
        if ($this->value_type === SettingValueType::Image) {
            return $this->resource->localizedImageUrl(App::getLocale());
        }

        return $this->value;
    }
}
