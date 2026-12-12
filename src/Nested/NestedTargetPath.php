<?php

namespace OfflineAgency\MongoAutoSync\Nested;

/**
 * A declared nested target path, validated and resolved against the embedded relationships of the target model
 * (see NestedTargets::paths()): the segments from the root of the target document to the field that holds the
 * copies of the source, each with its relationship type. The last segment holds the copies: one copy (EmbedsOne)
 * or a list of copies (EmbedsMany); the segments before it are the embedded documents that contain it.
 *
 * Experimental (laravel-mongo-auto-sync.nested_targets.enabled).
 *
 * @internal
 */
final class NestedTargetPath
{
    /**
     * @param  non-empty-list<array{name: string, many: bool}>  $segments
     */
    public function __construct(public readonly string $path, public readonly array $segments) {}

    /**
     * The update of the copies of a source at this path, for the ids $refIds (exact values, see
     * SyncHelper::exactValues()): the filter of the target documents that hold at least one copy, the path of the
     * field to write (with filtered positional operators for the lists on the way), whether that field is a list
     * of copies, and the arrayFilters that select, in every list on the way, only the elements that hold a copy
     * (an element whose list is null, missing, or holds no copy of the source is never written).
     *
     * @param  list<mixed>  $refIds
     * @return array{condition: array<string, mixed>, field: string, many: bool, arrayFilters: list<array<string, mixed>>}
     */
    public function update(array $refIds): array
    {
        $in = ['$in' => $refIds];
        $names = array_column($this->segments, 'name');
        $holder = $this->segments[count($this->segments) - 1];
        $field = '';
        $arrayFilters = [];
        foreach (array_slice($this->segments, 0, -1) as $i => $segment) {
            $field .= $segment['name'].'.';
            if ($segment['many']) {
                // the elements of this list whose own sub-path holds a copy of the source
                $identifier = 'n'.$i;
                $field .= '$['.$identifier.'].';
                $arrayFilters[] = [$identifier.'.'.implode('.', array_slice($names, $i + 1)).'.ref_id' => $in];
            }
        }

        return [
            'condition' => [implode('.', $names).'.ref_id' => $in],
            'field' => $field.$holder['name'],
            'many' => $holder['many'],
            'arrayFilters' => $arrayFilters,
        ];
    }
}
