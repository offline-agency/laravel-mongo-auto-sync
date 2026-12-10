<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Regression fixture: the target of RegDoc.tags and RegKid.tags.
 */
class RegTag extends MDModel
{
    protected $table = 'reg_tags';

    protected $items = ['name' => []];

    protected $mongoRelation = [
        'docs' => ['type' => 'EmbedsMany', 'model' => RegMiniDoc::class, 'has-target' => false],
        'kids' => ['type' => 'EmbedsMany', 'model' => RegMiniKid::class, 'has-target' => false],
    ];

    public function docs()
    {
        return $this->embedsMany(RegMiniDoc::class);
    }

    public function kids()
    {
        return $this->embedsMany(RegMiniKid::class);
    }
}
