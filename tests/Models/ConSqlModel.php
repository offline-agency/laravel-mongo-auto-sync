<?php

namespace Tests\Models;

use Illuminate\Database\Eloquent\Model;

/** An Eloquent model of a SQL connection (never queried). */
class ConSqlModel extends Model
{
    protected $connection = 'con_sql';

    protected $table = 'con_sql_models';
}
