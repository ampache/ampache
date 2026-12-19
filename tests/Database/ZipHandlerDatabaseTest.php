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

use Ampache\Config\AmpConfig;
use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\Api8\Download8Method;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Application\Batch\DefaultAction;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\FunctionCheckerInterface;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Pow\PowServiceInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\ZipHandler;
use Ampache\Module\Util\ZipHandlerInterface;
use Ampache\Repository\CatalogFilterRepositoryInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Video;
use Ampache\Repository\UserRepositoryInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;

/**
 * The files a zip holds, whether asked from the interface or the api: the disabled songs only for a manager, and
 * nothing of a catalog the user cannot reach. Each caller hands over the user it resolved and refuses an empty zip.
 */
class ZipHandlerDatabaseTest extends SongLibraryDatabaseTestCase
{
    private const array NO_FILES = ['files' => [], 'total_size' => 0];
    private const string SSID    = 'manager-stream-session';
    private const int USER       = 5;

    private mixed $previousCatalogFilter;

    public function testAContentManagerOnlyGetsTheEnabledSong(): void
    {
        [$enabled, $disabled] = $this->enabledAndDisabledSong();

        self::assertSame([$this->file($enabled)], $this->filesFor([$enabled, $disabled], AccessLevelEnum::CONTENT_MANAGER));
    }

    // only a song is checked by a manager before it is turned back on, a disabled video stays out of their zip
    public function testAManagerDoesNotGetADisabledVideo(): void
    {
        [$enabled] = $this->enabledAndDisabledSong();
        $video     = self::insert('video', ['file' => '/tmp/' . uniqid() . '.mkv', 'catalog' => 1, 'title' => 'Withdrawn', 'enabled' => 0]);

        self::assertSame([$this->file($enabled)], $this->filesFor([$enabled], AccessLevelEnum::MANAGER, [$video]));
    }

    public function testAManagerGetsTheDisabledSongToo(): void
    {
        [$enabled, $disabled] = $this->enabledAndDisabledSong();

        self::assertSame([$this->file($enabled), $this->file($disabled)], $this->filesFor([$enabled, $disabled], AccessLevelEnum::MANAGER));
    }

    public function testASongOfACatalogOutOfReachIsLeftOut(): void
    {
        [$enabled, $elsewhere] = $this->enabledAndDisabledSong();
        self::$pdo->exec('UPDATE `song` SET `enabled` = 1, `catalog` = 2 WHERE `id` = ' . $elsewhere);
        AmpConfig::set('catalog_filter', true, true);
        $filter = $this->createStub(CatalogFilterRepositoryInterface::class);
        $filter->method('hasAccess')->willReturnCallback(static fn(int $catalogId, int $userId): bool => $catalogId === 1);
        $this->provide(CatalogFilterRepositoryInterface::class, $filter);

        self::assertSame([$this->file($enabled)], $this->filesFor([$enabled, $elsewhere], AccessLevelEnum::ADMIN));
    }

    public function testTheApiAnswersAnEmptyZipAsAnEmptyResult(): void
    {
        $zipHandler = $this->createMock(ZipHandlerInterface::class);
        $zipHandler->method('isZipable')->willReturn(true);
        $zipHandler->method('getMediaFiles')->willReturn(self::NO_FILES);
        $zipHandler->expects(self::never())->method('zip');

        $this->expectException(ResultEmptyException::class);

        $this->apiDownload([7], $zipHandler);
    }

    public function testTheApiHandsTheUserToTheFileList(): void
    {
        $files      = ['files' => ['Zipped' => ['/music/one.mp3']], 'total_size' => 3];
        $zipHandler = $this->createMock(ZipHandlerInterface::class);
        $zipHandler->method('isZipable')->willReturn(true);
        $zipHandler->expects(self::once())
            ->method('getMediaFiles')
            ->with([['object_type' => LibraryItemEnum::SONG, 'object_id' => 7]], self::USER)
            ->willReturn($files);
        $zipHandler->expects(self::once())
            ->method('zip')
            ->with(self::isInstanceOf(ResponseInterface::class), 'Zipped', $files, false)
            ->willReturnArgument(0);

        $this->apiDownload([7], $zipHandler);
    }

    public function testTheInterfaceAnswersAnEmptyZip404WithoutTheDeliveryCookie(): void
    {
        $zipHandler = $this->createMock(ZipHandlerInterface::class);
        $zipHandler->method('isZipable')->willReturn(true);
        $zipHandler->method('getMediaFiles')->willReturn(self::NO_FILES);
        $zipHandler->expects(self::never())->method('zip');

        $pow = $this->createMock(PowServiceInterface::class);
        $pow->method('isRequired')->willReturn(false);
        // the cookie of a delivery tells the waiting page a transfer began, which a 404 is not
        $pow->expects(self::never())->method('confirmDelivery');

        $response = $this->batchDownload($this->enabledAndDisabledSong(), $zipHandler, $pow);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('Nothing to download', (string) $response->getBody());
        self::assertSame('text/plain; charset=UTF-8', $response->getHeaderLine('Content-Type'));
    }

