<?php

declare(strict_types=1);

/**
 * vim:set softtabstop=4 shiftwidth=4 expandtab:
 *
 * LICENSE: GNU Affero General Public License, version 3 (AGPL-3.0-or-later)
 * Copyright Ampache.org, 2001-2026
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 */

namespace Ampache\Database;

use Ampache\DatabaseTestCase;
use Ampache\Module\Util\Recommendation;

/** The cache sweep names its stale rows first, so it never locks song, artist or album */
class RecommendationGarbageCollectionDatabaseTest extends DatabaseTestCase
{
    public function testItRemovesExpiredAndOrphanedRowsOnly(): void
    {
        $artist = self::insert('artist', ['name' => 'Kept Artist']);
        $now    = time();

        $kept     = self::insert('recommendation', ['object_type' => 'artist', 'object_id' => $artist, 'last_update' => $now]);
        $expired  = self::insert('recommendation', ['object_type' => 'artist', 'object_id' => $artist, 'last_update' => $now - 40000000]);
        $orphan   = self::insert('recommendation', ['object_type' => 'artist', 'object_id' => 987654, 'last_update' => $now]);
        $orphaned = self::insert('recommendation', ['object_type' => 'song', 'object_id' => 987654, 'last_update' => $now]);

        Recommendation::garbage_collection();

        $remaining = self::$pdo->query('SELECT `id` FROM `recommendation`')->fetchAll(\PDO::FETCH_COLUMN);

        self::assertSame([$kept], array_map('intval', $remaining));
        self::assertNotContains($expired, $remaining);
        self::assertNotContains($orphan, $remaining);
        self::assertNotContains($orphaned, $remaining);
    }
}
