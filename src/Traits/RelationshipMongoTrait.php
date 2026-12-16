<?php

namespace OfflineAgency\MongoAutoSync\Traits;

use DateTime;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Driver\Exception\BulkWriteException;
use OfflineAgency\MongoAutoSync\Context\SyncContext;
use OfflineAgency\MongoAutoSync\Exceptions\ConstrainedWriteMissedException;
use OfflineAgency\MongoAutoSync\Exceptions\MongoAutoSyncException;
use OfflineAgency\MongoAutoSync\Exceptions\ReferencedConflictException;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Helpers\SyncLimits;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;
use OfflineAgency\MongoAutoSync\Nested\NestedTargetPath;
use OfflineAgency\MongoAutoSync\Nested\NestedTargets;
use OfflineAgency\MongoAutoSync\Nested\NestedTargetSyncJob;
use OfflineAgency\MongoAutoSync\Relationships\ReferencedWritePlan;
use OfflineAgency\MongoAutoSync\Relationships\ReferencedWritePlanner;
use OfflineAgency\MongoAutoSync\Relationships\SyncStamp;
use OfflineAgency\MongoAutoSync\Relationships\TargetWriter;
use stdClass;

trait RelationshipMongoTrait
{
    /**
     * Write the relationships of the request, in three steps: the embedded relationships are built in memory and
     * the document is saved once (with the items the caller filled), then the copies on the targets of the
     * embedded relationships are written (synchronous path), then the referenced children. A saving / updating /
     * creating listener that cancels the save stops here: nothing was written, no target and no child is touched
     * (storeWithSync() / updateWithSync() then restore the instance, see MainMongoTrait::runSyncOperation()).
     *
     * @param  array<string, mixed>  $options
     * @return void
     *
     * @throws MongoAutoSyncException
     */
    public function processAllRelationships(Request $request, string $event, string $parent, string $counter, array $options)
    {
        $this->setMiniModels(); // relationships the request omits are refreshed from the stored references

        $targetWrites = [];
        $referenced = [];
        $embedded = false;
        foreach ($this->getMongoRelation() as $method => $relation) {
            // Get Relation Save Mode
            $type = SyncHelper::toString($relation['type']);
            $model = SyncHelper::toString($relation['model']);
            $hasTarget = SyncHelper::hasTarget($relation);

            $is_EO = SyncHelper::is_EO($type);
            $is_EM = SyncHelper::is_EM($type);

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

            if (! is_null($value) && ! ($value == '') && ! ($value == '[]')) {
                SyncHelper::assertSafeRefIds($key, $value, SyncHelper::idKeysFor($type));
                $objs = SyncHelper::payloadDocuments($key, $value);
            } else {
                $objs = SyncHelper::getArrayWithEmptyObj($model, $is_EO, $is_EM);
            }

            if ($is_EO || $is_EM) {// EmbedsOne Create - EmbedsMany Create
                $embedded = true;
                if ($hasTarget) {
                    // the stored references: the copies to clean are on the targets the document points at now,
                    // not on those of an in-memory value (a cancelled attempt, an unsaved change)
                    $write = $this->planTargetWrites($method, $relation, $objs, $hasKey ? SyncHelper::refIds($this->getRawOriginal($method)) : []);
                    // none with background sync or target sync disabled
                    if ($write['targetModel'] !== null) {
                        $targetWrites[] = [$write['targetModel'], $write];
                    }
                }
                if ($hasKey) {
                    $this->buildEmbeddedRelationship($request, $objs, $type, $model, $method, $event, $is_EO, $is_EM, $options);
                }
            } elseif (SyncHelper::is_HM($type) || SyncHelper::is_HO($type)) {
                // children left out are deleted only when the request carries the relationship
                $referenced[] = [$method, $relation, $objs, $hasKey];
            }
        }

        // the copy and size limits of the targets (opt-in), before the first write of the document
        foreach ($targetWrites as [, $write]) {
            if ($write['targetModel'] !== null && $write['upserts'] !== []) {
                SyncLimits::assertTargetsFit($write['targetModel'], $write['upserts'], $write['methodOnTarget'], $this->getEmbedModel($write['modelOnTarget'])->getAttributes(), $this->exists ? SyncHelper::storedKey($this) : null, $write['isEM']);
            }
        }

        // one save of the document (an embedded document with relationships is saved as before)
        if ($parent === '' || $embedded) {
            if ($this->save() === false) {
                $this->syncCancelled = true;

                return;
            }
        }

        if ($targetWrites !== []) {
            $this->setMiniModels(); // the mini models of the saved document (a new document has its key now)
            // the revision this save wrote, read once for every relation (the stamp of the copies)
            $stamp = $this->savedSyncStamp();
            foreach ($targetWrites as [$targetModel, $write]) {
                $this->writeTargets($targetModel, $write, $stamp);
            }
        }

        foreach ($referenced as [$method, $relation, $objs, $applyDeletes]) {
            $this->processReferencedRelationship(ReferencedWritePlanner::plan($this, $method, $relation, $objs, $applyDeletes), $applyDeletes);
        }
    }

