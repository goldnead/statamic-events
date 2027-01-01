<?php

use Goldnead\Events\Models\Event;
use Goldnead\Events\Tags\Events as EventsTag;
use Statamic\Facades\Antlers;

it('puts upcoming dates with coordinates on the map and counts the rest', function () {
    $event = Event::factory()->published()->create();
    $date = fn (array $extra) => $event->occurrences()->create($extra + [
        'starts_at' => now()->addWeek(),
        'venue_name' => 'Theater Akzent',
    ]);

    $placed = $date(['venue_postal_code' => 'A-1070', 'venue_latitude' => '48.2', 'venue_longitude' => '16.3']);
    $date([]);
    $date(['venue_latitude' => '48.2']);
    $date(['venue_latitude' => '1', 'venue_longitude' => '1', 'starts_at' => now()->subWeek()]);
    $date(['venue_latitude' => '2', 'venue_longitude' => '2'])->cancel('krank');
    // Online only: belongs on no map and is not a missing address either.
    $date(['venue_name' => null, 'online_url' => 'https://example.test/live']);

    $map = resolve(EventsTag::class)->setParser(Antlers::parser())->setContext([])->setParameters([])->map()[0];

    expect($map['total'])->toBe(3)
        ->and($map['mapped'])->toBe(1)
        ->and($map['missing'])->toBe(2)
        ->and($map['markers'][0]['id'])->toBe($placed->uuid)
        ->and($map['markers'][0]['latitude'])->toBe(48.2)
        ->and($map['markers'][0]['longitude'])->toBe(16.3)
        ->and($map['markers'][0]['venue_postal_code'])->toBe('A-1070');

    // The limit counts venues: an online date must not use it up.
    $date(['venue_name' => null, 'online_url' => 'https://example.test/live', 'starts_at' => now()->addDay()]);
    $limited = resolve(EventsTag::class)->setParser(Antlers::parser())->setContext([])->setParameters(['limit' => 1])->map()[0];

    expect($limited['total'])->toBe(1);
});
