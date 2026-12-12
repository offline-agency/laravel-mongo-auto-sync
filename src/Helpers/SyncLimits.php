<?php

namespace OfflineAgency\MongoAutoSync\Helpers;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use LogicException;
use MongoDB\BSON\Document;
use MongoDB\BSON\ObjectId;
use MongoDB\Laravel\Connection as MongoConnection;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;
use OfflineAgency\MongoAutoSync\Exceptions\SyncLimitExceededException;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * The opt-in growth limits of the `limits` configuration, checked before the first write they guard:
 *
 * - max_relationship_items: documents in one relationship payload of storeWithSync() / updateWithSync() (every
 *   relationship type, nested embedded payloads included; duplicates count);
 * - max_targets_per_write: distinct target documents that receive the copy of the source in one write of one
 *   relationship (removals are not limited: they only shrink the targets);
 * - max_embedded_copies: copies in the EmbedsMany list of a target once the copy of the source is written;
 * - max_target_document_bytes: estimated BSON size of a target once the copy of the source is written (MongoDB rejects
 *   documents over 16 MiB = 16777216 bytes: a value below it keeps a margin).
 *
 * null (the default) means unlimited and reads nothing. The two target checks read the targets (one aggregate per
 * chunk of ids) only when they are configured. They are a preflight, not a lock: a concurrent writer can still grow a
 * target between the check and the write.
 *
 * @internal
 */
final class SyncLimits
{
    public const LIMITS = ['max_relationship_items', 'max_targets_per_write', 'max_embedded_copies', 'max_target_document_bytes'];

    /**
     * The configured value of a limit: a positive integer, or null (unlimited).
     *
     * @throws InvalidConfigurationException
     */
    public static function limit(string $name): ?int
    {
        $value = config('laravel-mongo-auto-sync.limits.'.$name);
        if ($value === null) {
            return null;
        }
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }
        if (! is_int($value) || $value < 1) {
            throw new InvalidConfigurationException(sprintf("Invalid 'limits.%s' configuration: expected a positive integer or null.", $name));
        }