    /**
     * Build the stored value of an embedded relationship from the documents of the request (in memory).
     *
     * @param  list<object|null>  $objs
     * @param  array<string, mixed>  $options
     *
     * @throws MongoAutoSyncException
     */
    private function buildEmbeddedRelationship(Request $request, array $objs, string $type, string $model, string $method, string $event, bool $is_EO, bool $is_EM, array $options): void
    {
        if ($objs === []) {
            $this->$method = [];

            return;
        }
        if ($is_EM) {
            $this->tempEM = [];
        }
        foreach ($objs as $i => $obj) {
            $this->processEmbedOnCurrentCollection($request, $obj, $type, $model, $method, $event, $is_EO, $is_EM, $i, $options);
        }
        if ($is_EM) {
            $this->$method = $this->tempEM;
        }
    }

    /**
     * Plan, before anything is written, the target writes of an embedded relationship on the synchronous path: the
     * references of its documents (upsert) and the stored references it leaves (cleanup). The payload and the
     * target scope are validated here; the targets themselves are looked up once the document is saved
     * (writeTargets()), so a target scope that depends on the stored source sees its new state.
     *
     * @param  array<string, mixed>  $relation
     * @param  list<object|null>  $objs
     * @param  list<int|string>  $stored  the references stored before the write
     * @return array{method: string, relation: array<string, mixed>, methodOnTarget: string, modelOnTarget: string, isEO: bool, isEM: bool, targetModel: MDModel|null, upserts: list<mixed>, removals: list<int|string>, nestedPaths: list<NestedTargetPath>, nestedRemovals: list<int|string>}
     *
     * @throws MongoAutoSyncException
     */
    private function planTargetWrites(string $method, array $relation, array $objs, array $stored): array
    {
        $typeOnTarget = Arr::get($relation, 'typeOnTarget', 'EmbedsMany');
        $write = [
            'method' => $method,
            'relation' => $relation,
            'methodOnTarget' => SyncHelper::toString($relation['methodOnTarget']),
            'modelOnTarget' => SyncHelper::toString($relation['modelOnTarget']),
            'isEO' => SyncHelper::is_EO($typeOnTarget),
            'isEM' => SyncHelper::is_EM($typeOnTarget),
            'targetModel' => null,
            'upserts' => [],
            'removals' => [],
            'nestedPaths' => [],
            'nestedRemovals' => [],
        ];
        if (! $this->targetSyncEnabled() || config('laravel-mongo-auto-sync.use_background_sync')) {
            return $write; // background sync: the observer dispatches SyncTargetJob after the save
        }

        foreach ($objs as $obj) {
            // nothing to sync for an empty EmbedsOne (null, or the all-null mini model of a missing relation)
            if (! $obj instanceof stdClass || (property_exists($obj, 'ref_id') && $obj->ref_id === null)) {
                continue;
            }
            $this->checkPropertyExistence($obj, 'ref_id');
            $write['upserts'][] = $obj->ref_id;
        }
        $targetModel = SyncContext::targetModel(static::class, SyncContext::connectionName($this), SyncHelper::toString($relation['modelTarget']));
        TargetWriter::assertScopeCanFilter($targetModel);
        $write['targetModel'] = $targetModel;
        // the synchronous path cleans EmbedsOne targets only with the clean_embeds_one_targets option (3.x: never)
        $write['removals'] = $write['isEM'] || ($write['isEO'] && self::cleansEmbedsOneTargets()) ? SyncHelper::diffIds($stored, SyncHelper::refIds($objs)) : [];
        // declared nested targets (experimental): validated, and their fan-out checked, before anything is written
        $write['nestedPaths'] = NestedTargets::paths(static::class, $method, $relation);
        if ($write['nestedPaths'] !== []) {
            $write['nestedRemovals'] = SyncHelper::diffIds($stored, SyncHelper::refIds($objs));
            NestedTargets::assertBudget(static::class, $method, $write['nestedPaths'], [...SyncHelper::uniqueIds(array_filter($write['upserts'], fn ($id) => is_int($id) || is_string($id))), ...$write['nestedRemovals']]);
        }

        return $write;
    }

