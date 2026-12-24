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

namespace Ampache\Module\Api;

use Ampache\MockeryTestCase;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\ApiChildRepositoryInterface;
use Ampache\Repository\BookmarkRepositoryInterface;
use Ampache\Repository\LabelRepositoryInterface;
use Ampache\Repository\LicenseRepositoryInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\PlaylistFolderRepositoryInterface;
use Ampache\Repository\PodcastRepositoryInterface;
use Ampache\Repository\SongRepositoryInterface;

/**
 * playlist_generate and stats (filter=flagged) already compute the real, filtered result count and hand it
 * in via setCount()/set_count(); total_count must reflect that instead of the cached catalog-wide shortcut
 * (ampache/ampache#3220). An empty object list keeps every per-object renderer a no-op, so this stays DB-free.
 */
class Xml8DataTotalCountTest extends MockeryTestCase
{
    public function testAnEmptyListCarriesTheCountAndMd5ButNoTypeDoesNot(): void
    {
        $list  = Xml8_Data::empty('song');
        $users = Xml8_Data::empty('user');

        self::assertStringContainsString('<total_count>0</total_count>', $list);
        self::assertStringContainsString('<md5>' . md5(serialize([])) . '</md5>', $list);
        self::assertStringContainsString('<total_count>0</total_count>', $users);
        self::assertStringNotContainsString('total_count', Xml8_Data::empty());
    }

    public function testAPreferenceListCarriesTheCountAndASingleOneDoesNot(): void
    {
        $items = [['id' => 1, 'name' => 'a', 'value' => 'x'], ['id' => 2, 'name' => 'b', 'value' => 'y']];

        $list   = Api::object_array($items, 'preference', '', true);
        $single = Api::object_array([$items[0]], 'preference', 'preference');

        self::assertStringContainsString('<total_count>2</total_count>', $list);
        self::assertStringContainsString('<md5>' . md5(serialize($items)) . '</md5>', $list);
        self::assertStringNotContainsString('total_count', $single);
    }

    public function testBookmarksHonorLimitAndOffsetButReportTheWholeResult(): void
    {
        $bookmarks = $this->mock(BookmarkRepositoryInterface::class);
        $bookmarks->shouldReceive('findById')->with(5)->once()->andReturn(null);
        $bookmarks->shouldReceive('findById')->with(4)->never();
        $bookmarks->shouldReceive('findById')->with(6)->never();
        $subject = new Xml8_Data(
            $this->mock(AlbumRepositoryInterface::class),
            $bookmarks,
            $this->mock(LabelRepositoryInterface::class),
            $this->mock(LicenseRepositoryInterface::class),
            $this->mock(PlaylistFolderRepositoryInterface::class),
            $this->mock(PodcastRepositoryInterface::class),
            $this->mock(SongRepositoryInterface::class),
            $this->mock(ApiChildRepositoryInterface::class),
        );
        $subject->set_offset(1);
        $subject->set_limit(1);

        $xml = $subject->bookmarks([4, 5, 6], 'some-auth');

        self::assertStringContainsString('<total_count>3</total_count>', $xml);
    }

    public function testBookmarksListCarriesTheCountAndMd5ButASingleDoesNot(): void
    {
        $bookmarks = $this->mock(BookmarkRepositoryInterface::class);
        $bookmarks->shouldReceive('findById')->andReturn(null);
        $subject = new Xml8_Data(
            $this->mock(AlbumRepositoryInterface::class),
            $bookmarks,
            $this->mock(LabelRepositoryInterface::class),
            $this->mock(LicenseRepositoryInterface::class),
            $this->mock(PlaylistFolderRepositoryInterface::class),
            $this->mock(PodcastRepositoryInterface::class),
            $this->mock(SongRepositoryInterface::class),
            $this->mock(ApiChildRepositoryInterface::class),
        );

        $list   = $subject->bookmarks([4, 5], 'some-auth');
        $single = $subject->bookmarks([4], 'some-auth', false, false);

        self::assertStringContainsString('<total_count>2</total_count>', $list);
        self::assertStringContainsString('<md5>' . md5(serialize([4, 5])) . '</md5>', $list);
        self::assertStringNotContainsString('total_count', $single);
        self::assertStringNotContainsString('<md5>', $single);
    }

