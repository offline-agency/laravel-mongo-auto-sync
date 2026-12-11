<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Models\RegDoc;
use Tests\Models\RegMiniDoc;
use Tests\Models\RegTag;

/*
 * RegDoc.status is not editable and its mini model on RegTag copies it. An update that sends another status
 * leaves the source unchanged, but the synchronous sync used to copy the request value to the target while
 * the background sync copied the stored one. Both must project what the source holds.
 */

/**
 * @return array<string, mixed>
 */
function nonEditableRaw(string $collection): array
{
    return DB::connection('mongodb')->getCollection($collection)
        ->findOne([], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
}

beforeEach(function () {
    foreach (['reg_docs', 'reg_tags'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
});

/**
 * @param  array<string, mixed>  $targetAdditionalData
 * @return array{source: array<string, mixed>, mini: array<string, mixed>}
 */
function nonEditableUpdate(bool $background, array $targetAdditionalData = []): array
{
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    $tag = (new RegTag)->storeWithSync(new Request(['name' => 't', 'docs' => '[]', 'kids' => '[]']));
    $tags = json_encode([['ref_id' => $tag->id, 'name' => 't']]);
    $doc = (new RegDoc)->storeWithSync(new Request(['name' => 'd', 'status' => 'draft', 'tags' => $tags]));

    RegDoc::find($doc->id)->updateWithSync(new Request(['name' => 'd2', 'status' => 'approved', 'tags' => $tags]), [], [], $targetAdditionalData);

    return ['source' => nonEditableRaw('reg_docs'), 'mini' => nonEditableRaw('reg_tags')['docs'][0]];
}

it('copies the stored value of a non-editable field to the target', function (bool $background) {
    ['source' => $source, 'mini' => $mini] = nonEditableUpdate($background);

    expect($source['status'])->toBe('draft')
        ->and($source['name'])->toBe('d2')
        ->and($mini['status'])->toBe('draft')
        ->and($mini['name'])->toBe('d2');
})->with(['synchronous' => [false], 'background' => [true]]);

it('stores and copies a non-editable field when the document is created', function () {
    $tag = (new RegTag)->storeWithSync(new Request(['name' => 't', 'docs' => '[]', 'kids' => '[]']));
    (new RegDoc)->storeWithSync(new Request(['name' => 'd', 'status' => 'draft', 'tags' => json_encode([['ref_id' => $tag->id, 'name' => 't']])]));

    expect(nonEditableRaw('reg_docs')['status'])->toBe('draft')
        ->and(nonEditableRaw('reg_tags')['docs'][0]['status'])->toBe('draft');
});

it('still applies an explicit target_additional_data override on the synchronous path', function () {
    ['mini' => $mini] = nonEditableUpdate(false, [RegMiniDoc::class => ['status' => 'overridden']]);

    expect($mini['status'])->toBe('overridden');
});
