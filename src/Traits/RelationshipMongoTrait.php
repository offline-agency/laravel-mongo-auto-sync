<?php

namespace OfflineAgency\MongoAutoSync\Traits;

use DateTime;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use LogicException;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Driver\Exception\BulkWriteException;
use MongoDB\Laravel\Connection as MongoConnection;
use MongoDB\Laravel\Query\Builder as MongoQueryBuilder;
use OfflineAgency\MongoAutoSync\Context\SyncContext;
use OfflineAgency\MongoAutoSync\Exceptions\ConstrainedWriteMissedException;
use OfflineAgency\MongoAutoSync\Exceptions\MongoAutoSyncException;
use OfflineAgency\MongoAutoSync\Exceptions\ReferencedConflictException;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use OfflineAgency\MongoAutoSync\Relationships\ReferencedWritePlan;
use OfflineAgency\MongoAutoSync\Relationships\ReferencedWritePlanner;
use stdClass;

trait RelationshipMongoTrait
{
    /**
     * @param  array<string, mixed>  $options
     * @return void
     *
     * @throws MongoAutoSyncException
     */
    public function processAllRelationships(Request $request, string $event, string $parent, string $counter, array $options)
    {
        $this->setMiniModels(); // For target Sync

        // Get the relation info
        $relations = $this->getMongoRelation();

        // Process all relationships
        foreach ($relations as $method => $relation) {
            // Get Relation Save Mode
            $type = SyncHelper::toString($relation['type']);
            $model = SyncHelper::toString($relation['model']);
            $hasTarget = SyncHelper::hasTarget($relation);
            if ($hasTarget) {
                $modelTarget = SyncHelper::toString($relation['modelTarget']);
                $methodOnTarget = SyncHelper::toString($relation['methodOnTarget']);
                $modelOnTarget = SyncHelper::toString($relation['modelOnTarget']);
                $typeOnTarget = Arr::has($relation, 'typeOnTarget') ? Arr::get($relation, 'typeOnTarget') : 'EmbedsMany';
            } else {
                $modelTarget = '';
                $methodOnTarget = '';
                $modelOnTarget = '';
                $typeOnTarget = '';
            }

            $is_EO = SyncHelper::is_EO($type);
            $is_EM = SyncHelper::is_EM($type);
            $is_HO = SyncHelper::is_HO($type);
            $is_HM = SyncHelper::is_HM($type);

            $is_EM_target = SyncHelper::is_EM($typeOnTarget);
            $is_EO_target = SyncHelper::is_EO($typeOnTarget);

            $key = $parent.$method.$counter;
            // keep mode: a full store creating the document stores an omitted relationship empty, as an explicit
            // null; otherwise a missing relationship without target is left as stored, one with target only
            // refreshes its targets. An embedded document is rebuilt from the request: an omitted relationship
            // of it is still rejected.
            $emptyOnNewDocument = ! $request->has($key) && $parent === '' && $this->storesNewDocument
                && ! $this->getHasPartialRequest() && $this->keepsMissingRelationships();
            $hasKey = $request->has($key) || $emptyOnNewDocument;
            $is_skippable = ! $hasKey && ($parent === ''
                ? $this->keepsMissingRelationship($hasTarget)
                : $this->getIsSkippable(false, $hasTarget));

            if ($is_skippable) {
                continue;
            }
            $partialRequest = $this->getPartialGeneratedRequest();
            $current_request = $hasKey ? $request : ($partialRequest ?? $request);

            $value = $emptyOnNewDocument ? null : $this->getRelationshipRequest($key, $current_request);

            $is_embeds_has_to_be_updated = $hasKey;

            if (! is_null($value) && ! ($value == '') && ! ($value == '[]')) {
                SyncHelper::assertSafeRefIds($key, $value, SyncHelper::idKeysFor($type));
                $objs = SyncHelper::payloadDocuments($key, $value);
            } else {
                $objs = SyncHelper::getArrayWithEmptyObj($model, $is_EO, $is_EM);
            }

            if ($is_EO || $is_EM) {// EmbedsOne Create - EmbedsMany Create
                if ($event == 'update' && $is_embeds_has_to_be_updated) {

                    // Delete EmbedsMany or EmbedsOne on Target - TODO: check if it is necessary to run deleteTargetObj method
                    if ($hasTarget) {
                        $this->deleteTargetObj($method, $modelTarget, $methodOnTarget, $is_EO, $is_EO_target, $is_EM_target);
                    }
                    // the stored list is replaced by the one built below and saved once (the items were checked before
                    // anything was written): no intermediate save of an empty list
                    if ($is_EM) {
                        $this->$method = [];
                    }
                }

                if (! empty($objs)) {
                    if ($is_EM) {
                        $this->tempEM = [];
                    }

                    $i = 0;
                    foreach ($objs as $obj) {
                        $this->processOneEmbeddedRelationship(
                            $request,
                            $obj,
                            $type,
                            $model,
                            $method,
                            $modelTarget,
                            $methodOnTarget,
                            $modelOnTarget, $event,
                            $hasTarget,
                            $is_EO,
                            $is_EM,
                            $is_EO_target,
                            $is_EM_target,
                            $i,
                            $is_embeds_has_to_be_updated,
                            $options);
                        $i++;
                    }

                    // a relationship absent from the request is only propagated to its targets: keep the stored copy
                    if ($is_EM && $is_embeds_has_to_be_updated) {
                        $this->$method = $this->tempEM;
                    }
                } elseif ($is_embeds_has_to_be_updated) {
                    $this->$method = [];
                }
                $this->save();
            } elseif ($is_HM || $is_HO) {
                // children left out are deleted only when the request carries the relationship
                $this->processReferencedRelationship(ReferencedWritePlanner::plan($this, $method, $relation, $objs), $is_embeds_has_to_be_updated);
            }
        }
    }

