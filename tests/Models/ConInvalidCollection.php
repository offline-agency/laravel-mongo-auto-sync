<?php

namespace Tests\Models;

/** A model whose collection name the server rejects: every insert fails as a command. */
class ConInvalidCollection extends ConPlainDefaultKey
{
    protected $table = 'con$invalid';
}
