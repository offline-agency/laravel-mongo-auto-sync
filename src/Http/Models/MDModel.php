<?php

namespace OfflineAgency\MongoAutoSync\Http\Models;

use InvalidArgumentException;
use OfflineAgency\MongoAutoSync\Eloquent\Model as Eloquent;
use OfflineAgency\MongoAutoSync\Helpers\RandomSampler;
use OfflineAgency\MongoAutoSync\Traits\Helper;
use OfflineAgency\MongoAutoSync\Traits\MainMongoTrait;
use OfflineAgency\MongoAutoSync\Traits\ModelAdditionalMethod;
use OfflineAgency\MongoAutoSync\Traits\PlainMongoTrait;
use OfflineAgency\MongoAutoSync\Traits\RelationshipMongoTrait;

class MDModel extends Eloquent
{
    use Helper, MainMongoTrait, ModelAdditionalMethod, PlainMongoTrait, RelationshipMongoTrait;

    /**
     * Revision of a document written through a constrained write (a referenced child written by its parent):
     * incremented atomically by every such write, so a write that matches the document always modifies it.
     */
    public const SYNC_REVISION = '_sync_revision';

    /**
     * Incarnation of a source document: a random token set when the document is inserted, never changed. Copies on
     * targets remember the incarnation that wrote them, so a document deleted and inserted again with the same _id
     * is not mistaken for the deleted one (see docs/4.x/concurrency.md). Compared for equality only.
     */
    public const SYNC_EPOCH = '_sync_epoch';

    /**
     * Field of a target document with the revision of each copy written on it by target sync (one entry per
     * relation and source: m = method on the target, id = ref_id, r = source revision, e = source incarnation,
     * s = 1 present / 0 removed / -1 source deleted). See docs/4.x/concurrency.md.
     */
    public const SYNC_REFS = '_sync_refs';

    protected $connection = 'mongodb';

    /**
     * @var array<int, string>
     */
    protected $dates = [
        'deleted_at',
        'created_at',
        'updated_at',
    ];

    /**
     * The hidden attributes, with the bookkeeping of target sync (SYNC_EPOCH, SYNC_REFS): never part of toArray() /
     * toJson(). SYNC_REVISION stays visible (clients send it back to update referenced children).
     *
     * @return array<int, string>
     */
    public function getHidden()
    {
        return array_values(array_unique([...parent::getHidden(), self::SYNC_EPOCH, self::SYNC_REFS]));
    }

    /**
     * @return mixed
     */
    public function getId()
    {
        return $this->id;
    }

    /**
     * @return string
     */
    public function getCollection()
    {
        return $this->getTable();
    }

    /**
     * Random models of the collection, picked on the server ($sample) among the documents the model's query returns
     * (global scopes, soft deletes, projection, sort, skip, limit and options of its scopes, its connection, the
     * open transaction) and returned in the order of that query with their default $with relations eager loaded.
     *
     * A collection of $size models, or a single model when $size is null, as Collection::random() returns them.
     *
     * @param  int|null  $size  (a callable or another type is passed to Collection::random() after reading every model, as in 3.x)
     * @return mixed
     *
     * @throws InvalidArgumentException when the query returns fewer documents than requested
     */
    public function getRandom($size = 3)
    {
        if ($size !== null && ! is_int($size)) {
            // a callable size is evaluated against every model: the 3.x path reads them all
            return $this->all()->random($size);
        }

        $requested = $size ?? 1;
        if ($requested <= 0) {
            return $this->newCollection();
        }

        $models = RandomSampler::sample($this->newQuery(), $requested);
        if ($models->count() < $requested) {
            throw new InvalidArgumentException("You requested {$requested} items, but there are only {$models->count()} items available.");
        }

        return $size === null ? $models->first() : $models;
    }
}