    /**
     * Upsert the mini model of a source on this target with atomic updates: concurrent jobs writing other
     * sources on the same target cannot overwrite each other, and the same source is never duplicated.
     * The updates run through the laravel-mongodb query builder, so they join the connection's transaction.
     *
     * @param  object  $mini_model
     * @param  bool  $is_EO_target
     * @param  bool  $is_EM_target
     * @return void
     */
    public function updateRelationWithSync($mini_model, string $method_on_target, $is_EO_target, $is_EM_target)
    {
        /** @var MDModel $mini_model */
        $mini_attributes = $mini_model->getAttributes();
        $touch = $this->touchedTimestamp();

        if ($is_EM_target) {
            $ref_ids = SyncHelper::idVariants($mini_attributes['ref_id'] ?? null);
            // a null field cannot be pushed to
            $this->targetQuery()->whereNull($method_on_target)->update(['$set' => [$method_on_target => []]]);
            if ($ref_ids !== []) {
                $this->targetQuery()->update(['$pull' => [$method_on_target => ['ref_id' => ['$in' => $ref_ids]]]]);
            }
            $update = ['$push' => [$method_on_target => $mini_attributes]];
            if ($touch !== []) {
                $update['$set'] = $touch;
            }
            // skip the push when a concurrent job for the same source already added it
            $this->targetQuery()->whereNotIn($method_on_target.'.ref_id', $ref_ids)->update($update);
        } else {
            $this->targetQuery()->update(['$set' => [$method_on_target => $mini_attributes] + $touch]);
        }

        $this->reloadEmbedded($method_on_target);
    }

    /**
     * The updated_at value to $set with an atomic target write (none without timestamps or updated_at column).
     *
     * @return array<string, mixed>
     */
    private function touchedTimestamp(): array
    {
        $column = $this->getUpdatedAtColumn();
        if (! $this->usesTimestamps() || $column === null) {
            return [];
        }

        return [$column => $this->fromDateTime($this->freshTimestamp())];
    }

