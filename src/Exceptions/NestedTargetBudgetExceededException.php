<?php

namespace OfflineAgency\MongoAutoSync\Exceptions;

/**
 * A write would refresh or remove the nested copies of a source on more target documents than the fan-out budget
 * of declared nested targets allows (laravel-mongo-auto-sync.nested_targets.max_targets). It is raised before any
 * nested copy is written (on the synchronous path, before the source itself is saved).
 */
class NestedTargetBudgetExceededException extends MongoAutoSyncException
{
    //
}
