<?php

namespace OfflineAgency\MongoAutoSync\Eloquent;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use LogicException;
use MongoDB\Collection;
use MongoDB\DeleteResult;
use MongoDB\Laravel\Eloquent\Builder as MongoDbEloquentBuilder;
use MongoDB\Laravel\Query\Builder as MongoQueryBuilder;
use OfflineAgency\MongoAutoSync\Exceptions\ConstrainedWriteMissedException;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use ReflectionProperty;

/**
 * @template TModel of \Illuminate\Database\Eloquent\Model
 *
 * @extends MongoDbEloquentBuilder<TModel>
 */
class Builder extends MongoDbEloquentBuilder
{
    /**
     * Whether an update or delete through this query must match a document (see requireMatch()).
     */
    private bool $requiresMatch = false;

    /**
     * Whether an update through this query increments MDModel::SYNC_REVISION (see incrementRevision()).
     */
    private bool $incrementsRevision = false;

    /**
     * Query options that change which documents the filter of an update or delete matches (collation, let):
     * laravel-mongodb passes the options of a query to its reads only (see withFilterOptions()).
     *
     * @var array<string, mixed>
     */
    private array $filterOptions = [];

    /**
     * The options of $query that change which documents its filter matches.
     *
     * @param  EloquentBuilder<*>  $query
     * @return array<string, mixed>
     */
    public static function filterOptionsOf(EloquentBuilder $query): array
    {
        $base = $query->getQuery();

        return $base instanceof MongoQueryBuilder ? array_intersect_key($base->options, array_flip(['collation', 'let'])) : [];
    }

    /**
     * Run the updates and deletes of this query with $options (collation, let): used for the save query of a
     * constrained write, which carries the conditions of the relation that owns the model (see
     * MDModel::withWriteConstraint()) and so needs the options they are evaluated with.
     *
     * @param  array<string, mixed>  $options
     * @return $this
     */
    public function withFilterOptions(array $options): static
    {
        $this->filterOptions = $options;

        return $this;
    }

    /**
     * Make the updates and deletes of this query fail when they match no document: an update also increments the
     * document's revision (MDModel::SYNC_REVISION), so it always modifies the document it matches and a modified
     * count of 0 means that no document matched. Used for the save query of a constrained write (see
     * MDModel::withWriteConstraint()): Eloquent ignores the result of the query, so without this a write that
     * matched nothing would still fire its "after" events (updated, deleted, trashed).
     *
     * @return $this
     */
    public function requireMatch(): static
    {
        $this->requiresMatch = true;

        return $this->incrementRevision();
    }

    /**
     * Make an update through this query increment MDModel::SYNC_REVISION atomically, in the same update, and keep
     * the value of the model being saved in step: every package write of a document that has a revision changes it,
     * so a client that read revision N can make its own write conditional on N.
     *
     * @return $this
     */
    public function incrementRevision(): static
    {
        $this->incrementsRevision = true;

        return $this;
    }

    /**
     * {@inheritdoc}
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $options
     * @return int
     *
     * @throws ConstrainedWriteMissedException
     */
    public function update(array $values, array $options = [])
    {
        $options += $this->filterOptions;
        if (! $this->incrementsRevision) {
            return parent::update($values, $options);
        }

        // the revision is only ever incremented, never set from the model's attributes
        unset($values[MDModel::SYNC_REVISION]);
        $values['$inc'] = [MDModel::SYNC_REVISION => 1];
        $modified = parent::update($values, $options);
        if ($modified === 0) {
            if ($this->requiresMatch) {
                throw new ConstrainedWriteMissedException('The constrained update matched no document.');
            }

            return 0;
        }
        $revision = $this->model->getAttribute(MDModel::SYNC_REVISION);
        $this->model->setAttribute(MDModel::SYNC_REVISION, (is_int($revision) ? $revision : 0) + 1);

        return $modified;
    }

    /**
     * {@inheritdoc}
     *
     * @throws ConstrainedWriteMissedException
     */
    public function delete()
    {
        // a model with SoftDeletes deletes through its onDelete hook, an update() that carries the filter options;
        // only the delete query itself needs them passed by hand
        $deleted = $this->filterOptions === [] || $this->hasOnDelete() ? parent::delete() : $this->deleteWithFilterOptions();
        if ($this->requiresMatch && $deleted === 0) {
            throw new ConstrainedWriteMissedException('The constrained delete matched no document.');
        }

        return $deleted;
    }