    /**
     * laravel-mongodb query on this document only (inherits session, maxTimeMS and read preference).
     */
    private function targetQuery(): MongoQueryBuilder
    {
        $connection = $this->getConnection();
        $query = $connection instanceof MongoConnection ? $this->newQueryWithoutScopes()->getQuery() : null;
        if (! $query instanceof MongoQueryBuilder) {
            throw new LogicException('Target sync requires a MongoDB connection, got '.get_class($connection));
        }

        // raw filter: whereIn('_id') would convert a 24-hex string id to an ObjectId and miss documents stored with a
        // string _id; the key keeps its type: an integer _id is matched as an integer, never as the string of its digits
        // @phpstan-ignore argument.type (laravel-mongodb's whereRaw() accepts a filter array; the phpdoc is inherited from Illuminate)
        return $query->whereRaw(['_id' => ['$in' => SyncHelper::idVariants(SyncHelper::storedKey($this))]]);
    }

    /**
     * Refresh the in-memory value of $method after an atomic update.
     */
    private function reloadEmbedded(string $method): void
    {
        // find() casts the key to the model's key type: read it with its stored type
        // @phpstan-ignore argument.type (laravel-mongodb's whereRaw() accepts a filter array)
        $fresh = $this->newQueryWithoutScopes()->whereRaw(['_id' => ['$in' => SyncHelper::idVariants(SyncHelper::storedKey($this))]])->first();
        if (! $fresh instanceof MDModel) {
            return;
        }

        $this->setRawAttributes(array_merge($this->getAttributes(), [$method => $fresh->getAttributes()[$method] ?? null]), true);
        $this->unsetRelation($method);
    }

    /**
     * Remove the mini model of the source $ref_id from this target (atomic update).
     *
     * @return void
     */
    public function removeRelationWithSync(string $method_on_target, mixed $ref_id, bool $is_EO_target, bool $is_EM_target)
    {
        $ref_ids = SyncHelper::idVariants($ref_id);
        if ($ref_ids === [] || (! $is_EM_target && ! $is_EO_target)) {
            return;
        }

        $touch = $this->touchedTimestamp();

        if ($is_EM_target) {
            $update = ['$pull' => [$method_on_target => ['ref_id' => ['$in' => $ref_ids]]]];
            if ($touch !== []) {
                $update['$set'] = $touch;
            }
        } else {
            // only clear the EmbedsOne when it still points at this source
            $update = ['$set' => [$method_on_target => null] + $touch];
        }

        // only documents that still reference the source are touched
        $this->targetQuery()->whereIn($method_on_target.'.ref_id', $ref_ids)->update($update);
        $this->reloadEmbedded($method_on_target);
    }

    /**
     * @param  object|null  $obj
     * @param  string  $type
     * @param  string  $model
     * @param  string  $method
     * @param  string  $modelTarget
     * @param  string  $methodOnTarget
     * @param  string  $modelOnTarget
     * @param  string  $event
     * @param  bool  $hasTarget
     * @param  bool  $is_EO
     * @param  bool  $is_EM
     * @param  bool  $is_EO_target
     * @param  bool  $is_EM_target
     * @param  int  $i
     * @param  bool  $is_embeds_has_to_be_updated
     * @param  array<string, mixed>  $options
     * @return void
     *
     * @throws MongoAutoSyncException
     */
    public function processOneEmbeddedRelationship(Request $request, $obj, $type, $model, $method, $modelTarget, $methodOnTarget, $modelOnTarget, $event, $hasTarget, $is_EO, $is_EM, $is_EO_target, $is_EM_target, $i, $is_embeds_has_to_be_updated, array $options)
    {
        if ($is_embeds_has_to_be_updated) {
            $this->processEmbedOnCurrentCollection($request, $obj, $type, $model, $method, $event, $is_EO, $is_EM, $i, $options);
        }

        if ($hasTarget) {
            $this->processEmbedOnTargetCollection($modelTarget, $obj, $methodOnTarget, $modelOnTarget, $is_EO_target, $is_EM_target, $request, $event, $options);
        }
    }