    /**
     * Write the copies planned by planTargetWrites(), once the document is saved: the targets are looked up now,
     * through their scopes, then cleaned and upserted, stamped with the revision this instance saved ($stamp, see
     * savedSyncStamp()). Without a stamp (another write of the source came between the save and now), the copies of
     * the stored state are written instead, as the background job writes them.
     *
     * @param  array{method: string, relation: array<string, mixed>, methodOnTarget: string, modelOnTarget: string, isEO: bool, isEM: bool, targetModel: MDModel|null, upserts: list<mixed>, removals: list<int|string>, nestedPaths: list<NestedTargetPath>, nestedRemovals: list<int|string>}  $write
     *
     * @throws MongoAutoSyncException
     */
    private function writeTargets(MDModel $targetModel, array $write, ?SyncStamp $stamp): void
    {
        if ($stamp === null) {
            $upserts = array_values(array_filter($write['upserts'], fn (mixed $id) => is_int($id) || is_string($id)));
            SyncTargetJob::syncStoredSource(static::class, SyncHelper::storedKey($this), SyncStamp::epochOf($this->getAttributes()[MDModel::SYNC_EPOCH] ?? null), $write['method'], $write['relation'], $upserts, $write['removals'], [], $this->getTargetAdditionalData(), SyncContext::connectionName($this), self::cleansEmbedsOneTargets());
            if ($write['nestedPaths'] !== []) {
                // declared nested targets, from the stored state too
                (new NestedTargetSyncJob(static::class, SyncHelper::storedKey($this), $write['method'], SyncHelper::uniqueIds($upserts), $write['nestedRemovals'], SyncContext::capture($this)))->handle();
            }

            return;
        }
        TargetWriter::remove($targetModel, TargetWriter::find($targetModel, $write['removals']), $write['methodOnTarget'], $this->getId(), $write['isEO'], $write['isEM'], new SyncStamp($stamp->revision, $stamp->epoch, SyncStamp::REMOVED));
        $upserts = TargetWriter::find($targetModel, $write['upserts']);
        if ($upserts !== []) {
            TargetWriter::upsert($targetModel, $upserts, $write['methodOnTarget'], $this->getEmbedModel($write['modelOnTarget'])->getAttributes(), $write['isEM'], $stamp);
        }
        if ($write['nestedPaths'] !== []) {
            NestedTargets::remove($targetModel, TargetWriter::find($targetModel, $write['nestedRemovals']), $write['nestedPaths'], $this->getId());
            NestedTargets::refresh($targetModel, $upserts, $write['nestedPaths'], $this->getId(), $this->getEmbedModel($write['modelOnTarget'])->getAttributes());
        }
    }

