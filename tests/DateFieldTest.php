<?php

use Illuminate\Http\Request;
use MongoDB\BSON\UTCDateTime;
use Tests\Models\Event;

beforeEach(fn () => Event::truncate());
afterEach(fn () => Event::truncate());

function featuredEvent(string $startsAt): string
{
    return (string) json_encode([
        (object) [
            'ref_id' => 'featured-1',
            'name' => 'Opening',
            'starts_at' => $startsAt,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ],
    ]);
}

it('stores an md field with a date as UTCDateTime', function () {
    $event = (new Event)->storeWithSync(new Request, [
        'name' => 'Launch',
        'starts_at' => '2026-11-24 10:00:00',
        'featured' => featuredEvent('2026-11-24 10:00:00'),
    ]);

    expect(new UTCDateTime($event->starts_at))
        ->toEqual(new UTCDateTime(strtotime('2026-11-24 10:00:00') * 1000))
        ->and($event->featured->name)->toBe('Opening')
        ->and($event->featured->starts_at)->not->toBeNull()
        ->and($event->featured->created_at)->not->toBeNull()
        ->and($event->featured->updated_at)->not->toBeNull();
});

it('stores an md field with an empty value as null', function () {
    $event = (new Event)->storeWithSync(new Request, [
        'name' => 'Launch',
        'starts_at' => '',
        'featured' => featuredEvent(''),
    ]);

    expect($event->starts_at)->toBeNull()
        ->and($event->featured->starts_at)->toBeNull();
});