    /**
     * @return void
     */
    public function deleteTargetObj(string $method, string $modelTarget, string $methodOnTarget, bool $is_EO, bool $is_EO_target, bool $is_EM_target)
    {
        if (! $this->targetSyncEnabled() || config('laravel-mongo-auto-sync.use_background_sync')) {
            return;
        }

        $targetIds = SyncHelper::refIds($this->$method);

        if (! empty($targetIds)) {
            $this->batchHandleSubTarget($targetIds, $modelTarget, $methodOnTarget, $is_EO_target, $is_EM_target);
        }
    }

    /**
     * @param  array<int|string, mixed>  $targetIds
     * @return void
     */
    public function batchHandleSubTarget(array $targetIds, string $modelTarget, string $methodOnTarget, bool $is_EO_target, bool $is_EM_target)
    {
        if (! $is_EM_target) {
            return; // the synchronous path only cleans EmbedsMany targets (unchanged since 3.x)
        }

        /** @var MDModel $modelInstance */
        $modelInstance = SyncContext::targetModel(static::class, SyncContext::connectionName($this), $modelTarget);
        // both stored forms of each id, as the store finds a target (getModelTobeSync())
        $targets = SyncHelper::whereIdIn($modelInstance->newQuery(), $targetIds)->get();

        foreach ($targets as $target) {
            /** @var MDModel $target */
            $target->removeRelationWithSync($methodOnTarget, $this->getId(), $is_EO_target, $is_EM_target);
        }
    }

    /**
     * @param  string|int  $target_id
     * @param  string  $modelTarget
     * @param  string  $methodOnTarget
     * @param  bool  $is_EO_target
     * @param  bool  $is_EM_target
     * @return void
     *
     * @deprecated Use batchHandleSubTarget instead
     */
    public function handleSubTarget($target_id, $modelTarget, $methodOnTarget, $is_EO_target, $is_EM_target)
    {
        // Wrapper for backward compatibility
        $this->batchHandleSubTarget([$target_id], $modelTarget, $methodOnTarget, $is_EO_target, $is_EM_target);
    }

    /**
     * Apply a validated referenced write plan: delete the children left out (when $applyDeletes), then update the
     * kept children and create the new ones through their own storeWithSync / updateWithSync, with the foreign key
     * taken from the relationship configuration.
     *
     * @throws MongoAutoSyncException
     */
    public function processReferencedRelationship(ReferencedWritePlan $plan, bool $applyDeletes): void
    {
        $parentKey = $this->getAttribute($plan->localKey);
        $owner = $plan->owner;
        if ($owner !== null) {
            foreach ($applyDeletes ? $plan->deletes : [] as $child) {
                // a child that left the parent meanwhile is no longer this parent's to delete
                self::writeOwnedChild($plan->method, $owner, $child, self::destroyChild(...), skipWhenGone: true);
            }
            foreach ($plan->updates as $update) {
                $revision = $update['revision'];
                // a revision read by the client is part of the write's filter, as the ownership is
                $constraint = $revision === null ? $owner : (clone $owner)->whereIn(MDModel::SYNC_REVISION, $revision === 0 ? [null, 0] : [$revision]);
                self::writeOwnedChild($plan->method, $constraint, $update['child'], function (MDModel $child) use ($plan, $parentKey, $update) {
                    $child->setAttribute($plan->foreignKey, $parentKey);
                    $child->updateWithSync(new Request($update['attributes']));
                }, skipWhenGone: false, conflict: $revision === null ? null : ReferencedConflictException::changedByAnotherRequest($plan->method));
            }
        }
        foreach ($plan->creates as $create) {
            $child = (new ($plan->childClass))->setConnection($plan->childConnection);
            $child->setAttribute($plan->foreignKey, $parentKey);
            $child->setAttribute(MDModel::SYNC_REVISION, 1);
            if ($create['id'] === null) {
                $child->storeWithSync(new Request($create['attributes']));

                continue;
            }
            $child->setAttribute($child->getKeyName(), new ObjectId($create['id']));
            try {
                $child->storeWithSync(new Request($create['attributes']));
            } catch (BulkWriteException $exception) {
                if (! self::isDuplicateKey($exception)) {
                    throw $exception;
                }
                // another attempt of the same request created the child first: apply this one as its update
                $existing = $owner === null ? null : (clone $owner)->whereKey($create['id'])->first();
                if (! $existing instanceof MDModel) {
                    throw ReferencedConflictException::idInUse($plan->method);
                }
                self::writeOwnedChild($plan->method, $owner, $existing, function (MDModel $child) use ($create) {
                    $child->updateWithSync(new Request($create['attributes']));
                }, skipWhenGone: false);
            }
        }
    }

