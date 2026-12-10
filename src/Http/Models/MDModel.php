<?php

namespace OfflineAgency\MongoAutoSync\Http\Models;

use OfflineAgency\MongoAutoSync\Eloquent\Model as Eloquent;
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
     * @param  int  $size
     * @return mixed
     */
    public function getRandom($size = 3)
    {
        return $this->all()->random($size);
    }
}
