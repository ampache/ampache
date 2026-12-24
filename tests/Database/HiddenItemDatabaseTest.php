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

use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\Api8\Rate8Method;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\OpenSubsonic\Handler\PlaybackStateHandler as OpenSubsonicHandler;
use Ampache\Module\Api\OpenSubsonic\OpenSubsonicResponseHandlerInterface;
use Ampache\Module\Api\OpenSubsonic_Api;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Api\Subsonic\Handler\PlaybackStateHandler as SubsonicHandler;
use Ampache\Module\Api\Subsonic\SubsonicResponseHandlerInterface;
use Ampache\Module\Api\Subsonic_Api;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Repository\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use ReflectionClass;
use ReflectionProperty;

/**
 * A song the caller cannot see is not played by a scrobble and cannot be told apart by rating it.
 */
class HiddenItemDatabaseTest extends SongLibraryDatabaseTestCase
{
    /**
     * @return iterable<string, array{string, int, int}>
     */
    public static function provideScrobbles(): iterable
    {
        yield 'subsonic, shown' => ['subsonic', 1, 1];
        yield 'subsonic, disabled' => ['subsonic', 0, 0];
        yield 'opensubsonic, shown' => ['opensubsonic', 1, 1];
        yield 'opensubsonic, disabled' => ['opensubsonic', 0, 0];
    }

    public function testRateAnswersADisabledSongLikeAMissingOne(): void
    {
        $artist = self::insert('artist', ['name' => 'Band']);
        $album  = $this->album('Record', $artist);
        $song   = $this->song($artist, $album, self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => 1]));
        self::$pdo->exec('UPDATE `song` SET `enabled` = 0 WHERE `id` = ' . $song);

        $configContainer = $this->createStub(ConfigContainerInterface::class);
        $configContainer->method('get')->willReturn(true);

        $user     = $this->createStub(User::class);
        $user->id = 1;
        $user->method('getId')->willReturn(1);

        $this->expectException(ResultEmptyException::class);

        new Rate8Method($configContainer)->handle(
            $this->createStub(GatekeeperInterface::class),
            $this->createStub(ResponseInterface::class),
            $this->createStub(ApiOutputInterface::class),
            ['filter' => (string) $song, 'type' => 'song', 'rating' => 3, 'api_format' => 'json', 'auth' => 'auth'],
            $user,
            8
        );
    }

    #[DataProvider('provideScrobbles')]
    public function testScrobbleListsOnlyAShownSongAsPlaying(string $protocol, int $enabled, int $expected): void
    {
        $artist = self::insert('artist', ['name' => 'Band']);
        $album  = $this->album('Record', $artist);
        $song   = $this->song($artist, $album, self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => 1]));
        self::$pdo->exec('UPDATE `song` SET `time` = 200, `enabled` = ' . $enabled . ' WHERE `id` = ' . $song);

        $user           = $this->createStub(User::class);
        $user->id       = 1;
        $user->username = 'listener';
        $user->catalogs = ['music' => [1]];
        $user->method('getId')->willReturn(1);

        [$class, $responseHandler, $subId] = ($protocol === 'subsonic')
            ? [SubsonicHandler::class, $this->createStub(SubsonicResponseHandlerInterface::class), Subsonic_Api::getSongSubId($song)]
            : [OpenSubsonicHandler::class, $this->createStub(OpenSubsonicResponseHandlerInterface::class), OpenSubsonic_Api::getSongSubId($song)];
        $handler = new ReflectionClass($class)->newInstanceWithoutConstructor();
        new ReflectionProperty($class, 'responseHandler')->setValue($handler, $responseHandler);
        if (method_exists($responseHandler, 'checkParameter')) {
            $responseHandler->method('checkParameter')->willReturn((string) $subId);
        }

        $handler->scrobble(['id' => (string) $subId, 'submission' => 'false'], $user);

        self::assertSame($expected, (int) $this->value('SELECT COUNT(*) FROM `now_playing`'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::$pdo->exec('DELETE FROM `now_playing`');

        $privilegeChecker = $this->createStub(PrivilegeCheckerInterface::class);
        $privilegeChecker->method('check')->willReturn(false);
        $this->provide(PrivilegeCheckerInterface::class, $privilegeChecker);
    }
}
