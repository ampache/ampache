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
use Ampache\Module\Api\OpenSubsonic\Handler\PlaylistHandler;
use Ampache\Module\Api\OpenSubsonic\OpenSubsonicResponseHandlerInterface;
use Ampache\Module\Api\OpenSubsonic_Fields;
use Ampache\Module\Api\OpenSubsonic_Json_Data;
use Ampache\Module\Api\OpenSubsonic_Xml_Data;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\Catalog\CatalogCounterInterface;
use Ampache\Module\Database\database_object;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\BookmarkRepositoryInterface;
use Ampache\Repository\FolderRepositoryInterface;
use Ampache\Repository\ImageRepository;
use Ampache\Repository\ImageRepositoryInterface;
use Ampache\Repository\LabelRepositoryInterface;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\User;
use Ampache\Repository\PlaylistRepository;
use Ampache\Repository\PlaylistRepositoryInterface;
use Ampache\Repository\SongRepositoryInterface;
use Mockery;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * updatePlaylist and createPlaylist leave the visibility alone unless `public` is sent, and only an editable playlist is
 * not readonly.
 */
class OpenSubsonicPlaylistUpdateDatabaseTest extends DatabaseTestCase
{
    public function testAnUpdateWithoutPublicKeepsThePlaylistPublic(): void
    {
        $playlist = self::insert('playlist', ['name' => 'Mix', 'user' => 1, 'type' => 'public', 'date' => 1, 'last_update' => 1]);

        $this->update(['playlistId' => 'pl-' . $playlist, 'name' => 'Renamed']);
        self::assertSame(['Renamed', 'public'], $this->stored($playlist));

        $this->update(['playlistId' => 'pl-' . $playlist, 'name' => 'Renamed', 'public' => 'false']);
        self::assertSame(['Renamed', 'private'], $this->stored($playlist));
    }

    public function testOnlyAPlaylistTheViewerCannotEditIsReadonly(): void
    {
        $playlist = new Playlist(self::insert('playlist', ['name' => 'Mine', 'user' => 1, 'type' => 'public', 'date' => 1, 'last_update' => 1]));
        $json     = new OpenSubsonic_Json_Data(
            Mockery::mock(AlbumRepositoryInterface::class),
            Mockery::mock(FolderRepositoryInterface::class),
            new OpenSubsonic_Fields(Mockery::mock(BookmarkRepositoryInterface::class), Mockery::mock(LabelRepositoryInterface::class)),
            Mockery::mock(SongRepositoryInterface::class)
        );

        self::assertFalse($json->addPlaylist([], $playlist, $this->user(1))['subsonic-response']['playlist']['readonly']);
    }

    // createPlaylist with a playlistId replaces the songs of that playlist, not its visibility
    public function testRecreatingAPlaylistKeepsItPrivate(): void
    {
        $playlist  = self::insert('playlist', ['name' => 'Mix', 'user' => 1, 'type' => 'private', 'date' => 1, 'last_update' => 1]);
        $responses = Mockery::mock(OpenSubsonicResponseHandlerInterface::class);
        $responses->shouldReceive('responseOutput')->once();

        (new PlaylistHandler($responses, Mockery::mock(OpenSubsonic_Json_Data::class), Mockery::mock(OpenSubsonic_Xml_Data::class)))
            ->createplaylist(['playlistId' => 'pl-' . $playlist, 'name' => 'Mix'], $this->user(1));

        self::assertSame(['Mix', 'private'], $this->stored($playlist));
    }

    protected function setUp(): void
    {
        $dic = Mockery::mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(LoggerInterface::class)->andReturn(new NullLogger());
        $dic->shouldReceive('get')->with(ImageRepositoryInterface::class)->andReturn(new ImageRepository(new DbaDatabaseConnection()));
        $dic->shouldReceive('get')->with(PlaylistRepositoryInterface::class)->andReturn(new PlaylistRepository(new DbaDatabaseConnection(), Mockery::mock(CatalogCounterInterface::class)->shouldIgnoreMissing()));
        $privileges = Mockery::mock(PrivilegeCheckerInterface::class);
        $privileges->shouldReceive('check')->andReturnTrue();
        $dic->shouldReceive('get')->with(PrivilegeCheckerInterface::class)->andReturn($privileges);
        $GLOBALS['dic'] = $dic;
    }

    // the next class gets a new database, where a row cached by this one would stand in for another object
    protected function tearDown(): void
    {
        database_object::clear_cache();
        parent::tearDown();
    }

    /**
     * @return array{string, string}
     */
    private function stored(int $playlist): array
    {
        $row = self::$pdo->query('SELECT `name`, `type` FROM `playlist` WHERE `id` = ' . $playlist)->fetch();

        return [$row['name'], $row['type']];
    }

    /**
     * @param array<string, string> $input
     */
    private function update(array $input): void
    {
        $responses = Mockery::mock(OpenSubsonicResponseHandlerInterface::class);
        $responses->shouldReceive('checkParameter')->andReturnUsing(static fn(array $input, string $parameter): mixed => $input[$parameter]);
        $responses->shouldReceive('responseOutput')->once();

        (new PlaylistHandler($responses, Mockery::mock(OpenSubsonic_Json_Data::class), Mockery::mock(OpenSubsonic_Xml_Data::class)))
            ->updateplaylist($input, $this->user(1));
    }

    private function user(int $userId): User
    {
        $user         = Mockery::mock(User::class);
        $user->access = AccessLevelEnum::USER->value;
        $user->shouldReceive('getId')->andReturn($userId);

        return $user;
    }
}
