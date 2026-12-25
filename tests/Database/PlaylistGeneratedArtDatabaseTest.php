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

use Ampache\Module\Art\Generated\RecipeBuilder;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Playlist;
use Mockery;

/** A playlist tile reads the top of the list and the stored count, so a huge playlist draws like a short one */
class PlaylistGeneratedArtDatabaseTest extends SearchDatabaseTestCase
{
    public function testTheTileNamesTheFirstArtistsInTrackOrderAndTheStoredCount(): void
    {
        $playlistId = self::insert('playlist', ['name' => 'tile' . uniqid(), 'user' => 2, 'type' => 'public', 'date' => 1, 'last_update' => 1]);
        $album      = self::insert('album', ['name' => 'T', 'enabled' => 1]);
        // inserted in reverse so the id order disagrees with the track order
        foreach (['F' => 6, '' => 5, 'E' => 4, 'C' => 3, 'B' => 2, 'A' => 1] as $name => $track) {
            $artist = self::insert('artist', ['name' => $name]);
            $song   = self::insert('song', ['file' => '/tile' . $track . uniqid(), 'catalog' => 1, 'album' => $album, 'artist' => $artist, 'title' => (string) $track, 'enabled' => 1]);
            self::insert('playlist_data', ['playlist' => $playlistId, 'object_id' => $song, 'object_type' => 'song', 'track' => $track]);
            // a second song of the same artist further down must not take another row
            $again = self::insert('song', ['file' => '/again' . $track . uniqid(), 'catalog' => 1, 'album' => $album, 'artist' => $artist, 'title' => 'again', 'enabled' => 1]);
            self::insert('playlist_data', ['playlist' => $playlistId, 'object_id' => $again, 'object_type' => 'song', 'track' => 10 + $track]);
        }

        $playlist = Mockery::mock(Playlist::class);
        $playlist->shouldReceive('isNew')->andReturnFalse();
        $playlist->shouldReceive('get_fullname')->andReturn('Tile');
        $playlist->shouldNotReceive('get_media_count');
        $playlist->last_count = 4242;
        $playlist->username   = 'owner';

        $modelFactory = Mockery::mock(ModelFactoryInterface::class);
        $modelFactory->shouldReceive('createPlaylist')->with($playlistId)->andReturn($playlist);

        $recipe = new RecipeBuilder($modelFactory, new DbaDatabaseConnection())->build('playlist', $playlistId);

        self::assertNotNull($recipe);
        self::assertSame(['A', 'B', 'C', 'E', 'F'], $recipe->voices);
        self::assertStringStartsWith('4242 ', $recipe->subtitle);
    }

    protected function tearDown(): void
    {
        Mockery::close();
    }
}
