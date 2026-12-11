<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Regression fixture: a source with a non-editable field that its mini model on RegTag copies.
 */
class RegDoc extends MDModel
{
    protected $table = 'reg_docs';

    protected $items = ['name' => [], 'status' => ['is-editable' => false]];

    protected $mongoRelation = [
        'tags' => ['type' => 'EmbedsMany', 'model' => RegMiniTag::class, 'modelTarget' => RegTag::class, 'methodOnTarget' => 'docs', 'modelOnTarget' => RegMiniDoc::class, 'typeOnTarget' => 'EmbedsMany'],
    ];

    public function tags()
    {
        return $this->embedsMany(RegMiniTag::class);
    }
}
