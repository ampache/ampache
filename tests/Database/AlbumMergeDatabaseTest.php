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

use Ampache\Repository\Model\Album;

/**
 * Editing an album until it matches another one merges the two, and nothing may point at a disk that is gone.
 */
class AlbumMergeDatabaseTest extends SongLibraryDatabaseTestCase
{
    public function testMergingKeepsEverySongOnADiskThatExists(): void
    {
        $artist = self::insert('artist', ['name' => 'Band']);
        $old    = $this->album('Old', $artist);
        $new    = $this->album('New', $artist);
        self::$pdo->exec("INSERT IGNORE INTO `catalog` (`id`, `name`, `catalog_type`, `enabled`, `rename_pattern`, `sort_pattern`) VALUES (1, 'Music', 'local', 1, '', '')");
        self::$pdo->exec('UPDATE `album` SET `year` = 1999 WHERE `id` IN (' . $old . ', ' . $new . ')');
        $oldOne = self::insert('album_disk', ['album_id' => $old, 'disk' => 1, 'catalog' => 1, 'song_count' => 1]);
        $oldTwo = self::insert('album_disk', ['album_id' => $old, 'disk' => 2, 'catalog' => 1, 'song_count' => 1]);
        $newOne = self::insert('album_disk', ['album_id' => $new, 'disk' => 1, 'catalog' => 1, 'song_count' => 1]);
        $a      = $this->song($artist, $old, $oldOne);
        $b      = $this->song($artist, $old, $oldTwo);
        $c      = $this->song($artist, $new, $newOne);
        self::$pdo->exec('UPDATE `song` SET `disk` = 2 WHERE `id` = ' . $b);

        new Album($old)->update(['name' => 'New', 'year' => 1999, 'album_artist' => $artist]);

        foreach ([$a, $b, $c] as $song) {
            [$album, $disk] = $this->albumAndDisk($song);
            self::assertSame($new, $album, 'song ' . $song . ' album');
            self::assertSame($new, $this->diskAlbum($disk), 'song ' . $song . ' disk');
        }
        self::assertSame(2, (int) self::$pdo->query('SELECT COUNT(*) FROM `album_disk` WHERE `album_id` = ' . $new)->fetchColumn());
    }

    public function testMergingWithoutAYearKeepsTheYear(): void
    {
        $artist = self::insert('artist', ['name' => 'Band']);
        $old    = $this->album('Old', $artist);
        $new    = $this->album('New', $artist);
        self::$pdo->exec('UPDATE `album` SET `year` = 1999 WHERE `id` IN (' . $old . ', ' . $new . ')');
        $disk   = self::insert('album_disk', ['album_id' => $old, 'disk' => 1, 'catalog' => 1, 'song_count' => 1]);
        $song   = $this->song($artist, $old, $disk);
        self::$pdo->exec('UPDATE `song` SET `year` = 1999 WHERE `id` = ' . $song);

        new Album($old)->update(['name' => 'New', 'album_artist' => $artist]);

        self::assertSame(1999, (int) self::$pdo->query('SELECT `year` FROM `song` WHERE `id` = ' . $song)->fetchColumn());
    }
}
