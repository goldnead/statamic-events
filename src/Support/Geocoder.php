<?php

namespace Goldnead\Events\Support;

use Goldnead\Events\Models\Occurrence;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use RuntimeException;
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
     * Coordinates typed by hand are never touched, not even a single one. A date
     * without any is looked up when it is new, its address changes or its point
     * was emptied. A point that came from a lookup follows the address, and a miss
     * empties it: a stale or `0,0` point is a wrong answer nobody reports.
     */
    public static function fill(Occurrence $occurrence): void
    {
        $empty = blank($occurrence->venue_latitude) && blank($occurrence->venue_longitude);

        // Compared as numbers: the column hands back "48.1930000" for "48.193".
        $typed = ! $empty && (! $occurrence->exists
            || self::differs($occurrence, 'venue_latitude')
            || self::differs($occurrence, 'venue_longitude'));

        // Noted with the switch off too: what somebody types must still count as
        // typed once it is on again.
        if ($typed) {
            $occurrence->venue_geocoded = false;
        }

        if ($typed || ! self::enabled()) {
            return;
        }

        $moved = $occurrence->exists && $occurrence->isDirty(self::ADDRESS);

        $wanted = $empty
            ? ! $occurrence->exists || $moved || $occurrence->isDirty(['venue_latitude', 'venue_longitude'])
            : $moved && $occurrence->venue_geocoded;

        if (! $wanted) {
            return;
        }

        $point = self::locate($occurrence);
        [$occurrence->venue_latitude, $occurrence->venue_longitude] = $point ?? [null, null];
        $occurrence->venue_geocoded = $point !== null;
    }

    private static function differs(Occurrence $occurrence, string $column): bool
    {
        $new = $occurrence->getAttribute($column);
        $old = $occurrence->getRawOriginal($column);

        return blank($new) || blank($old) ? blank($new) !== blank($old) : (float) $new !== (float) $old;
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

        try {
            if ($cached = Cache::get($key)) {
                return $cached;
            }

            self::takeTurn();

            $response = Http::withUserAgent(self::userAgent())
                ->timeout(5)
                ->get((string) config('events.geocoding.url'), $query)
                ->throw();

            $lat = $response->json('0.lat');
            $lon = $response->json('0.lon');

            if (! is_numeric($lat) || ! is_numeric($lon)) {
                return null;
            }

            Cache::forever($key, [(string) $lat, (string) $lon]);

            return [(string) $lat, (string) $lon];
        } catch (Throwable $e) {
            Log::warning('[events] Geocoding failed, the date is saved without coordinates.', ['exception' => $e::class]);

            return null;
        }
    }

    /**
     * One request a second, across processes. Two seconds, because the file and
     * database stores count whole seconds and a one-second key can expire at once.
     * Bounded: a cache that never grants the key must not hang the save.
     */
    private static function takeTurn(): void
    {
        for ($try = 0; $try < 16; $try++) {
            if (Cache::add('events.geocode.throttle', true, 2)) {
                return;
            }

            Sleep::for(250)->milliseconds();
        }

        throw new RuntimeException('No turn for a geocoding request.');
    }

    private static function userAgent(): string
    {
        return (string) (config('events.geocoding.user_agent')
            ?: 'goldnead/statamic-events ('.config('app.url').')');
    }
}
