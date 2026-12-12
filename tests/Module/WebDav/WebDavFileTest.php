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

namespace Ampache\Module\WebDav;

use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Repository\CatalogRepositoryInterface;
use Ampache\Repository\FolderRepositoryInterface;
use Ampache\Repository\Model\Song;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryTestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use Sabre\DAV\Exception\NotFound;

class WebDavFileTest extends MockeryTestCase
{
    private bool $manager = false;
    private mixed $previousDic;

    // Sabre asks childExists() before PUT, MKCOL, COPY or MOVE: a yes would confirm the disabled song is there
    public function testADisabledSongDoesNotExistInItsFolderForAUserOnly(): void
    {
        $folder = Mockery::mock(WebDavDirectoryInterface::class);
        $folder->shouldReceive('getCatalog')->andReturn(3);
        $folder->shouldReceive('getId')->andReturn(5);
        $directory = new WebDavDirectory($folder);

        self::assertFalse($directory->childExists('a.mp3'));

        $this->manager = true;

        self::assertTrue($directory->childExists('a.mp3'));
        self::assertFalse($directory->childExists('nope.mp3'));
    }

    public function testADisabledSongIsHeldBackFromAUserOnly(): void
    {
        self::assertTrue(WebDavFile::isHeldBack($this->disabledSong()));

        $this->manager = true;

        self::assertFalse(WebDavFile::isHeldBack($this->disabledSong()));
    }

    public function testADisabledSongIsNotServedToAUser(): void
    {
        $this->expectException(NotFound::class);

        new WebDavFile($this->disabledSong())->get();
    }

    // past the guard the catalog lookup finds nothing here, which is the empty answer and not the refusal
    public function testADisabledSongIsServedToAManager(): void
    {
        $this->manager = true;

        self::assertNull(new WebDavFile($this->disabledSong())->get());
    }

    protected function setUp(): void
    {
        unset($GLOBALS['user']);

        $privileges = Mockery::mock(PrivilegeCheckerInterface::class);
        $privileges->shouldReceive('check')->andReturnUsing(fn(): bool => $this->manager);
        $catalogs = Mockery::mock(CatalogRepositoryInterface::class);
        $catalogs->shouldReceive('findType')->andReturn('');
        $folders = Mockery::mock(FolderRepositoryInterface::class);
        // a.mp3 is the disabled song, any other name is not in the folder
        $folders->shouldReceive('getByName')->andReturnUsing(fn(string $name): ?Song => match ($name) {
            'a.mp3' => $this->disabledSong(),
            default => null,
        });
        $dic = Mockery::mock(ContainerInterface::class);
        $dic->shouldReceive('get')->andReturnUsing(static fn(string $id): object => match ($id) {
            PrivilegeCheckerInterface::class => $privileges,
            CatalogRepositoryInterface::class => $catalogs,
            FolderRepositoryInterface::class => $folders,
            default => new NullLogger(),
        });

        $this->previousDic = $GLOBALS['dic'] ?? null;
        $GLOBALS['dic']    = $dic;
    }

    protected function tearDown(): void
    {
        $GLOBALS['dic'] = $this->previousDic;
        parent::tearDown();
    }

    private function disabledSong(): Song
    {
        $song = Mockery::mock(Song::class);
        $song->shouldReceive('isEnabled')->andReturnFalse();
        $song->shouldReceive('getCatalogId')->andReturn(3);
        $song->catalog = 3;

        return $song;
    }
}