    // a player sends its stream session rather than a cookie, which leaves no user signed in to ask
    public function testTheInterfaceHandsTheUserOfAStreamSessionToTheFileList(): void
    {
        $songs = $this->enabledAndDisabledSong();
        self::insert('session', ['id' => self::SSID, 'username' => 'manager', 'expire' => time() + 3600, 'value' => '', 'type' => 'stream']);

        $files      = ['files' => ['Zipped' => ['/music/one.mp3']], 'total_size' => 3];
        $zipHandler = $this->createMock(ZipHandlerInterface::class);
        $zipHandler->method('isZipable')->willReturn(true);
        $zipHandler->expects(self::once())
            ->method('getMediaFiles')
            ->with(array_map(static fn(int $song): array => ['object_type' => LibraryItemEnum::SONG, 'object_id' => $song], $songs), self::USER)
            ->willReturn($files);
        $zipHandler->expects(self::once())->method('zip')->willReturnArgument(0);

        $pow = $this->createStub(PowServiceInterface::class);
        $pow->method('isRequired')->willReturn(false);
        $pow->method('confirmDelivery')->willReturnArgument(1);

        $this->batchDownload($songs, $zipHandler, $pow, true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousCatalogFilter = AmpConfig::get('catalog_filter');
        // no stream control plugin is installed, so none has a say over the zip
        $GLOBALS['dic']->shouldReceive('make')->andReturnNull();
        self::$pdo->exec('DELETE FROM `session`;');
    }

    protected function tearDown(): void
    {
        AmpConfig::set('catalog_filter', $this->previousCatalogFilter, true);

        parent::tearDown();
    }

    /**
     * Asks the api for a zip of an album holding these songs
     *
     * @param list<int> $songs
     */
    private function apiDownload(array $songs, ZipHandlerInterface $zipHandler): ResponseInterface
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER);

        $album = $this->createStub(Album::class);
        $album->method('get_medias')->willReturn(array_map(static fn(int $song): array => ['object_type' => LibraryItemEnum::SONG, 'object_id' => $song], $songs));
        $album->method('get_fullname')->willReturn('Zipped');

        $loader = $this->createStub(LibraryItemLoaderInterface::class);
        $loader->method('load')->willReturn($album);

        $functionChecker = $this->createStub(FunctionCheckerInterface::class);
        $functionChecker->method('check')->willReturn(true);

        return new Download8Method($this->createStub(ModelFactoryInterface::class), $loader, $zipHandler, $functionChecker)->handle(
            $this->createStub(GatekeeperInterface::class),
            new Psr17Factory()->createResponse(),
            $this->createStub(ApiOutputInterface::class),
            ['id' => '1', 'type' => 'album', 'zip' => '1', 'api_format' => 'json', 'auth' => ''],
            $user,
            8
        );
    }

    /**
     * Asks the interface for a zip of these songs, signed in or sending a stream session only
     *
     * @param list<int> $songs
     */
    private function batchDownload(array $songs, ZipHandlerInterface $zipHandler, PowServiceInterface $pow, bool $streamSession = false): ResponseInterface
    {
        $gatekeeper = $this->createStub(GuiGatekeeperInterface::class);
        $gatekeeper->method('getUserId')->willReturn(($streamSession) ? 0 : self::USER);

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

    /**
     * The files a zip of these songs would hold for a user of that access level
     *
     * @param list<int> $songs
     * @param list<int> $videos
     * @return list<string>
     */
    private function filesFor(array $songs, AccessLevelEnum $level, array $videos = []): array
    {
        $privileges = $this->createStub(PrivilegeCheckerInterface::class);
        $privileges->method('check')->willReturnCallback(
            static fn(AccessTypeEnum $type, AccessLevelEnum $asked, ?int $userId = null): bool => $userId === self::USER && $asked->value <= $level->value
        );
        $this->provide(PrivilegeCheckerInterface::class, $privileges);

        $loader = $this->createStub(LibraryItemLoaderInterface::class);
        $loader->method('load')->willReturnCallback(static fn(LibraryItemEnum $type, int $id): Song|Video => ($type === LibraryItemEnum::VIDEO) ? new Video($id) : new Song($id));

        $files = new ZipHandler($this->createStub(ConfigContainerInterface::class), new Psr17Factory(), new NullLogger(), $loader)->getMediaFiles(
            [
                ...array_map(static fn(int $song): array => ['object_type' => LibraryItemEnum::SONG, 'object_id' => $song], $songs),
                ...array_map(static fn(int $video): array => ['object_type' => LibraryItemEnum::VIDEO, 'object_id' => $video], $videos),
            ],
            self::USER
        );

        return array_merge(...array_values($files['files']));
    }
}
