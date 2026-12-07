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

use Ampache\Module\Application\Batch\DefaultAction;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\FunctionCheckerInterface;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Pow\PowServiceInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\ZipHandlerInterface;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserRepositoryInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;

/**
 * A zip of songs: a manager, who sees disabled songs, gets them too; anyone else gets the enabled ones, or a
 * message when there is nothing left to put in the zip.
 */
class BatchDownloadDatabaseTest extends SongLibraryDatabaseTestCase
{
    private const string SSID = 'manager-stream-session';

    private const int USER = 5;

    private bool $delivered = false;
    private bool $zipBuilt  = false;

    /** @var list<string> */
    private array $zipped = [];

    public function testAContentManagerOnlyGetsTheEnabledSongInTheZip(): void
    {
        [$enabled, $disabled] = $this->enabledAndDisabledSong();

        $this->download([$enabled, $disabled], AccessLevelEnum::CONTENT_MANAGER);

        self::assertSame([$this->file($enabled)], $this->zipped);
    }

    // a player sends its stream session rather than a cookie, which leaves no user signed in to ask
    public function testAManagerDownloadingWithTheirStreamSessionGetsTheDisabledSongInTheZip(): void
    {
        [$enabled, $disabled] = $this->enabledAndDisabledSong();
        self::insert('session', ['id' => self::SSID, 'username' => 'manager', 'expire' => time() + 3600, 'value' => '', 'type' => 'stream']);

        $this->download([$enabled, $disabled], AccessLevelEnum::MANAGER, true);

        self::assertSame([$this->file($enabled), $this->file($disabled)], $this->zipped);
    }

    public function testAManagerGetsTheDisabledSongInTheZip(): void
    {
        [$enabled, $disabled] = $this->enabledAndDisabledSong();

        $this->download([$enabled, $disabled], AccessLevelEnum::MANAGER);

        self::assertSame([$this->file($enabled), $this->file($disabled)], $this->zipped);
    }

    public function testNothingLeftToZipIsAnswered404InsteadOfAnEmptyZip(): void
    {
        $disabled = $this->enabledAndDisabledSong()[1];

        $response = $this->download([$disabled], AccessLevelEnum::CONTENT_MANAGER);

        self::assertFalse($this->zipBuilt);
        self::assertSame(404, $response->getStatusCode());
        self::assertSame('Nothing to download', (string) $response->getBody());
        // the cookie of a delivery tells the waiting page a transfer began, which a 404 is not
        self::assertFalse($this->delivered);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // no stream control plugin is installed, so none has a say over the zip
        $GLOBALS['dic']->shouldReceive('make')->andReturnNull();
        self::$pdo->exec('DELETE FROM `session`;');
    }

    /**
     * Asks for a zip of these songs as a user of that access level, signed in or sending their stream session only
     *
     * @param list<int> $songs
     */
    private function download(array $songs, AccessLevelEnum $level, bool $streamSession = false): ResponseInterface
    {
        $gatekeeper = $this->createStub(GuiGatekeeperInterface::class);
        $gatekeeper->method('getUserId')->willReturn(($streamSession) ? 0 : self::USER);
        $gatekeeper->method('mayAccess')->willReturnCallback(
            static fn(AccessTypeEnum $type, AccessLevelEnum $asked): bool => !$streamSession && $asked->value <= $level->value
        );

        $privileges = $this->createStub(PrivilegeCheckerInterface::class);
        $privileges->method('check')->willReturnCallback(
            static fn(AccessTypeEnum $type, AccessLevelEnum $asked, ?int $userId = null): bool => $userId === self::USER && $asked->value <= $level->value
        );
        $this->provide(PrivilegeCheckerInterface::class, $privileges);

        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findById')->willReturn($this->createStub(User::class));
        $users->method('idByUsername')->willReturnMap([['manager', self::USER]]);

        $functionChecker = $this->createStub(FunctionCheckerInterface::class);
        $functionChecker->method('check')->willReturn(true);

        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('getFromRequest')->willReturnCallback(
            static fn(string $key): string => match ($key) {
                'action' => 'song',
                'id' => implode(',', $songs),
                'ssid' => ($streamSession) ? self::SSID : '',
                default => '',
            }
        );

        $loader = $this->createStub(LibraryItemLoaderInterface::class);
        $loader->method('load')->willReturnCallback(static fn(LibraryItemEnum $type, int $id): Song => new Song($id));

        $zipHandler = $this->createStub(ZipHandlerInterface::class);
        $zipHandler->method('isZipable')->willReturn(true);
        $zipHandler->method('zip')->willReturnCallback(
            function (ResponseInterface $response, string $name, array $files): ResponseInterface {
                $this->zipBuilt = true;
                $this->zipped   = array_merge(...array_values($files['files']));

                return $response;
            }
        );

        $pow = $this->createStub(PowServiceInterface::class);
        $pow->method('isRequired')->willReturn(false);
        $pow->method('confirmDelivery')->willReturnCallback(function (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface {
            $this->delivered = true;

            return $response;
        });

        return new DefaultAction(
            $requestParser,
            $this->createStub(BrowseFactoryInterface::class),
            new NullLogger(),
            $zipHandler,
            $functionChecker,
            new Psr17Factory(),
            $loader,
            $pow,
            $users,
        )->run($this->createStub(ServerRequestInterface::class), $gatekeeper);
    }

    /**
     * @return array{int, int}
     */
    private function enabledAndDisabledSong(): array
    {
        $artist   = self::insert('artist', ['name' => 'Band']);
        $album    = $this->album('Zipped', $artist);
        $disk     = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => 1]);
        $enabled  = $this->song($artist, $album, $disk);
        $disabled = $this->song($artist, $album, $disk);
        self::$pdo->exec('UPDATE `song` SET `enabled` = 0 WHERE `id` = ' . $disabled);

        return [$enabled, $disabled];
    }

    private function file(int $song): string
    {
        return (string) $this->value('SELECT `file` FROM `song` WHERE `id` = ' . $song);
    }
}
