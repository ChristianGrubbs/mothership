<?php

declare(strict_types=1);

namespace Mothership\DAM\Services\Organization;

/**
 * Who may read whose favorites over the API (docs/ops/shared-favorites.md). Favorites are per admin, so an agent's API
 * key, which is its own admin, reads none of a person's. The server setting `dam.favorites_readers`
 * (MOTHERSHIP_FAVORITES_READERS) names `reader:owner` admin-id pairs; only a listed pair is allowed. The route's key
 * permission (api.dam.library.favorites) is the other lock and is checked by api.scope before this.
 */
final class SharedFavorites
{
    /** @return list<array{reader: int, owner: int}> the well-formed pairs; anything else in the setting is ignored */
    public static function pairs(): array
    {
        $pairs = [];

        foreach (explode(',', (string) config('dam.favorites_readers', '')) as $entry) {
            if (preg_match('/^\s*(\d{1,10})\s*:\s*(\d{1,10})\s*$/', $entry, $match) !== 1) {
                continue;
            }

            [$reader, $owner] = [(int) $match[1], (int) $match[2]];

            if ($reader > 0 && $owner > 0) {
                $pairs[] = ['reader' => $reader, 'owner' => $owner];
            }
        }

        return $pairs;
    }

    public function allows(int $readerId, int $ownerId): bool
    {
        foreach (self::pairs() as $pair) {
            if ($pair['reader'] === $readerId && $pair['owner'] === $ownerId) {
                return true;
            }
        }

        return false;
    }
}
