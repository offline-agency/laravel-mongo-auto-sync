<?php

use OfflineAgency\MongoAutoSync\Exceptions\InvalidRequestException;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;

test('empty and null payloads hold no document and are accepted', function (mixed $value) {
    SyncHelper::assertSafeRefIds('navigation', $value);

    expect(true)->toBeTrue();
})->with([
    'empty string' => [''],
    'blank string' => ['  '],
    'JSON null' => ['null'],
    'null' => [null],
]);

test('a payload that is not valid JSON is rejected instead of being read as empty', function () {
    expect(fn () => SyncHelper::assertSafeRefIds('navigation', 'not json'))
        ->toThrow(InvalidRequestException::class, "Invalid JSON in relationship 'navigation': Syntax error"); // PHP 8.6 appends the location to json_decode's message
});

test('documents of a JSON list or object with plain ids are accepted', function (string $payload) {
    SyncHelper::assertSafeRefIds('navigation', $payload);

    expect(true)->toBeTrue();
})->with([
    'list' => ['[{"ref_id": "650000000000000000000001"}, {"ref_id": null}, {"text": "no id"}]'],
    'object' => ['{"first": {"ref_id": "plain-id"}}'],
    'integer ref_id (an integer _id of the target)' => ['[{"ref_id": 7}]'],
]);

test('payloads that are not a JSON string, or that hold a non plain id, are rejected', function (mixed $payload, string $message, array $idKeys = ['ref_id']) {
    expect(fn () => SyncHelper::assertSafeRefIds('navigation', $payload, $idKeys))->toThrow(InvalidRequestException::class, $message);
})->with([
    'array' => [[['ref_id' => ['$ne' => null]]], "Invalid payload for relationship 'navigation': expected a JSON string, got array."],
    'operator in a list' => ['[{"ref_id": {"$ne": null}}]', "Invalid ref_id in relationship 'navigation': expected a string id, got stdClass."],
    'operator in an object' => ['{"x": {"ref_id": {"$ne": null}}}', "Invalid ref_id in relationship 'navigation': expected a string id, got stdClass."],
    'decimal' => ['[{"ref_id": 7.5}]', "Invalid ref_id in relationship 'navigation': expected a string id, got float."],
    'boolean' => ['[{"ref_id": true}]', "Invalid ref_id in relationship 'navigation': expected a string id, got bool."],
    'integer id of a referenced child' => ['[{"id": 7}]', "Invalid id in relationship 'navigation': expected a string id, got int.", ['id', '_id']],
]);

test('referenced relationships check id and _id', function () {
    SyncHelper::assertSafeRefIds('books', '[{"id": "650000000000000000000001", "ref_id": {"ignored": true}}]', SyncHelper::idKeysFor('HasMany'));

    expect(fn () => SyncHelper::assertSafeRefIds('books', '[{"_id": {"$gt": ""}}]', SyncHelper::idKeysFor('HasMany')))
        ->toThrow(InvalidRequestException::class, "Invalid _id in relationship 'books': expected a string id, got stdClass.");
});