    /**
     * {@inheritdoc}
     *
     * @return mixed
     */
    public function forceDelete()
    {
        // as Eloquent's forceDelete(): the underlying query, without the global scopes (SoftDeletes hides the
        // documents to force delete)
        return $this->filterOptions === [] ? parent::forceDelete() : $this->deleteWithFilterOptions($this->getQuery());
    }

    /**
     * Whether a delete through this query runs an onDelete hook (SoftDeletes) instead of deleting documents.
     */
    private function hasOnDelete(): bool
    {
        return (new ReflectionProperty(EloquentBuilder::class, 'onDelete'))->getValue($this) !== null;
    }

    /**
     * The delete of laravel-mongodb with the filter options: its query builder does not pass them to deleteMany().
     * As laravel-mongodb's delete: a limit of 1 deletes one document (deleteOne), other limits are not applied.
     * $base: the query to delete with (default: this query with its global scopes, as Eloquent's delete()).
     *
     * @throws InvalidConfigurationException
     */
    private function deleteWithFilterOptions(?QueryBuilder $base = null): int
    {
        // as Eloquent's delete(): the query with its global scopes
        $base ??= $this->toBase();
        [$filter, $options] = $base instanceof MongoQueryBuilder ? SyncHelper::compiledFind($base) : throw new LogicException('A delete with collation or let options needs a MongoDB query builder.');
        $options = array_intersect_key($options, array_flip(['session', 'maxTimeMS'])) + $this->filterOptions;
        $one = $base->limit === 1;
        $result = $base->raw(fn (Collection $collection) => $one ? $collection->deleteOne($filter, $options) : $collection->deleteMany($filter, $options));

        // as laravel-mongodb's delete: an unacknowledged write (w=0) reports 0
        return $result instanceof DeleteResult && $result->isAcknowledged() ? $result->getDeletedCount() : 0;
    }

    /**
     * {@inheritdoc}
     *
     * @param  string|Expression  $column
     * @param  float|int  $amount
     * @param  array<string, mixed>  $extra
     * @return int
     */
    public function increment($column, $amount = 1, array $extra = [])
    {
        // Intercept operations on embedded models and delegate logic
        // to the parent relation instance.
        if (method_exists($this->model, 'getParentRelation') && $relation = $this->model->getParentRelation()) {
            // Embedded documents can only be incremented by attribute name.
            if (! is_string($column)) {
                return 0;
            }

            /** @var mixed $value */
            $value = $this->model->{$column};

            // When doing increment and decrements, Eloquent will automatically
            // sync the original attributes. We need to change the attribute
            // temporary in order to trigger an update query.
            $this->model->{$column} = null;
            $this->model->syncOriginalAttribute($column);

            /** @var array<string, mixed> $updateData */
            $updateData = [$column => $value];

            // forceFill: the incremented value is not subject to mass assignment protection
            $this->model->forceFill($updateData);

            return (int) $this->model->save();
        }

        return parent::increment($column, $amount, $extra);
    }

    /**
     * {@inheritdoc}
     *
     * @param  string|Expression  $column
     * @param  float|int  $amount
     * @param  array<string, mixed>  $extra
     * @return int
     */
    public function decrement($column, $amount = 1, array $extra = [])
    {
        // Intercept operations on embedded models and delegate logic
        // to the parent relation instance.
        if (method_exists($this->model, 'getParentRelation') && $relation = $this->model->getParentRelation()) {
            // Embedded documents can only be decremented by attribute name.
            if (! is_string($column)) {
                return 0;
            }

            /** @var mixed $value */
            $value = $this->model->{$column};

            // When doing increment and decrements, Eloquent will automatically
            // sync the original attributes. We need to change the attribute
            // temporary in order to trigger an update query.
            $this->model->{$column} = null;
            $this->model->syncOriginalAttribute($column);

            /** @var array<string, mixed> $updateData */
            $updateData = [$column => $value];

            // forceFill: the incremented value is not subject to mass assignment protection
            $this->model->forceFill($updateData);

            return (int) $this->model->save();
        }

        return parent::decrement($column, $amount, $extra);
    }
}
