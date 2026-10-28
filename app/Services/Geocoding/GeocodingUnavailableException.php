<?php

namespace App\Services\Geocoding;

use RuntimeException;

/**
 * The provider could not be reached, answered an error, or this application
 * has used up the request budget its usage policy allows.
 *
 * Thrown rather than returning an empty list on purpose: "the provider is
 * down" and "there is no such place" are different answers, and the booking
 * form shows a different state for each. Collapsing them would tell a guest
 * their hotel does not exist whenever the lookup service hiccups.
 */
class GeocodingUnavailableException extends RuntimeException {}
