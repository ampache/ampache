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

use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Repository\RatingRepository;
use Ampache\Repository\RatingRepositoryInterface;
use PDO;
use Psr\Log\NullLogger;
use ReflectionMethod;

/**
 * A song retagged by its file moves alone, and the ratings stay with the album it left.
 */
class TagVerifyMigrationDatabaseTest extends SongLibraryDatabaseTestCase
{
    public function testARatingStaysWithTheAlbumWhateverSongsAreLeftOnIt(): void
    {
        $artist = self::insert('artist', ['name' => 'Band']);
        $old    = $this->album('Old', $artist);
        $new    = $this->album('New', $artist);
        $disk   = self::insert('album_disk', ['album_id' => $old, 'disk' => 1, 'catalog' => 1]);
        $moved  = $this->song($artist, $old, $disk);
        $this->song($artist, $old, $disk);
        self::insert('rating', ['object_id' => $old, 'object_type' => 'album', 'rating' => 5, 'user' => 1, 'date' => 1]);

        self::$pdo->exec('UPDATE `song` SET `album` = ' . $new . ' WHERE `id` = ' . $moved);
        $this->migrate($old, $new, $moved);
        self::assertSame([$old], $this->ratedAlbums());

        // the last song leaving does not take the rating either
        self::$pdo->exec('UPDATE `song` SET `album` = ' . $new . ' WHERE `album` = ' . $old);
        $this->migrate($old, $new, $moved);
        self::assertSame([$old], $this->ratedAlbums());
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->provide(RatingRepositoryInterface::class, new RatingRepository(new DbaDatabaseConnection(), new NullLogger()));
        self::$pdo->exec('DELETE FROM `rating`');
    }

    private function migrate(int $old, int $new, int $song): void
    {
        new ReflectionMethod(Catalog::class, '_migrate')->invoke(null, 'album', $old, $new, $song, 1);
    }

    /**
     * @return list<int>
     */
    private function ratedAlbums(): array
    {
        return array_map(intval(...), self::$pdo->query("SELECT `object_id` FROM `rating` WHERE `object_type` = 'album'")->fetchAll(PDO::FETCH_COLUMN));
    }
}
