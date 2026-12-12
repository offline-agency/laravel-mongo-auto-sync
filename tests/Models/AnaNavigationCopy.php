<?php

namespace Tests\Models;

/**
 * Navigation stored in another collection: its documents can share an _id with those of Navigation while being
 * other sources of the same SubItem EmbedsOne inverse.
 */
class AnaNavigationCopy extends Navigation
{
    protected $table = 'ana_navigation_copy';
}
