<?php

namespace OfflineAgency\MongoAutoSync\Eloquent;

use Illuminate\Contracts\Database\Query\Expression;
use MongoDB\Laravel\Eloquent\Builder as MongoDbEloquentBuilder;
use OfflineAgency\MongoAutoSync\Exceptions\ConstrainedWriteMissedException;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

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
        $deleted = parent::delete();
        if ($this->requiresMatch && $deleted === 0) {
            throw new ConstrainedWriteMissedException('The constrained delete matched no document.');
        }

        return $deleted;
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
