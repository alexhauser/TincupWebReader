<?php
declare(strict_types=1);

namespace Tincup\Service;

/**
 * Orders the articles of a thread depth-first (replies directly below their parent, siblings
 * by date). Articles whose direct parent is missing are attached to their nearest known ancestor;
 * articles without any known ancestor become top level entries.
 */
final class ThreadSorter
{
    /**
     * @param array<int, array{message_id:string, refs:?string}> $rows ordered by date ascending
     * @return array<int, array> rows in tree order with an added 'depth' key
     */
    public static function sort(array $rows): array
    {
        $byId = [];
        foreach ($rows as $i => $r) {
            $byId[$r['message_id']] = $i;
        }
        $children = [];
        $tops = [];
        foreach ($rows as $i => $r) {
            $refs = $r['refs'] ? explode(' ', $r['refs']) : [];
            $parent = null;
            for ($k = count($refs) - 1; $k >= 0; $k--) {
                if (isset($byId[$refs[$k]]) && $refs[$k] !== $r['message_id']) {
                    $parent = $byId[$refs[$k]];
                    break;
                }
            }
            if ($parent === null) {
                $tops[] = $i;
            } else {
                $children[$parent][] = $i;
            }
        }
        $out = [];
        $visited = [];
        $walk = function (int $i, int $depth) use (&$walk, &$out, &$visited, $rows, $children) {
            if (isset($visited[$i])) {
                return; // guard against reference loops
            }
            $visited[$i] = true;
            $out[] = $rows[$i] + ['depth' => $depth];
            foreach ($children[$i] ?? [] as $c) {
                $walk($c, $depth + 1);
            }
        };
        foreach ($tops as $t) {
            $walk($t, 0);
        }
        // Anything left (loops) goes to the end
        foreach ($rows as $i => $r) {
            if (!isset($visited[$i])) {
                $out[] = $r + ['depth' => 0];
            }
        }
        return $out;
    }
}
