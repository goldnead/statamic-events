<?php

use Goldnead\Events\Models\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

beforeEach(function () {
    config(['events.geocoding.enabled' => true]);
    Http::preventStrayRequests();
});

function geoDate(array $extra = [])
{
    return Event::factory()->create()->occurrences()->create($extra + [
        'starts_at' => now()->addWeek(),
        'venue_name' => 'Theater Akzent',
        'venue_address' => 'Theresianumgasse 18',
        'venue_postal_code' => 'A-1040',
        'venue_city' => 'Wien',
        'venue_country' => 'AT',
    ]);
}

it('asks nobody while the switch is off', function () {
    config(['events.geocoding.enabled' => false]);
    Http::fake();

    expect(geoDate()->venue_latitude)->toBeNull();
    Http::assertNothingSent();
});

it('fills the coordinates from the address and says who it is', function () {
    Http::fake(['*' => Http::response([['lat' => '48.1934', 'lon' => '16.3712']])]);

    $date = geoDate()->fresh();

    expect((float) $date->venue_latitude)->toBe(48.1934)
        ->and((float) $date->venue_longitude)->toBe(16.3712);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'postalcode=1040')
        && str_contains($request->url(), 'countrycodes=at')
        && str_contains($request->header('User-Agent')[0], 'statamic-events'));
});

it('never overwrites coordinates entered by hand', function () {
    Http::fake();

    $date = geoDate(['venue_latitude' => '1.5', 'venue_longitude' => '2.5']);

    expect((float) $date->venue_latitude)->toBe(1.5);
    Http::assertNothingSent();
});

it('keeps a hand-typed point when the address changes', function () {
    Http::fake();

    $date = geoDate(['venue_latitude' => '1.5', 'venue_longitude' => '2.5']);
    $date->update(['venue_address' => 'Weg 1a']);

    expect((float) $date->fresh()->venue_latitude)->toBe(1.5);
    Http::assertNothingSent();
});

it('remembers a point typed while the switch was off', function () {
    Http::fake(['*' => Http::response([['lat' => '48.1934', 'lon' => '16.3712']])]);

    $date = geoDate()->fresh();

    config(['events.geocoding.enabled' => false]);
    $date->update(['venue_latitude' => '1.5', 'venue_longitude' => '2.5']);

    config(['events.geocoding.enabled' => true]);
    $date->update(['venue_address' => 'Weg 1a']);

    expect((float) $date->fresh()->venue_latitude)->toBe(1.5);
    Http::assertSentCount(1);
});

it('leaves a single typed coordinate alone', function () {
    Http::fake();

    expect((float) geoDate(['venue_latitude' => '1.5'])->venue_latitude)->toBe(1.5);
    Http::assertNothingSent();
});

it('gives up instead of hanging when the cache cannot hold the throttle', function () {
    config(['cache.default' => 'null', 'cache.stores.null' => ['driver' => 'null']]);
    Sleep::fake();
    Http::fake();

    expect(geoDate()->exists)->toBeTrue();
    Http::assertNothingSent();
});

it('saves without coordinates when the service fails, never 0,0', function () {
    Http::fake(['*' => Http::response('nein', 500)]);

    $date = geoDate()->fresh();

    expect($date->exists)->toBeTrue()
        ->and($date->venue_latitude)->toBeNull()
        ->and($date->venue_longitude)->toBeNull();
});

it('looks again when the address changes, and drops the old point if it finds nothing', function () {
    Http::fake(['*' => Http::sequence()
        ->push([['lat' => '48.1934', 'lon' => '16.3712']])
        ->push([])]);

    $date = geoDate()->fresh();
    $date->update(['venue_address' => 'Nirgendwo 1']);

    expect($date->fresh()->venue_latitude)->toBeNull();
});

it('does not ask again for a save that leaves the address alone', function () {
    Http::fake(['*' => Http::response([])]);

    $date = geoDate();
    $date->cancel('krank');

    Http::assertSentCount(1);
});
