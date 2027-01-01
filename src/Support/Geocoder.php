<?php

namespace Goldnead\Events\Support;

use Goldnead\Events\Models\Occurrence;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Coordinates for a venue address, from a Nominatim server.
 *
 * Off unless a site switches it on: the public server at openstreetmap.org asks
 * every application to decide that deliberately.
 * https://operations.osmfoundation.org/policies/nominatim/ — at most one request
 * a second, an identifying User-Agent, cached results and the OpenStreetMap
 * attribution wherever the data is shown.
 */
class Geocoder
{
    /** The address columns whose change makes a stored point stale. */
    public const ADDRESS = ['venue_address', 'venue_postal_code', 'venue_city', 'venue_country'];

    public static function enabled(): bool
    {
        return (bool) config('events.geocoding.enabled', false);
    }

    /**
     * Coordinates entered by hand win. Otherwise a new date, a changed address or
     * an emptied point is looked up, and a miss leaves both empty: a stale or
     * `0,0` point on a map is a wrong answer nobody reports.
     */
    public static function fill(Occurrence $occurrence): void
    {
        if (! self::enabled()) {
            return;
        }

        $moved = $occurrence->exists && $occurrence->isDirty(self::ADDRESS);
        $point = [$occurrence->venue_latitude, $occurrence->venue_longitude];
        $missing = blank($point[0]) || blank($point[1]);

        if ($occurrence->exists) {
            // Compared as numbers: the column hands back "48.1930000" for "48.193".
            $typed = ! $missing && (
                (float) $point[0] !== (float) $occurrence->getRawOriginal('venue_latitude')
                || (float) $point[1] !== (float) $occurrence->getRawOriginal('venue_longitude')
            );
            $emptied = $missing && $occurrence->isDirty(['venue_latitude', 'venue_longitude']);

            if ($typed || (! $moved && ! $emptied)) {
                return;
            }
        } elseif (! $missing) {
            return;
        }

        [$occurrence->venue_latitude, $occurrence->venue_longitude] = self::locate($occurrence) ?? [null, null];
    }

    /** @return array{0: string, 1: string}|null */
    public static function locate(Occurrence $occurrence): ?array
    {
        // A venue name alone is not an address: "Aula" would land anywhere.
        if (blank($occurrence->venue_city) && blank($occurrence->venue_postal_code)) {
            return null;
        }

        $query = array_filter([
            'street' => $occurrence->venue_address,
            // "A-1070" is how people write it; the service wants "1070".
            'postalcode' => preg_replace('/^[A-Z]{1,2}-/i', '', (string) $occurrence->venue_postal_code),
            'city' => $occurrence->venue_city,
            'countrycodes' => strtolower((string) $occurrence->venue_country),
        ], 'filled') + ['format' => 'jsonv2', 'limit' => 1];

        $key = 'events.geocode.'.sha1((string) json_encode($query));

        if ($cached = Cache::get($key)) {
            return $cached;
        }

        try {
            // One request a second, across processes.
            while (! Cache::add('events.geocode.throttle', true, 1)) {
                Sleep::for(250)->milliseconds();
            }

            $response = Http::withUserAgent(self::userAgent())
                ->timeout(5)
                ->get((string) config('events.geocoding.url'), $query)
                ->throw();

            $lat = $response->json('0.lat');
            $lon = $response->json('0.lon');
        } catch (Throwable $e) {
            Log::warning('[events] Geocoding failed, the date is saved without coordinates.', ['exception' => $e::class]);

            return null;
        }

        if (! is_numeric($lat) || ! is_numeric($lon)) {
            return null;
        }

        Cache::forever($key, [(string) $lat, (string) $lon]);

        return [(string) $lat, (string) $lon];
    }

    private static function userAgent(): string
    {
        return (string) (config('events.geocoding.user_agent')
            ?: 'goldnead/statamic-events ('.config('app.url').')');
    }
}
