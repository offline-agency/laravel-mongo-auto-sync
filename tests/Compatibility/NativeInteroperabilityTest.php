<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use OfflineAgency\MongoAutoSync\Relationships\EmbedsMany;
use Tests\Models\NatNativeCopy;
use Tests\Models\NatNativeParent;
use Tests\Models\NatNativeWrtTarget;
use Tests\Models\NatPackageParent;
use Tests\Models\WrtSource;

/*
 * Differential tests (C2): the embedded relations the package exposes (OfflineAgency\MongoAutoSync\Eloquent\Model::
 * embedsMany() / embedsOne()) against the native ones of mongodb/laravel-mongodb, on the same collection, for
 * hydration, casts, ids, eager loading and the collection API. Class names are reduced to their role so the two
 * scenarios can be compared; the differences that remain are asserted explicitly and documented in
 * docs/4.x/native-interoperability.md.
 */

beforeEach(fn () => DB::connection('mongodb')->getCollection('nat_parents')->drop());

function natRole(object|string $value): string
{
    $class = is_object($value) ? $value::class : $value;

    return str_replace(['NatNative', 'NatPackage'], 'Nat', class_basename($class));
}

function natRaw(mixed $id): array
{
    return DB::connection('mongodb')->getCollection('nat_parents')->findOne(['_id' => new ObjectId((string) $id)], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
}

/** The types of a stored document, recursively (values replaced by their BSON type). */
function natTypes(mixed $value): mixed
{
    return is_array($value) ? array_map(natTypes(...), $value) : get_debug_type($value);
}

/**
 * @param  class-string  $parentClass
 * @return array<string, mixed>
 */
function natScenario(string $parentClass): array
{
    $parent = $parentClass::create(['name' => 'p', 'rank' => '3']);
    $first = $parent->lines()->create(['sku' => 'A', 'qty' => '2', 'price' => '9.5', 'active' => 1, 'shipped_at' => '2026-01-02 03:04:05', 'tags' => ['x', 'y']]);
    $parent->lines()->create(['sku' => 'B', 'qty' => 7, 'price' => 1, 'active' => 0, 'shipped_at' => null, 'tags' => []]);
    $address = $parent->address()->create(['city' => 'Rome', 'zip' => '00100', 'verified_at' => '2026-02-03 04:05:06']);

    $fresh = $parentClass::find($parent->getKey());
    $line = $fresh->lines->first();
    $eager = $parentClass::with(['lines', 'address'])->get()->first();

    $casts = [
        'qty' => $line->qty,
        'price' => $line->price,
        'active' => $line->active,
        'shipped_at' => $line->shipped_at?->format('Y-m-d H:i:s'),
        'tags' => $line->tags,
        'zip' => $fresh->address->zip,
        'verified_at' => $fresh->address->verified_at?->format('Y-m-d H:i:s'),
    ];

    // an embedded model saved on its own updates its copy in the parent
    $line->qty = 5;
    $line->save();
    $afterSave = $parentClass::find($parent->getKey());

    $raw = natRaw($parent->getKey());

    return [
        'created line key' => get_debug_type($first->getKey()),
        'created address key' => get_debug_type($address->getKey()),
        'created line exists' => $first->exists,
        'parent rank cast' => $fresh->rank,
        'lines collection' => get_debug_type($fresh->lines) === 'Illuminate\Database\Eloquent\Collection' ? 'Eloquent Collection' : 'Eloquent Collection subclass',
        'line class' => natRole($line),
        'address class' => natRole($fresh->address),
        'line exists' => $line->exists,
        'line key equals created key' => (string) $line->getKey() === (string) $first->getKey(),
        'line key type' => get_debug_type($line->getKey()),
        'line id attribute' => is_string($line->id) && strlen($line->id) === 24,
        'casts' => $casts,
        'second line casts' => [$fresh->lines[1]->qty, $fresh->lines[1]->price, $fresh->lines[1]->active, $fresh->lines[1]->shipped_at],
        'eager loaded' => [$eager->relationLoaded('lines'), $eager->relationLoaded('address'), $eager->lines->count(), natRole($eager->address)],
        'collection where' => $fresh->lines()->where('qty', '>', 3)->pluck('sku')->all(),
        'relation count' => $fresh->lines()->count(),
        'find by key' => $fresh->lines()->find((string) $first->getKey())?->sku,
        'saved embedded qty' => $afterSave->lines->first()->qty,
        'parent to array' => array_keys($afterSave->toArray()),
        'line to array' => array_keys($afterSave->lines->first()->toArray()),
        'line id in array' => get_debug_type($afterSave->toArray()['lines'][0]['id'] ?? $afterSave->toArray()['lines'][0]['_id'] ?? null),
        'raw types' => natTypes(array_diff_key($raw, ['updated_at' => 1, 'created_at' => 1])),
        'query on embedded field' => $parentClass::where('lines.sku', 'B')->count(),
        'query on embedded one' => $parentClass::where('address.city', 'Rome')->count(),
    ];
}

test('package embedded relations hydrate, cast and key their models as native ones', function () {
    $native = natScenario(NatNativeParent::class);
    DB::connection('mongodb')->getCollection('nat_parents')->drop();
    $package = natScenario(NatPackageParent::class);

    expect($native['casts'])->toBe([
        'qty' => 2,
        'price' => 9.5,
        'active' => true,
        'shipped_at' => '2026-01-02 03:04:05',
        'tags' => ['x', 'y'],
        'zip' => 100,
        'verified_at' => '2026-02-03 04:05:06',
    ]);
    expect($package)->toBe($native);
});

test('the package parent relation of an embedded model is a package relation', function () {
    $parent = NatPackageParent::create(['name' => 'p']);
    $parent->lines()->create(['sku' => 'A']);

    $line = NatPackageParent::find($parent->getKey())->lines->first();

    expect($line->getParentRelation())->toBeInstanceOf(EmbedsMany::class)
        ->and($line->getParentRelation())->not->toBeInstanceOf(MongoDB\Laravel\Relations\EmbedsMany::class);
});

test('relation aggregates on embedded relations are unsupported on package models only', function (string $relation) {
    $native = NatNativeParent::create(['name' => 'n']);
    $native->lines()->create(['sku' => 'A']);
    $native->address()->create(['city' => 'Rome']);

    expect(NatNativeParent::withCount($relation)->first()->{$relation.'_count'})->toBe(1)
        ->and(fn () => NatPackageParent::withCount($relation)->get())->toThrow(LogicException::class, 'is not supported for relation aggregates.');
})->with(['lines', 'address']);

test('a native model reads the copies the package sync writes, without an embedded key', function () {
    foreach (['wrt_targets', 'wrt_sources'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
    $target = NatNativeWrtTarget::create(['name' => 'T']);
    $source = (new WrtSource)->storeWithSync(new Request, [
        'name' => 'S',
        'main' => '[]',
        'targets' => json_encode([['ref_id' => (string) $target->getKey(), 'name' => 'T']]),
    ]);

    $copies = NatNativeWrtTarget::find($target->getKey())->sources;

    // a copy is identified by its ref_id: it has no _id, so the native relation cannot find() or update it by key
    expect($copies)->toHaveCount(1)
        ->and($copies->first())->toBeInstanceOf(NatNativeCopy::class)
        ->and((string) $copies->first()->ref_id)->toBe((string) $source->getKey())
        ->and($copies->first()->name)->toBe('S')
        ->and($copies->first()->getKey())->toBeNull()
        ->and(array_key_exists('_id', DB::connection('mongodb')->getCollection('wrt_targets')->findOne([], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']])['sources'][0]))->toBeFalse();
});
