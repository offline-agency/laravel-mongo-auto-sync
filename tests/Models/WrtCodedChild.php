<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Referenced child of WrtCodedParent identified by a custom string primary key ("code"), not by _id.
 *
 * @property string $code
 * @property string $title
 */
class WrtCodedChild extends MDModel
{
    protected $table = 'wrt_coded_children';

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $items = [
        'title' => [],
    ];
}