    public function testDeletedCarriesTheCountAndMd5(): void
    {
        $xml = $this->buildSubject()->deleted('song', []);

        self::assertStringContainsString('<total_count>0</total_count>', $xml);
        self::assertStringContainsString('<md5>' . md5(serialize([])) . '</md5>', $xml);
    }

    public function testIndexesReportsTheExplicitCountInsteadOfTheCatalogShortcut(): void
    {
        $subject  = $this->buildSubject();
        $user     = $this->mock(User::class);
        $user->id = 1;

        $subject->set_count(3);

        $xml = $subject->indexes([], 'song', $user, 'some-auth');

        self::assertStringContainsString('<total_count>3</total_count>', $xml);
    }

    public function testIndexReportsTheWholeResultBesideThePagedIds(): void
    {
        $subject = new Json8_Data(
            $this->mock(AlbumRepositoryInterface::class),
            $this->mock(BookmarkRepositoryInterface::class),
            $this->mock(LabelRepositoryInterface::class),
            $this->mock(LicenseRepositoryInterface::class),
            $this->mock(PlaylistFolderRepositoryInterface::class),
            $this->mock(PodcastRepositoryInterface::class),
            $this->mock(SongRepositoryInterface::class),
            $this->mock(ApiChildRepositoryInterface::class),
        );
        $subject->set_limit(2);

        $json = json_decode($subject->index([4, 5, 6], 'song', $this->mock(User::class)), true);

        self::assertSame(3, $json['total_count']);
        self::assertSame(md5(serialize([4, 5, 6])), $json['md5']);
        self::assertSame(['4', '5'], $json['song']);
    }

    public function testListReportsTheSizeOfTheResultNotTheLibrary(): void
    {
        $subject  = $this->buildSubject();
        $user     = $this->mock(User::class);
        $user->id = 1;

        $xml = $subject->songs([], $user, 'some-auth');

        self::assertStringContainsString('<total_count>0</total_count>', $xml);
    }

    public function testNowPlayingReportsTheWholeListBesideThePage(): void
    {
        $subject = $this->buildSubject();
        $subject->set_count(3);

        self::assertStringContainsString('<total_count>3</total_count>', $subject->now_playing([]));
    }

    public function testNowPlayingReportsTheWholeListBesideThePageInJson(): void
    {
        $subject = new Json8_Data(
            $this->mock(AlbumRepositoryInterface::class),
            $this->mock(BookmarkRepositoryInterface::class),
            $this->mock(LabelRepositoryInterface::class),
            $this->mock(LicenseRepositoryInterface::class),
            $this->mock(PlaylistFolderRepositoryInterface::class),
            $this->mock(PodcastRepositoryInterface::class),
            $this->mock(SongRepositoryInterface::class),
            $this->mock(ApiChildRepositoryInterface::class),
        );
        $subject->set_count(3);

        self::assertSame(3, json_decode($subject->now_playing([]), true)['total_count']);
    }

    public function testSongsReportsTheExplicitCountInsteadOfTheCatalogShortcut(): void
    {
        $subject  = $this->buildSubject();
        $user     = $this->mock(User::class);
        $user->id = 1;

        $subject->set_count(3);

        $xml = $subject->songs([], $user, 'some-auth');

        self::assertStringContainsString('<total_count>3</total_count>', $xml);
    }

    private function buildSubject(): Xml8_Data
    {
        return new Xml8_Data(
            $this->mock(AlbumRepositoryInterface::class),
            $this->mock(BookmarkRepositoryInterface::class),
            $this->mock(LabelRepositoryInterface::class),
            $this->mock(LicenseRepositoryInterface::class),
            $this->mock(PlaylistFolderRepositoryInterface::class),
            $this->mock(PodcastRepositoryInterface::class),
            $this->mock(SongRepositoryInterface::class),
            $this->mock(ApiChildRepositoryInterface::class),
        );
    }
}
