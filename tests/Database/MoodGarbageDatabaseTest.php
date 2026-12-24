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

use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Repository\MoodRepository;

/**
 * Moods whose object is gone lose their maps and then the mood itself, and a mood still in use is kept.
 */
class MoodGarbageDatabaseTest extends SearchDatabaseTestCase
{
    public function testOrphanMapsAndUnusedMoodsAreRemoved(): void
    {
        $kept   = self::insert('mood', ['name' => 'Kept']);
        $orphan = self::insert('mood', ['name' => 'Orphaned']);
        $song   = self::insert('song', ['file' => '/mood.mp3', 'catalog' => 1]);
        self::insert('mood_map', ['mood_id' => $kept, 'object_id' => $song, 'object_type' => 'song', 'user' => 1]);
        self::insert('mood_map', ['mood_id' => $orphan, 'object_id' => 987654, 'object_type' => 'song', 'user' => 1]);

        (new MoodRepository(new DbaDatabaseConnection()))->collectGarbage();

        self::assertSame(1, (int) self::$pdo->query('SELECT COUNT(*) FROM `mood_map`')->fetchColumn());
        self::assertSame([$kept], array_map('intval', self::$pdo->query('SELECT `id` FROM `mood`')->fetchAll(\PDO::FETCH_COLUMN)));
    }
}