        return $value;
    }

    /**
     * @throws InvalidConfigurationException
     * @throws SyncLimitExceededException
     */
    public static function assertRelationshipItems(string $key, int $count): void
    {
        $max = self::limit('max_relationship_items');
        if ($max !== null && $count > $max) {
            throw new SyncLimitExceededException('max_relationship_items', $max, $count, sprintf(
                "Sync limit 'max_relationship_items' exceeded: relationship '%s' holds %d documents (limit %d). Nothing was written.",
                $key,
                $count,
                $max,
            ));
        }
    }

    /**
     * @throws InvalidConfigurationException
     * @throws SyncLimitExceededException
     */
    public static function assertTargetsPerWrite(string $sourceClass, string $method, int $count): void
    {
        $max = self::limit('max_targets_per_write');
        if ($max !== null && $count > $max) {
            throw new SyncLimitExceededException('max_targets_per_write', $max, $count, sprintf(
                "Sync limit 'max_targets_per_write' exceeded: relationship '%s' of %s would write its copy on %d target documents (limit %d). Nothing was written.",
                $method,
                $sourceClass,
                $count,
                $max,
            ));
        }
    }

    /**
     * Check that the targets $ids still fit the copy and size limits once $mini (the attributes of the mini model of
     * the source $sourceId; null for a source not stored yet) is written in $methodOnTarget. A target that does not
     * exist is not checked. Reads nothing when neither limit is configured.
     *
     * @param  iterable<mixed>  $ids
     * @param  array<string, mixed>  $mini
     *
     * @throws InvalidConfigurationException
     * @throws SyncLimitExceededException
     */
    public static function assertTargetsFit(MDModel $targetModel, iterable $ids, string $methodOnTarget, array $mini, mixed $sourceId, bool $isEM): void
    {
        $maxCopies = $isEM ? self::limit('max_embedded_copies') : null;
        $maxBytes = self::limit('max_target_document_bytes');
        $ids = SyncHelper::uniqueIds(array_values(array_filter(is_array($ids) ? $ids : iterator_to_array($ids, false), fn ($id) => (is_string($id) && $id !== '') || is_int($id) || $id instanceof ObjectId)));
        if (($maxCopies === null && $maxBytes === null) || $ids === []) {
            return;
        }
        $connection = $targetModel->getConnection();
        $connection = $connection instanceof MongoConnection ? $connection : throw new LogicException('Target sync requires a MongoDB connection.');

        // the copy as the target will hold it: a source not stored yet gets an ObjectId-sized ref_id
        $copy = $mini;
        if (($copy['ref_id'] ?? null) === null) {
            $copy['ref_id'] = new ObjectId;
        }
        $copyBytes = strlen((string) Document::fromPHP($copy));
        // the array element header (type, index, NUL), a new updated_at and a list created from null: over-estimated
        $slack = 64 + strlen($methodOnTarget);

        $field = '$'.$methodOnTarget;
        $own = SyncHelper::idVariants($sourceId);
        $list = ['$cond' => [['$isArray' => $field], $field, []]];
        $isOwn = ['$in' => ['$$copy.ref_id', $own]];
        $project = [
            'size' => ['$bsonSize' => '$$ROOT'],
            'others' => ['$size' => ['$filter' => ['input' => $list, 'as' => 'copy', 'cond' => ['$not' => [$isOwn]]]]],
            // the bytes the write replaces: the copies of the source (EmbedsMany) or the whole value (EmbedsOne)
            'replaced' => $isEM
                ? ['$sum' => ['$map' => ['input' => ['$filter' => ['input' => $list, 'as' => 'copy', 'cond' => $isOwn]], 'as' => 'copy', 'in' => ['$bsonSize' => '$$copy']]]]
                : ['$cond' => [['$eq' => [['$type' => $field], 'object']], ['$bsonSize' => $field], 0]],
        ];
        $collection = $connection->getCollection($targetModel->getTable());
        $session = $connection->getSession();
        $options = ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']] + ($session === null ? [] : ['session' => $session]);

        foreach (IdBatch::chunks($ids) as $chunk) {
            $cursor = $collection->aggregate([
                ['$match' => ['_id' => ['$in' => SyncHelper::idVariantsOf($chunk)]]],
                ['$project' => $project],
            ], $options);
            foreach ($cursor as $row) {
                $row = is_array($row) ? $row : [];
                $copies = self::int($row['others'] ?? 0) + 1;
                if ($maxCopies !== null && $copies > $maxCopies) {
                    throw new SyncLimitExceededException('max_embedded_copies', $maxCopies, $copies, sprintf(
                        "Sync limit 'max_embedded_copies' exceeded: '%s' of a %s document would hold %d copies (limit %d). Nothing was written.",
                        $methodOnTarget,
                        $targetModel::class,
                        $copies,
                        $maxCopies,
                    ));
                }
                $bytes = self::int($row['size'] ?? 0) - self::int($row['replaced'] ?? 0) + $copyBytes + $slack;
                if ($maxBytes !== null && $bytes > $maxBytes) {
                    throw new SyncLimitExceededException('max_target_document_bytes', $maxBytes, $bytes, sprintf(
                        "Sync limit 'max_target_document_bytes' exceeded: a %s document would grow to an estimated %d bytes with the copy in '%s' (limit %d). Nothing was written.",
                        $targetModel::class,
                        $bytes,
                        $methodOnTarget,
                        $maxBytes,
                    ));
                }
            }
        }
    }

    /**
     * The limits of a SyncTargetJob, checked before its first write: the targets that receive the copy, then whether
     * they fit it (the mini model is built from the stored source as the job builds it).
     *
     * @param  class-string<MDModel>  $sourceClass
     * @param  array<string, mixed>  $relation
     * @param  array<string, mixed>  $requestData
     * @param  array<string, mixed>  $targetAdditionalData
     * @param  list<int|string>  $upsertIds
     *
     * @throws InvalidConfigurationException
     * @throws SyncLimitExceededException
     */
    public static function assertJobWithinLimits(string $sourceClass, int|string $sourceId, string $method, array $relation, array $requestData, array $targetAdditionalData, ?MDModel $source, MDModel $targetModel, array $upsertIds): void
    {
        if ($source === null || $upsertIds === []) {
            return;
        }
        self::assertTargetsPerWrite($sourceClass, $method, count($upsertIds));
        $isEM = SyncHelper::is_EM(Arr::get($relation, 'typeOnTarget', 'EmbedsMany'));
        if (($isEM ? self::limit('max_embedded_copies') : null) === null && self::limit('max_target_document_bytes') === null) {
            return;
        }

        $mini = clone $source;
        $request = new Request;
        $request->merge($requestData);
        $mini->setRequest($request, []);
        $mini->setTargetAdditionalData($targetAdditionalData);
        $mini->setMiniModels();
        $attributes = $mini->getEmbedModel(SyncHelper::toString($relation['modelOnTarget'] ?? null))->getAttributes();

        self::assertTargetsFit($targetModel, $upsertIds, SyncHelper::toString($relation['methodOnTarget'] ?? null), $attributes, $sourceId, $isEM);
    }

    private static function int(mixed $value): int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : 0);
    }
}