    private static function isDuplicateKey(BulkWriteException $exception): bool
    {
        foreach ($exception->getWriteResult()->getWriteErrors() as $error) {
            if ($error->getCode() === 11000) {
                return true;
            }
        }

        return false;
    }

    /**
     * Delete the children a referenced relationship holds when the parent is destroyed (onParentDelete = delete):
     * the children owned at that moment, read again through the declared relation (never a cached relation).
     *
     * @param  array<string, mixed>  $relation
     *
     * @throws MongoAutoSyncException
     */
    public function deleteReferencedObj(string $method, array $relation): void
    {
        $plan = ReferencedWritePlanner::owned($this, $method, $relation);
        if ($plan->owner === null) {
            return;
        }
        foreach ($plan->deletes as $child) {
            self::writeOwnedChild($method, $plan->owner, $child, self::destroyChild(...), skipWhenGone: true);
        }
    }

    /**
     * Delete a referenced child through its own destroyWithSync(), so its referenced children (onParentDelete)
     * and its copies on target collections go with it. Run inside writeOwnedChild(): the child's own delete
     * carries the ownership filter; what destroyWithSync() deletes before it (grandchildren, target copies) does
     * not, so a child re-parented in that window keeps its document but loses them (see
     * docs/referenced-relationships.md).
     *
     * @throws MongoAutoSyncException
     */
    private static function destroyChild(MDModel $child): void
    {
        $child->destroyWithSync();
    }

    /**
     * Run $write on a referenced child only while it still belongs to the relation $owner. The relation's conditions
     * are part of the filter of the write itself (withWriteConstraint()): a child that changed owner makes the write
     * match nothing, which aborts it before Eloquent's "after" events (updated, deleted) fire. The child is then
     * skipped ($skipWhenGone, deletes) or reported. The check before the write only fails fast, and covers a child
     * whose write would change nothing (and so would not run).
     *
     * @param  EloquentBuilder<MDModel>  $owner
     * @param  callable(MDModel): mixed  $write
     * @param  ReferencedConflictException|null  $conflict  thrown instead of the "changed owner" conflict
     *
     * @throws ReferencedConflictException
     */
    private static function writeOwnedChild(string $method, EloquentBuilder $owner, MDModel $child, callable $write, bool $skipWhenGone, ?ReferencedConflictException $conflict = null): void
    {
        try {
            // the key with its stored type: whereKey() casts an integer _id to a string and misses it
            if (! SyncHelper::whereIdIn(clone $owner, [SyncHelper::storedKey($child)])->exists()) {
                throw new ConstrainedWriteMissedException('The child no longer belongs to the relation.');
            }
            $child->withWriteConstraint($owner, $write);
        } catch (ConstrainedWriteMissedException) {
            if ($skipWhenGone) {
                return;
            }
            throw $conflict ?? new ReferencedConflictException("A referenced document of relationship '{$method}' changed owner while it was being written.");
        }
    }

