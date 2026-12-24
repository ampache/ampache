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

use Ampache\Module\Api\OpenSubsonic;
use Ampache\Module\Api\OpenSubsonic_Json_Data;
use Ampache\Module\Api\OpenSubsonic_Xml_Data;
use Ampache\Module\Api\Subsonic;
use Ampache\Module\Api\Subsonic_Json_Data;
use Ampache\Module\Api\Subsonic_Xml_Data;
use Ampache\Repository\Model\User;
use Mockery;
use Mockery\MockInterface;

/**
 * search3 drops a disabled song on output, so the search must leave it out or an admin gets a short page.
 */
class SubsonicSearchDisabledSongDatabaseTest extends SearchDatabaseTestCase
{
    /** @var int[] */
    private static array $enabled = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $artist  = self::insert('artist', ['name' => 'Artist']);
        $album   = self::insert('album', ['name' => 'Album', 'album_artist' => $artist, 'catalog' => $catalog]);
        // the search sorts by weight, so the disabled song sits inside the first page
        foreach (['one' => [1, 3], 'two' => [0, 2], 'three' => [1, 1]] as $title => [$enabled, $weight]) {
            $song = self::insert('song', ['file' => '/' . $title . '.mp3', 'catalog' => $catalog, 'album' => $album, 'artist' => $artist, 'title' => $title, 'enabled' => $enabled, 'weight' => $weight]);
            if ($enabled === 1) {
                self::$enabled[] = $song;
            }
        }
    }

    public function testAnAdminGetsAFullPageOfEnabledSongs(): void
    {
        $json    = Mockery::mock(OpenSubsonic_Json_Data::class);
        $handler = new OpenSubsonic\Handler\SearchHandler(
            $this->resolver(OpenSubsonic\MusicFolderResolverInterface::class),
            $this->responses(OpenSubsonic\OpenSubsonicResponseHandlerInterface::class),
            $json,
            Mockery::mock(OpenSubsonic_Xml_Data::class)
        );

        self::assertSame(self::$enabled, $this->firstPage($handler, $json));
    }

    public function testAnAdminGetsAFullPageOfEnabledSongsFromTheSubsonicApi(): void
    {
        $json    = Mockery::mock(Subsonic_Json_Data::class);
        $handler = new Subsonic\Handler\SearchHandler(
            $this->resolver(Subsonic\MusicFolderResolverInterface::class),
            $this->responses(Subsonic\SubsonicResponseHandlerInterface::class),
            $json,
            Mockery::mock(Subsonic_Xml_Data::class)
        );

        self::assertSame(self::$enabled, $this->firstPage($handler, $json));
    }

    // the words match any title, the song still has to be enabled
    public function testAWordMatchingADisabledSongDoesNotBringItBack(): void
    {
        $json    = Mockery::mock(OpenSubsonic_Json_Data::class);
        $handler = new OpenSubsonic\Handler\SearchHandler(
            $this->resolver(OpenSubsonic\MusicFolderResolverInterface::class),
            $this->responses(OpenSubsonic\OpenSubsonicResponseHandlerInterface::class),
            $json,
            Mockery::mock(OpenSubsonic_Xml_Data::class)
        );

        self::assertSame([self::$enabled[1]], $this->firstPage($handler, $json, 'two three'));
    }

    public function testTheFirstSearchVersionGivesAnAdminAFullPageWithoutTheDisabledSong(): void
    {
        $this->admin = true;
        $user        = Mockery::mock(User::class);
        $user->shouldReceive('getId')->andReturn(2);
        $json    = Mockery::mock(Subsonic_Json_Data::class);
        $handler = new Subsonic\Handler\SearchHandler(
            $this->resolver(Subsonic\MusicFolderResolverInterface::class),
            $this->responses(Subsonic\SubsonicResponseHandlerInterface::class),
            $json,
            Mockery::mock(Subsonic_Xml_Data::class)
        );
        $songs = null;
        $total = null;
        $json->shouldReceive('addSearchResult')->andReturnUsing(function (array $response, array $found, int $offset, int $count) use (&$songs, &$total): array {
            $songs = $found;
            $total = $count;

            return $response;
        });

        $handler->search(['f' => 'json', 'count' => '2'], $user);

        self::assertEqualsCanonicalizing(self::$enabled, array_map('intval', (array) $songs));
        self::assertSame(2, $total);
    }

    /**
     * @return int[]|null the songs of a two song page, as handed to the output
     */
    private function firstPage(OpenSubsonic\Handler\SearchHandler|Subsonic\Handler\SearchHandler $handler, MockInterface $json, string $query = ''): ?array
    {
        $this->admin = true;
        $user        = Mockery::mock(User::class);
        $user->shouldReceive('getId')->andReturn(2);
        $songs = null;
        $json->shouldReceive('addSearchResult3')->andReturnUsing(function (array $response, array $artists, array $albums, array $found) use (&$songs): array {
            $songs = $found;

            return $response;
        });

        $handler->search3(['f' => 'json', 'query' => $query, 'songCount' => '2', 'artistCount' => '0', 'albumCount' => '0'], $user);

        return $songs;
    }

    /**
     * @param class-string $interface
     */
    private function resolver(string $interface): MockInterface
    {
        $resolver = Mockery::mock($interface);
        $resolver->shouldReceive('musicFolderId')->andReturn(0);

        return $resolver;
    }

    /**
     * @param class-string $interface
     */
    private function responses(string $interface): MockInterface
    {
        $output = Mockery::mock($interface);
        $output->shouldReceive('addJsonResponse')->andReturn([]);
        $output->shouldReceive('responseOutput');

        return $output;
    }
}