    /**
     * Upsert the mini model of a source on this target with one atomic update: concurrent jobs writing other
     * sources on the same target cannot overwrite each other, and the same source is never duplicated. The update
     * filters by the stored _id of this document and the conditions of the target model's global scopes (see
     * TargetWriter), and joins the connection's transaction.
     *
     * @param  object  $mini_model
     * @param  bool  $is_EO_target
     * @param  bool  $is_EM_target
     * @return void
     *
     * @throws MongoAutoSyncException
     */
    public function updateRelationWithSync($mini_model, string $method_on_target, $is_EO_target, $is_EM_target)
    {
        /** @var MDModel $mini_model */
        TargetWriter::upsert($this, [$this], $method_on_target, $mini_model->getAttributes(), (bool) $is_EM_target);

        $this->reloadEmbedded($method_on_target);
    }

    /**
     * Refresh the in-memory value of $method after an atomic update.
     */
    private function reloadEmbedded(string $method): void
    {
        // the document stored with this key, with its type
        $key = SyncHelper::exactKey($this);
        $fresh = $key === null ? null : SyncHelper::whereExactKeys($this->newQueryWithoutScopes(), [$key])->first();
        if (! $fresh instanceof MDModel) {
            return;
        }

        $this->setRawAttributes(array_merge($this->getAttributes(), [$method => $fresh->getAttributes()[$method] ?? null]), true);
        $this->unsetRelation($method);
    }