    /**
     * @param  object|null  $obj
     * @param  string  $type
     * @param  string  $model
     * @param  string  $method
     * @param  string  $event
     * @param  bool  $is_EO
     * @param  bool  $is_EM
     * @param  int  $i
     * @param  array<string, mixed>  $options
     * @return void
     *
     * @throws MongoAutoSyncException
     */
    private function processEmbedOnCurrentCollection(Request $request, $obj, $type, $model, $method, $event, $is_EO, $is_EM, $i, array $options)
    {
        // Init the embed one model
        /** @var MDModel $embedObj */
        $embedObj = new $model;

        $EOitems = $embedObj->getItems();
        // Current Obj Create
        foreach ($EOitems as $EOkey => $item) {
            if (! is_null($obj)) {
                $is_ML = SyncHelper::isML($item);
                $is_MD = SyncHelper::isMD($item);
                $this->checkPropertyExistence($obj, $EOkey, $method, $model);

                if ($is_ML) {
                    // a map of locales is stored as it is; any other value is the value of the current locale
                    $value = $obj->$EOkey;
                    $embedObj->$EOkey = is_object($value) || is_array($value) ? json_decode((string) json_encode($value), true) : SyncHelper::ml([], $value);
                } elseif ($EOkey == 'updated_at' || $EOkey == 'created_at') {
                    // These are dynamic properties managed by Laravel
                    $embedObj->setAttribute($EOkey, now());
                } elseif ($is_MD) {
                    if ($obj->$EOkey == '' || $obj->$EOkey == null) {
                        $embedObj->$EOkey = null;
                    } else {
                        $embedObj->$EOkey = new UTCDateTime(new DateTime(SyncHelper::toString($obj->$EOkey)));
                    }
                } else {
                    $embedObj->$EOkey = $obj->$EOkey;
                }
            }
        }

        // else if($is_EM){//To be implemented}
        // else if($is_HM){//To be implemented}
        // else if($is_HO){//To be implemented}

        // Get counter for embeds many with level > 1
        $counter = SyncHelper::getCounterForRelationships($method, $is_EO, $is_EM, $i);
        // Check for another Level of Relationship
        $embedObj->processAllRelationships($request, $event, $method.'-', $counter, $options);

        if ($is_EO) {
            $this->$method = $embedObj->attributes;
        } else {
            $tempEM = $this->tempEM;
            if ($tempEM === null) {
                $tempEM = [];
            }
            $tempEM[] = $embedObj->attributes;
            $this->tempEM = $tempEM;
        }
    }

    /**
     * @param  string  $modelTarget
     * @param  object|null  $obj
     * @param  string  $methodOnTarget
     * @param  string  $modelOnTarget
     * @param  bool  $is_EO_target
     * @param  bool  $is_EM_target
     * @param  Request|null  $request
     * @param  string|null  $event
     * @param  array<string, mixed>  $options
     * @return void
     *
     * @throws MongoAutoSyncException
     */
    private function processEmbedOnTargetCollection($modelTarget, $obj, $methodOnTarget, $modelOnTarget, $is_EO_target, $is_EM_target, $request = null, $event = null, array $options = [])
    {
        if (! $this->targetSyncEnabled() || config('laravel-mongo-auto-sync.use_background_sync')) {
            return;
        }

        // nothing to sync for an empty EmbedsOne (null, or the all-null mini model of a missing relation)
        if (! $obj instanceof stdClass || (property_exists($obj, 'ref_id') && $obj->ref_id === null)) {
            return;
        }

        $modelToBeSync = $this->getModelTobeSync($modelTarget, $obj);
        if (! is_null($modelToBeSync)) {
            /** @var MDModel $modelToBeSync */
            /** @var MDModel $miniModel */
            $miniModel = $this->getEmbedModel($modelOnTarget);
            $modelToBeSync->updateRelationWithSync($miniModel, $methodOnTarget, $is_EO_target, $is_EM_target);
            // TODO: sync targets on level > 1 is not implemented (the previous call built the request key
            // "<method><method><method>-" and threw InvalidRequestException on every target sync).
        }
    }
}
