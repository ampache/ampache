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
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\Api8\Download8Method;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\FunctionCheckerInterface;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\Util\ZipHandlerInterface;
use Ampache\Repository\CatalogFilterRepositoryInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;

/**
 * A zip asked through the api, which leaves out the same songs as the one asked from the interface: the disabled
 * ones unless a manager asks, and those of a catalog the user cannot reach.
 */
class ApiZipDownloadDatabaseTest extends SongLibraryDatabaseTestCase
{
    private const int USER = 5;

    private mixed $previousCatalogFilter;
    private mixed $previousUser;

    /** @var list<string> */
    private array $zipped = [];

    public function testAContentManagerOnlyGetsTheEnabledSongInTheZip(): void
    {
        [$enabled, $disabled] = $this->enabledAndDisabledSong();

        $this->download([$enabled, $disabled], AccessLevelEnum::CONTENT_MANAGER);

        self::assertSame([$this->file($enabled)], $this->zipped);
    }

    public function testAManagerGetsTheDisabledSongInTheZip(): void
    {
        [$enabled, $disabled] = $this->enabledAndDisabledSong();

        $this->download([$enabled, $disabled], AccessLevelEnum::MANAGER);

        self::assertSame([$this->file($enabled), $this->file($disabled)], $this->zipped);
    }

    public function testASongOfACatalogOutOfReachIsLeftOut(): void
    {
        [$enabled, $elsewhere] = $this->enabledAndDisabledSong();
        self::$pdo->exec('UPDATE `song` SET `enabled` = 1, `catalog` = 2 WHERE `id` = ' . $elsewhere);
        AmpConfig::set('catalog_filter', true, true);
        $filter = $this->createStub(CatalogFilterRepositoryInterface::class);
        $filter->method('hasAccess')->willReturnCallback(static fn(int $catalogId, int $userId): bool => $catalogId === 1);
        $this->provide(CatalogFilterRepositoryInterface::class, $filter);

        $this->download([$enabled, $elsewhere], AccessLevelEnum::ADMIN);

        self::assertSame([$this->file($enabled)], $this->zipped);
    }

    public function testNothingLeftToZipIsAnsweredAsAnEmptyResultInsteadOfAnEmptyZip(): void
    {
        $disabled = $this->enabledAndDisabledSong()[1];

        $this->expectException(ResultEmptyException::class);

        $this->download([$disabled], AccessLevelEnum::CONTENT_MANAGER);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousCatalogFilter = AmpConfig::get('catalog_filter');
        $this->previousUser          = $GLOBALS['user'] ?? null;
        // no stream control plugin is installed, so none has a say over the zip
        $GLOBALS['dic']->shouldReceive('make')->andReturnNull();
    }

    protected function tearDown(): void
    {
        AmpConfig::set('catalog_filter', $this->previousCatalogFilter, true);
        $GLOBALS['user'] = $this->previousUser;

        parent::tearDown();
    }

    /**
     * Asks the api for a zip of an album holding these songs, as a user of that access level
     *
     * @param list<int> $songs
     */
    private function download(array $songs, AccessLevelEnum $level): ResponseInterface
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER);
        $GLOBALS['user'] = $user;

        $privileges = $this->createStub(PrivilegeCheckerInterface::class);
        $privileges->method('check')->willReturnCallback(
            static fn(AccessTypeEnum $type, AccessLevelEnum $asked, ?int $userId = null): bool => $userId === self::USER && $asked->value <= $level->value
        );
        $this->provide(PrivilegeCheckerInterface::class, $privileges);

        $album = $this->createStub(Album::class);
        $album->method('get_medias')->willReturn(array_map(static fn(int $song): array => ['object_type' => LibraryItemEnum::SONG, 'object_id' => $song], $songs));
        $album->method('get_fullname')->willReturn('Zipped');

        $loader = $this->createStub(LibraryItemLoaderInterface::class);
        $loader->method('load')->willReturnCallback(static fn(LibraryItemEnum $type, int $id): Album|Song => ($type === LibraryItemEnum::ALBUM) ? $album : new Song($id));

        $zipHandler = $this->createStub(ZipHandlerInterface::class);
        $zipHandler->method('isZipable')->willReturn(true);
        $zipHandler->method('zip')->willReturnCallback(
            function (ResponseInterface $response, string $name, array $files): ResponseInterface {
                $this->zipped = array_merge(...array_values($files['files']));

                return $response;
            }
        );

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
