<?php

namespace OfflineAgency\MongoAutoSync\Console\Analyse;

use Illuminate\Support\Arr;
use MongoDB\BSON\ObjectId;
use OfflineAgency\MongoAutoSync\Helpers\IdBatch;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Reads the targets of mongo-sync:analyse: the targets referenced by a page of sources are read with one query
 * per chunk of ids instead of one query per reference, and each reference is then answered as the per-reference
 * read `_id $in idVariants(ref)` + first() would answer it.
 *
 * A chunk is bounded by CHUNK_IDS references (each one is sent in both stored forms, so the $in list holds up to
 * twice as many values) and by CHUNK_BYTES of id values. Only the _id and the back references of a target are
 * read, and only a summary of each target is kept (whether it embeds each source of the page, and its first back
 * reference).
 *
 * The per-reference read is kept, for every reference of the relation, when the compiled target query is not a
 * plain filter (IdBatch::fallbackReason(): a global scope with limit, skip, sort, collation, projection, let or other
 * find options, an $expr / $where / $text / $near filter, an aggregation, after-query callbacks, or a read path that
 * may reshape what get() returns: a custom Eloquent or query builder, or the model's own newCollection()); and, for one
 * reference, when
 * the batch found ObjectId/string twins for it (the per-reference first() chooses one), or found nothing while
 * its chunk returned an _id the batch cannot index (for example a Decimal128 that equals an integer reference).
 *
 * @internal
 */
final class TargetReader
{
    /** References per batched query; the $in list holds at most twice as many values. */
    public const CHUNK_IDS = IdBatch::CHUNK_IDS;

    /** Estimated BSON size of the id values of a batched query. */
    public const CHUNK_BYTES = IdBatch::CHUNK_BYTES;

    /** Why every reference is read on its own, or null when the targets are read in batches. */
    public readonly ?string $fallbackReason;

    /** @var array<string, list<array{sources: array<string, list<array<array-key, mixed>>>, first: int|string|null, key: string}>> targets by the key of their stored _id, with the copies of the sources of the page */
    private array $targets = [];

    /** @var array<string, int> the chunk of each prefetched reference, by SyncHelper::idKey() */
    private array $chunkOf = [];

    /** @var array<int, true> chunks that returned an _id the batch cannot index */
    private array $unindexedChunks = [];

    /**
     * @param  class-string<MDModel>  $modelTarget
     */
    public function __construct(private readonly string $modelTarget, private readonly string $methodOnTarget)
    {
        $this->fallbackReason = IdBatch::fallbackReason($modelTarget::query());
    }

    /**
     * Read the targets of $refIds, replacing the previous page. $sourceKeys are the stored keys of the sources
     * that lookup() will be asked about.
     *
     * @param  list<int|string>  $refIds
     * @param  list<int|string>  $sourceKeys
     */
    public function prefetch(array $refIds, array $sourceKeys): void
    {
        $this->targets = [];
        $this->chunkOf = [];
        $this->unindexedChunks = [];
        if ($this->fallbackReason !== null) {
            return;
        }

        $sources = array_fill_keys(array_map(SyncHelper::idKey(...), $sourceKeys), true);
        foreach (IdBatch::chunks(SyncHelper::uniqueIds($refIds)) as $chunk => $ids) {
            foreach ($ids as $id) {
                $this->chunkOf[SyncHelper::idKey($id)] = $chunk;
            }
            $query = SyncHelper::whereIdIn($this->modelTarget::query()->setEagerLoads([]), $ids)->select(['_id', $this->methodOnTarget]);
            foreach ($query->get() as $target) {
                $attributes = $target->getAttributes();
                $key = self::storedIdKey($attributes[$target->getKeyName()] ?? null);
                if ($key === null) {
                    $this->unindexedChunks[$chunk] = true;

                    continue;
                }
                $value = Arr::get($attributes, $this->methodOnTarget);
                $backReferences = SyncHelper::refIds($value);
                $this->targets[$key][] = [
                    'sources' => array_intersect_key(self::copiesBySource($value), $sources),
                    'first' => $backReferences[0] ?? null,
                    'key' => $key,
                ];
            }
        }
    }

    /**
     * The target of $refId as seen from the source $sourceKey: null when it does not exist, otherwise whether it
     * embeds the source back, its first back reference (null when it embeds none) and the identity of the
     * document (the type and value of its stored _id; two references naming one document share it).
     *
     * @return array{0: bool, 1: int|string|null, 2: string}|null
     */
    public function lookup(int|string $refId, int|string $sourceKey): ?array
    {
        $target = $this->lookupWithCopies($refId, $sourceKey);

        return $target === null ? null : [$target[0], $target[1], $target[2]];
    }

    /**
     * lookup() with the copies of the source the target holds, as read (mongo-sync:analyse --deep).
     *
     * @return array{0: bool, 1: int|string|null, 2: string, 3: list<array<array-key, mixed>>}|null
     */
    public function lookupWithCopies(int|string $refId, int|string $sourceKey): ?array
    {
        $matches = [];
        foreach (SyncHelper::idVariants($refId) as $variant) {
            array_push($matches, ...($this->targets[self::storedIdKey($variant) ?? ''] ?? []));
        }
        if (count($matches) === 1) {
            $copies = $matches[0]['sources'][SyncHelper::idKey($sourceKey)] ?? null;

            return [$copies !== null, $matches[0]['first'], $matches[0]['key'], $copies ?? []];
        }
        $chunk = $this->chunkOf[SyncHelper::idKey($refId)] ?? null;
        if ($matches === [] && $chunk !== null && ! isset($this->unindexedChunks[$chunk])) {
            return null;
        }

        // twins, a reference outside the prefetched page, an unindexed _id in its chunk, or a scoped target query
        return $this->readOne($refId, $sourceKey);
    }

    /**
     * The per-reference read.
     *
     * @return array{0: bool, 1: int|string|null, 2: string, 3: list<array<array-key, mixed>>}|null
     */
    private function readOne(int|string $refId, int|string $sourceKey): ?array
    {
        $target = SyncHelper::whereIdIn($this->modelTarget::query(), [$refId])->first();
        if (! $target instanceof MDModel) {
            return null;
        }
        $attributes = $target->getAttributes();
        $value = Arr::get($attributes, $this->methodOnTarget);
        $backReferences = SyncHelper::refIds($value);
        // a projection of the scope may leave out the _id: the reference then stands for the document
        $key = self::storedIdKey($attributes[$target->getKeyName()] ?? null) ?? 'ref:'.SyncHelper::idKey($refId);

        // compared with the type of the key: the integer 123 and the string "123" are two sources
        $copies = self::copiesBySource($value)[SyncHelper::idKey($sourceKey)] ?? null;

        return [$copies !== null, $backReferences[0] ?? null, $key, $copies ?? []];
    }

    /**
     * The copies an embedded value holds (an EmbedsOne document or an EmbedsMany list, as stored arrays), by SyncHelper::idKey() of
     * their ref_id (an ObjectId as its hexadecimal string, an integer as an integer).
     *
     * @return array<string, list<array<array-key, mixed>>>
     */
    public static function copiesBySource(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }
        $items = array_key_exists('ref_id', $value) ? [$value] : $value;
        $copies = [];
        foreach ($items as $item) {
            $refId = is_array($item) ? SyncHelper::refIds([$item]) : [];
            if (is_array($item) && $refId !== []) {
                $copies[SyncHelper::idKey($refId[0])][] = $item;
            }
        }

        return $copies;
    }

    /**
     * The key under which an _id matches an `_id $in` value: ObjectIds and strings by type and value, numbers by
     * value (an integral double equals the integer). Null for other BSON types.
     */
    private static function storedIdKey(mixed $id): ?string
    {
        return match (true) {
            $id instanceof ObjectId => 'oid:'.$id,
            is_string($id) => 'str:'.$id,
            is_int($id) => 'num:'.$id,
            is_float($id) && is_finite($id) && floor($id) === $id && abs($id) < 2 ** 53 => 'num:'.(int) $id,
            default => null,
        };
    }
}
