<?php

namespace OfflineAgency\MongoAutoSync\Relationships;

use MongoDB\BSON\ObjectId;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * The state of a source a target write comes from: the revision of the stored source (MDModel::SYNC_REVISION) the
 * write was computed from, its incarnation (MDModel::SYNC_EPOCH) and what the write does with the copy (present,
 * removed, source deleted). A stamped write is conditional: it is applied only when the target does not already hold
 * the result of a newer state of the same source, and it records the stamp in the target's MDModel::SYNC_REFS entry
 * of the source (see docs/4.x/concurrency.md for the rules).
 *
 * @internal
 */
final class SyncStamp
{
    public const PRESENT = 1;

    public const REMOVED = 0;

    public const DELETED = -1;

    public function __construct(
        public readonly int $revision,
        public readonly ?string $epoch,
        public readonly int $state = self::PRESENT,
    ) {}

    /**
     * The stamp of a stored source document (its attributes as read): a document written before 4.2 has no revision
     * (0, older than any revision) and no incarnation.
     *
     * @param  array<array-key, mixed>  $attributes
     */
    public static function of(array $attributes, int $state = self::PRESENT): self
    {
        return new self(self::revisionOf($attributes[MDModel::SYNC_REVISION] ?? null), self::epochOf($attributes[MDModel::SYNC_EPOCH] ?? null), $state);
    }

    public static function revisionOf(mixed $value): int
    {
        return is_int($value) ? $value : 0;
    }

    public static function epochOf(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * A new incarnation token: random, compared for equality only (it says nothing about time or order).
     */
    public static function newEpoch(): string
    {
        return bin2hex(random_bytes(8));
    }

    /**
     * The entry of $refs (a stored MDModel::SYNC_REFS list) for the copies of the source $refIds in $method.
     *
     * @param  list<int|string|ObjectId>  $refIds  SyncHelper::idVariants() of the source id
     * @return array<string, mixed>|null
     */
    public static function entryIn(mixed $refs, string $method, array $refIds): ?array
    {
        foreach (is_array($refs) ? $refs : [] as $entry) {
            if (! is_array($entry) || ($entry['m'] ?? null) !== $method) {
                continue;
            }
            $id = $entry['id'] ?? null;
            foreach ($refIds as $refId) {
                if ($refId instanceof ObjectId ? $id instanceof ObjectId && (string) $id === (string) $refId : $id === $refId) {
                    return SyncHelper::attributes($entry);
                }
            }
        }

        return null;
    }

    /**
     * Whether a write with this stamp may replace $entry (the stored entry of the source, null when the target holds
     * none: a copy written before 4.2 counts as older than any revision). A deletion is always applied. A write of an
     * incarnation the entry lists as deleted (the entry itself, or its list d of earlier deleted incarnations) never
     * is; a write of another incarnation always is (a document inserted again with the same _id). Within one
     * incarnation, a removed copy is replaced by a newer revision only (an upsert) or the same revision (a removal),
     * and a present copy by the same or a newer revision. TargetWriter::allowedExpression() is the same rule on the
     * server.
     *
     * @param  array<string, mixed>|null  $entry
     */
    public function allows(?array $entry): bool
    {
        if ($entry === null || $this->state === self::DELETED) {
            return true;
        }
        if (in_array($this->epoch, self::deadEpochs($entry), true)) {
            return false;
        }
        if (self::epochOf($entry['e'] ?? null) !== $this->epoch) {
            return true;
        }
        $revision = self::revisionOf($entry['r'] ?? null);

        return match ($entry['s'] ?? null) {
            self::DELETED => false,
            self::REMOVED => $this->state === self::PRESENT ? $revision < $this->revision : $revision <= $this->revision,
            default => $revision <= $this->revision,
        };
    }

    /**
     * The entry this stamp writes in place of $entry. A deletion keeps the incarnation of the copy it removes (the
     * one that wrote it), or takes its own when the target holds no entry. A write of another incarnation over the
     * entry of a deleted one keeps that one in the list d, so a stale writer of the deleted incarnation stays refused.
     *
     * @param  array<string, mixed>|null  $entry
     * @return array<string, mixed>
     */
    public function entryFor(?array $entry, string $method, mixed $refId): array
    {
        $epoch = $this->state === self::DELETED && $entry !== null ? self::epochOf($entry['e'] ?? null) : $this->epoch;
        $revision = $this->state === self::DELETED && $entry !== null ? self::revisionOf($entry['r'] ?? null) : $this->revision;
        $dead = $entry === null ? [] : self::deadEpochs($entry);
        if ($entry !== null && ($entry['s'] ?? null) === self::DELETED && self::epochOf($entry['e'] ?? null) !== $epoch) {
            $dead[] = self::epochOf($entry['e'] ?? null);
        }

        return ['m' => $method, 'id' => $refId, 'r' => $revision, 'e' => $epoch, 's' => $this->state] + ($dead === [] ? [] : ['d' => $dead]);
    }

    /**
     * The incarnations an entry lists as deleted besides its own (d).
     *
     * @param  array<string, mixed>  $entry
     * @return list<string|null>
     */
    private static function deadEpochs(array $entry): array
    {
        $dead = [];
        foreach (is_array($entry['d'] ?? null) ? $entry['d'] : [] as $epoch) {
            $dead[] = self::epochOf($epoch);
        }

        return $dead;
    }

    /**
     * The value stored as the id of an entry: the ref_id of the copies (an ObjectId as its hex string, as the
     * copies store it).
     */
    public static function storedRefId(mixed $refId): int|string
    {
        if ($refId instanceof ObjectId) {
            return (string) $refId;
        }

        return is_int($refId) || is_string($refId) ? $refId : SyncHelper::toString($refId);
    }
}
