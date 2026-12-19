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

use Ampache\Module\Catalog\CatalogCounterInterface;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Repository\TagRepository;
use Mockery;

/**
 * Clearing an object's genres puts the counts of the genres it held back in step, and touches no other genre.
 */
class TagRemoveAllMapsDatabaseTest extends SearchDatabaseTestCase
{
    public function testAnObjectWithNoGenresChangesNothing(): void
    {
        $rock = self::insert('tag', ['name' => 'Untouched', 'is_hidden' => 0, 'song' => 9]);

        $this->repository()->removeAllMaps('song', 10);

        self::assertSame(9, $this->counts($rock)['song']);
    }

    public function testAnOwnersClearKeepsOtherUsersMaps(): void
    {
        $rock = self::insert('tag', ['name' => 'Owner', 'is_hidden' => 0, 'song' => 2]);
        self::insert('tag_map', ['tag_id' => $rock, 'object_id' => 10, 'object_type' => 'song', 'user' => 1]);
        self::insert('tag_map', ['tag_id' => $rock, 'object_id' => 10, 'object_type' => 'song', 'user' => 2]);

        $this->repository()->removeAllMaps('song', 10, 1);

        self::assertSame(1, $this->counts($rock)['song']);
    }

    public function testCountsFollowTheClearedMapsAndNoOtherTag(): void
    {
        $rock = self::insert('tag', ['name' => 'Rock', 'is_hidden' => 0, 'song' => 2, 'album' => 1]);
        $jazz = self::insert('tag', ['name' => 'Jazz', 'is_hidden' => 0, 'song' => 7, 'album' => 0]);
        foreach ([[$rock, 'song', 10], [$rock, 'song', 11], [$jazz, 'song', 10], [$rock, 'album', 5]] as [$tag, $type, $id]) {
            self::insert('tag_map', ['tag_id' => $tag, 'object_id' => $id, 'object_type' => $type, 'user' => 1]);
        }

        $this->repository()->removeAllMaps('song', 10);

        self::assertSame(['song' => 1, 'album' => 1], $this->counts($rock));
        self::assertSame(['song' => 0, 'album' => 0], $this->counts($jazz), 'a genre whose last song map went reads 0');
        self::assertSame(1, (int) self::$pdo->query("SELECT COUNT(*) FROM `tag_map` WHERE `object_type` = 'song'")->fetchColumn());
    }

    public function testGarbageCollectionDropsOrphanAndHiddenMapsOfPresentTypes(): void
    {
        $rock   = self::insert('tag', ['name' => 'Kept', 'is_hidden' => 0, 'song' => 0]);
        $hidden = self::insert('tag', ['name' => 'Hidden', 'is_hidden' => 1, 'song' => 0]);
        $song   = self::insert('song', ['file' => '/tmp/gc.mp3', 'catalog' => 1]);
        self::insert('tag_map', ['tag_id' => $rock, 'object_id' => $song, 'object_type' => 'song', 'user' => 1]);
        self::insert('tag_map', ['tag_id' => $rock, 'object_id' => 987654, 'object_type' => 'song', 'user' => 1]);
        self::insert('tag_map', ['tag_id' => $hidden, 'object_id' => $song, 'object_type' => 'song', 'user' => 1]);

        $this->repository()->collectGarbage();

        self::assertSame(1, (int) self::$pdo->query('SELECT COUNT(*) FROM `tag_map`')->fetchColumn());
        self::assertSame(1, $this->counts($rock)['song']);
    }

    /**
     * @return array<string, int>
     */
    private function counts(int $tagId): array
    {
        $row = self::$pdo->query('SELECT `song`, `album` FROM `tag` WHERE `id` = ' . $tagId)->fetch(\PDO::FETCH_ASSOC);

        return ['song' => (int) $row['song'], 'album' => (int) $row['album']];
    }

    private function repository(): TagRepository
    {
        return new TagRepository(new DbaDatabaseConnection(), Mockery::mock(CatalogCounterInterface::class)->shouldIgnoreMissing());
    }
}
