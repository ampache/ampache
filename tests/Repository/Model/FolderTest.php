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
 */

namespace Ampache\Repository\Model;

use Ampache\Config\AmpConfig;
use Ampache\Repository\FolderRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class FolderTest extends TestCase
{
    private ContainerInterface&MockObject $dic;
    private FolderRepositoryInterface&MockObject $folderRepository;

    public function testGetChildrenAsksForTheRootWhenTheIdIsMinusOne(): void
    {
        $subject = new Folder();

        $subject->id = -1;

        $this->folderRepository->expects(static::once())
            ->method('getChildren')
            ->with(null)
            ->willReturn([]);

        self::assertSame([], $subject->get_children('some-name'));
    }

    /**
     * folder_map rows carry their own `catalog` column, so a folder listing needs the requesting user's
     * id to honor the opt-in `catalog_filter` feature the same way every other browse type does
     */
    public function testGetChildrenPassesTheCurrentUserId(): void
    {
        $subject = new Folder();

        $subject->id = 666;

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(42);
        $GLOBALS['user'] = $user;

        $this->folderRepository->expects(static::once())
            ->method('getChildren')
            ->with(666, 42)
            ->willReturn([]);

        self::assertSame([], $subject->get_children('some-name'));
    }

    public function testGetChildrenPassesTheIdForARealFolder(): void
    {
        $subject = new Folder();

        $subject->id = 666;

        $this->folderRepository->expects(static::once())
            ->method('getChildren')
            ->with(666)
            ->willReturn([]);

        self::assertSame([], $subject->get_children('some-name'));
    }

    public function testGetDisplayEscapesTheNameInTheLink(): void
    {
        // a folder name is a directory name from the catalog, so it carries whatever the filesystem holds
        AmpConfig::set('web_path', 'https://music.example', true);

        self::assertSame(
            '<a href="https://music.example/folders.php?action=show&folder=7" title="a&quot;b">a&quot;b</a>',
            Folder::get_display([7 => 'a"b'], true)
        );
    }

    public function testGetDisplayLeavesThePlainFormUnescaped(): void
    {
        AmpConfig::set('web_path', 'https://music.example', true);

        self::assertSame('Éditions & Co', Folder::get_display([7 => 'Éditions & Co']));
    }

    public function testGetFLinkClosesTheAnchor(): void
    {
        $subject = new Folder();

        $subject->id   = 666;
        $subject->link = 'some-link';
        $subject->name = 'some-name';

        self::assertSame(
            '<a href="some-link" title="some-name">some-name</a>',
            $subject->get_f_link()
        );
    }

    public function testGetFTimeDropsTheHourWhenZero(): void
    {
        $subject = new Folder();

        $subject->time = 65; // 1:05

        self::assertSame('1:05', $subject->get_f_time());
    }

    public function testGetFTimeFormatsHoursMinutesSeconds(): void
    {
        $subject = new Folder();

        $subject->time = 3725; // 1:02:05

        self::assertSame('1:02:05', $subject->get_f_time());
    }

    public function testGetFullnameLabelsAClashingRootFolder(): void
    {
        $subject = new Folder();

        $subject->id   = 9101;
        $subject->name = 'music';

        $this->folderRepository->expects(static::once())
            ->method('getRootDisplayName')
            ->with(9101)
            ->willReturn('music (seafile)');

        self::assertSame('music (seafile)', $subject->get_fullname());
        self::assertSame('music (seafile)', $subject->get_fullname());
    }

    public function testGetFullnameLeavesAChildFolderAlone(): void
    {
        $subject = new Folder();

        $subject->id     = 9102;
        $subject->name   = 'music';
        $subject->parent = 5;

        $this->folderRepository->expects(static::never())->method('getRootDisplayName');

        self::assertSame('music', $subject->get_fullname());
    }

    public function testGetMediasDelegatesWithTheFilterType(): void
    {
        $subject = new Folder();

        $subject->id = 666;

        $this->folderRepository->expects(static::once())
            ->method('getMedias')
            ->with($subject, 'song')
            ->willReturn([]);

        self::assertSame([], $subject->get_medias('song'));
    }

    public function testGetNameByIdReturnsAnEmptyStringWhenUnknown(): void
    {
        $this->folderRepository->expects(static::once())
            ->method('getNameById')
            ->with(666)
            ->willReturn(null);

        self::assertSame('', Folder::get_name_by_id(666));
    }

    public function testGetNameByIdSkipsTheLookupForAnEmptyId(): void
    {
        $this->folderRepository->expects(static::never())
            ->method('getNameById');

        self::assertSame('', Folder::get_name_by_id(0));
    }

    /**
     * WebDAV has no id-based route, so the url is assembled from the ancestor name chain; `path`
     * holds ancestor ids root-first, and getRowsByIds() does not promise to return them in that
     * order, so the result has to be re-sorted against the id list rather than trusted as given.
     */
    public function testGetWebdavLinkAssemblesTheAncestorNameChain(): void
    {
        AmpConfig::set('web_path', 'https://music.example', true);

        $subject = new Folder();

        $subject->id   = 666;
        $subject->name = 'My Album';
        $subject->path = '1,2';

        $this->folderRepository->expects(static::once())
            ->method('getRowsByIds')
            ->with([1, 2])
            ->willReturn([
                ['id' => '2', 'name' => 'Some Artist'],
                ['id' => '1', 'name' => 'Music'],
            ]);

        self::assertSame(
            'https://music.example/webdav/index.php/Music/Some%20Artist/My%20Album',
            $subject->get_webdav_link()
        );
    }

    public function testGetWebdavLinkIsMemoized(): void
    {
        AmpConfig::set('web_path', 'https://music.example', true);

        $subject = new Folder();

        $subject->id   = 1;
        $subject->name = 'Music';

        $this->folderRepository->expects(static::never())
            ->method('getRowsByIds');

        self::assertSame($subject->get_webdav_link(), $subject->get_webdav_link());
    }

    /**
     * A catalog-root folder has no ancestors, so `path` is empty and no lookup is needed at all.
     */
    public function testGetWebdavLinkSkipsTheRepositoryForACatalogRootFolder(): void
    {
        AmpConfig::set('web_path', 'https://music.example', true);

        $subject = new Folder();

        $subject->id   = 1;
        $subject->name = 'Music';

        $this->folderRepository->expects(static::never())
            ->method('getRowsByIds');

        self::assertSame(
            'https://music.example/webdav/index.php/Music',
            $subject->get_webdav_link()
        );
    }

    public function testHasChildrenDelegatesToTheRepository(): void
    {
        $subject = new Folder();

        $subject->id = 666;

        $this->folderRepository->expects(static::once())
            ->method('hasChildren')
            ->with(666)
            ->willReturn(true);

        self::assertTrue($subject->has_children('some-name'));
    }

    public function testMigrateMovesTheMapRows(): void
    {
        $this->folderRepository->expects(static::once())
            ->method('migrateObject')
            ->with('song', 21, 33);

        Folder::migrate('song', 21, 33);
    }

    protected function setUp(): void
    {
        $this->folderRepository = $this->createMock(FolderRepositoryInterface::class);
        $this->dic              = $this->createMock(ContainerInterface::class);

        // some of these methods also call debug_event(), which resolves the logger off the same
        // container, so the mock has to answer for more than the repository
        $logger = $this->createMock(LoggerInterface::class);

        $this->dic->method('get')
            ->willReturnCallback(fn(string $id): object => ($id === FolderRepositoryInterface::class)
                ? $this->folderRepository
                : $logger);

        // the model reaches its repository through the `global $dic` bridge; phpunit.xml sets
        // backupGlobals so the real container is restored after every test
        $GLOBALS['dic'] = $this->dic;
    }

    protected function tearDown(): void
    {
        // AmpConfig is a static store backupGlobals cannot reach, so a web_path set here outlives the test
        AmpConfig::set('web_path', '', true);
    }
}
