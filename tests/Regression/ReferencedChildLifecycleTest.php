<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use Tests\Models\RegKid;
use Tests\Models\RegRoot;
use Tests\Models\RegTag;

/*
 * A referenced child deleted through its parent (left out of the payload, or cascaded by destroyWithSync with
 * onParentDelete = delete) used to be removed with a plain delete(): its own referenced children stayed behind,
 * and its copies on target collections too. It must go through its own destroyWithSync().
 */

/**
 * @return array{kids: int, grands: int, tag_kids: int}
 */
function lifecycleCounts(): array
{
    $raw = fn (string $collection) => DB::connection('mongodb')->getCollection($collection)
        ->find([], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']])->toArray();
    $tags = $raw('reg_tags');

    return ['kids' => count($raw('reg_kids')), 'grands' => count($raw('reg_grands')), 'tag_kids' => count($tags[0]['kids'] ?? [])];
}

beforeEach(function () {
    foreach (['reg_roots', 'reg_kids', 'reg_grands', 'reg_tags'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
});

/**
 * @return array{RegRoot, RegKid}
 */
function lifecycleTree(): array
{
    $tag = (new RegTag)->storeWithSync(new Request(['name' => 't', 'docs' => '[]', 'kids' => '[]']));
    $root = (new RegRoot)->storeWithSync(new Request(['name' => 'r', 'kids' => '[]']));
    $kid = new RegKid;
    $kid->reg_root_id = $root->id;
    $kid = $kid->storeWithSync(new Request([
        'title' => 'k',
        'grands' => json_encode([['title' => 'g']]),
        'tags' => json_encode([['ref_id' => $tag->id, 'name' => 't']]),
    ]));

    expect(lifecycleCounts())->toBe(['kids' => 1, 'grands' => 1, 'tag_kids' => 1]);

    return [$root, $kid];
}

it('deletes the grandchildren and target copies of a child left out of the payload', function (bool $background) {
    [$root] = lifecycleTree();
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);

    RegRoot::find($root->id)->updateWithSync(new Request(['name' => 'r', 'kids' => '[]']));

    expect(lifecycleCounts())->toBe(['kids' => 0, 'grands' => 0, 'tag_kids' => 0]);
})->with(['synchronous' => [false], 'background' => [true]]);

it('deletes the grandchildren and target copies of the children of a destroyed parent', function (bool $background) {
    [$root] = lifecycleTree();
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);

    RegRoot::find($root->id)->destroyWithSync();

    expect(lifecycleCounts())->toBe(['kids' => 0, 'grands' => 0, 'tag_kids' => 0])
        ->and(RegRoot::count())->toBe(0);
})->with(['synchronous' => [false], 'background' => [true]]);

it('keeps everything of a child that moved to another parent before the delete', function () {
    [$root, $kid] = lifecycleTree();
    $other = (new RegRoot)->storeWithSync(new Request(['name' => 'other', 'kids' => '[]']));
    $deleted = 0;
    RegKid::deleted(function () use (&$deleted) {
        $deleted++;
    });
    $parent = RegRoot::find($root->id);
    // re-parented between the read of the payload and the delete
    RegKid::retrieved(function (RegKid $child) use ($kid, $other) {
        if ($child->id === $kid->id && $child->reg_root_id !== $other->id) {
            DB::connection('mongodb')->getCollection('reg_kids')->updateOne(['_id' => new ObjectId($kid->id)], ['$set' => ['reg_root_id' => $other->id]]);
        }
    });

    $parent->updateWithSync(new Request(['name' => 'r', 'kids' => '[]']));

    expect(lifecycleCounts())->toBe(['kids' => 1, 'grands' => 1, 'tag_kids' => 1])
        ->and($deleted)->toBe(0)
        ->and(RegKid::find($kid->id)->reg_root_id)->toBe($other->id);
});
