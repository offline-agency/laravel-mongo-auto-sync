<?php

namespace OfflineAgency\MongoAutoSync\Exceptions;

/**
 * A constrained update or delete (see MDModel::withWriteConstraint()) matched no document: the document no longer
 * satisfies the constraint (another request changed its owner or its revision, or deleted it). Nothing was written
 * and no "after" model event (updated, deleted, trashed) fired.
 */
class ConstrainedWriteMissedException extends ReferencedConflictException
{
    //
}