    /**
     * Remove the mini model of the source $ref_id from this target (atomic update, see updateRelationWithSync()).
     *
     * @return void
     *
     * @throws MongoAutoSyncException
     */
    public function removeRelationWithSync(string $method_on_target, mixed $ref_id, bool $is_EO_target, bool $is_EM_target)
    {
        if (SyncHelper::idVariants($ref_id) === [] || (! $is_EM_target && ! $is_EO_target)) {
            return;
        }

        TargetWriter::remove($this, [$this], $method_on_target, $ref_id, $is_EO_target, $is_EM_target);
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
            $relation = ['modelTarget' => $modelTarget, 'methodOnTarget' => $methodOnTarget, 'modelOnTarget' => $modelOnTarget, 'typeOnTarget' => $is_EO_target ? 'EmbedsOne' : ($is_EM_target ? 'EmbedsMany' : '')];
            $write = $this->planTargetWrites($method, $relation, [$obj], []);
            if ($write['targetModel'] !== null) {
                $this->writeTargets($write['targetModel'], $write, $this->savedSyncStamp());
            }
        }
    }

    /**
     * Remove the copies of this document from the targets of an embedded relationship (synchronous path): the
     * targets of the stored references, read from the stored state of the model (getRawOriginal()), not from an
     * unsaved in-memory value.
     *
     * @return void
     *
     * @throws MongoAutoSyncException
     */
    public function deleteTargetObj(string $method, string $modelTarget, string $methodOnTarget, bool $is_EO, bool $is_EO_target, bool $is_EM_target)
    {
        if (! $this->targetSyncEnabled() || config('laravel-mongo-auto-sync.use_background_sync')) {
            return;
        }

        $targetIds = SyncHelper::refIds($this->getRawOriginal($method));

        if (! empty($targetIds)) {
            $this->batchHandleSubTarget($targetIds, $modelTarget, $methodOnTarget, $is_EO_target, $is_EM_target);
        }
    }

    /**
     * The declared nested target paths of the embedded relationships with a target whose copies a synchronous
     * destroyWithSync() removes, validated and checked against the fan-out budget (stored references) before
     * anything is deleted.
     *
     * @param  array<string, array<string, mixed>>  $relations
     * @return array<string, list<NestedTargetPath>>
     *
     * @throws MongoAutoSyncException
     */
    private function planNestedTargetRemovals(array $relations): array
    {
        if (! $this->targetSyncEnabled() || config('laravel-mongo-auto-sync.use_background_sync')) {
            return [];
        }
        $nested = [];
        foreach ($relations as $method => $relation) {
            if (SyncHelper::hasTarget($relation) && (SyncHelper::is_EO($relation['type']) || SyncHelper::is_EM($relation['type']))) {
                $nested[$method] = NestedTargets::paths(static::class, $method, $relation);
                NestedTargets::assertBudget(static::class, $method, $nested[$method], SyncHelper::refIds($this->getRawOriginal($method)));
            }
        }

        return $nested;
    }

    /**
     * Remove the nested copies of this document from the targets it references (synchronous destroyWithSync()).
     *
     * @param  array<string, mixed>  $relation
     * @param  list<NestedTargetPath>  $paths
     *
     * @throws MongoAutoSyncException
     */
    private function deleteNestedTargetCopies(string $method, array $relation, array $paths): void
    {
        $targetIds = SyncHelper::refIds($this->getRawOriginal($method));
        if ($paths === [] || $targetIds === []) {
            return;
        }
        $targetModel = SyncContext::targetModel(static::class, SyncContext::connectionName($this), SyncHelper::toString($relation['modelTarget']));
        NestedTargets::remove($targetModel, TargetWriter::find($targetModel, $targetIds), $paths, $this->getId());
    }

    /**
     * @param  array<int|string, mixed>  $targetIds
     * @return void
     *
     * @throws MongoAutoSyncException
     */
    public function batchHandleSubTarget(array $targetIds, string $modelTarget, string $methodOnTarget, bool $is_EO_target, bool $is_EM_target)
    {
        if (! $is_EM_target && ! ($is_EO_target && self::cleansEmbedsOneTargets())) {
            return; // EmbedsOne targets only with the clean_embeds_one_targets option (3.x: never)
        }

        $modelInstance = SyncContext::targetModel(static::class, SyncContext::connectionName($this), $modelTarget);
        // the targets as the store finds them (TargetWriter::find()), cleaned in one update
        TargetWriter::remove($modelInstance, TargetWriter::find($modelInstance, $targetIds), $methodOnTarget, $this->getId(), $is_EO_target, $is_EM_target);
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
                self::writeOwnedChild($plan->method, $owner, $owner, $child, self::destroyChild(...), skipWhenGone: true);
            }
            foreach ($plan->updates as $update) {
                $revision = $update['revision'];
                // a revision read by the client is part of the write's filter, as the ownership is
                $constraint = $revision === null ? $owner : (clone $owner)->whereIn(MDModel::SYNC_REVISION, $revision === 0 ? [null, 0] : [$revision]);
                self::writeOwnedChild($plan->method, $owner, $constraint, $update['child'], function (MDModel $child) use ($plan, $parentKey, $update) {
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
                $existing = $owner === null ? null : ReferencedWritePlanner::heldChild($owner, $create['id']);
                if ($existing === null) {
                    throw ReferencedConflictException::idInUse($plan->method);
                }
                self::writeOwnedChild($plan->method, $owner, $owner, $existing, function (MDModel $child) use ($create) {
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
            self::writeOwnedChild($method, $plan->owner, $plan->owner, $child, self::destroyChild(...), skipWhenGone: true);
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
     * Run $write on a referenced child only while it still belongs to the relation $owner. The conditions of
     * $constraint (the relation's conditions and filter options, and a revision) are part of the filter of the
     * write itself (withWriteConstraint()): a child that changed owner makes the write match nothing, which aborts
     * it before Eloquent's "after" events (updated, deleted) fire. The child is then skipped ($skipWhenGone,
     * deletes) or reported. The check before the write fails fast, covers a child whose write would change nothing
     * (and so would not run), and is the only check of the window of a relation with a limit / skip (a write
     * filter cannot hold it: run the call in a transaction to make it atomic).
     *
     * @param  EloquentBuilder<MDModel>  $owner
     * @param  EloquentBuilder<MDModel>  $constraint
     * @param  callable(MDModel): mixed  $write
     * @param  ReferencedConflictException|null  $conflict  thrown instead of the "changed owner" conflict
     *
     * @throws ReferencedConflictException
     */
    private static function writeOwnedChild(string $method, EloquentBuilder $owner, EloquentBuilder $constraint, MDModel $child, callable $write, bool $skipWhenGone, ?ReferencedConflictException $conflict = null): void
    {
        try {
            if (! ReferencedWritePlanner::holds($owner, $constraint, $child)) {
                throw new ConstrainedWriteMissedException('The child no longer belongs to the relation.');
            }
            $child->withWriteConstraint($constraint, $write);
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
}
