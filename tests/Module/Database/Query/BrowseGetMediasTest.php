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

namespace Ampache\Module\Database\Query;

use Ampache\Gui\Browse\ListRenderer\BrowseListRendererLocatorInterface;
use Ampache\Module\Util\AjaxUriRetrieverInterface;
use Ampache\Repository\Model\LibraryItemEnum;
use PHPUnit\Framework\TestCase;

class BrowseGetMediasTest extends TestCase
{
    // a private list sitting in a browse must not unroll for whoever queues, plays, saves or zips that browse
    public function testARowThatIsNotAMediaAlbumDiskOrArtistIsLeftOut(): void
    {
        $browse = $this->subject('playlist');
        $browse->save_objects([4, 5]);

        self::assertSame([], $browse->get_medias());
    }

    public function testASearchSavesBareIdsThatTakeTheTypeOfTheBrowse(): void
    {
        $browse = $this->subject('song');
        $browse->save_objects([12, 34]);

        self::assertSame(
            [
                ['object_type' => LibraryItemEnum::SONG, 'object_id' => 12],
                ['object_type' => LibraryItemEnum::SONG, 'object_id' => 34],
            ],
            $browse->get_medias()
        );
    }

    // a smartlist's page saves shaped rows, and the type comes back from the session as an enum or as its string
    public function testAShapedRowKeepsItsOwnType(): void
    {
        $browse = $this->subject('smartplaylist');
        $browse->save_objects([
            ['object_type' => 'song', 'object_id' => 12],
            ['object_type' => LibraryItemEnum::SONG, 'object_id' => 7],
            ['object_type' => 'playlist', 'object_id' => 4],
        ]);

        self::assertSame(
            [
                ['object_type' => LibraryItemEnum::SONG, 'object_id' => 12],
                ['object_type' => LibraryItemEnum::SONG, 'object_id' => 7],
            ],
            $browse->get_medias()
        );
    }

    // a video search is zipped by the batch download, its ids stay videos
    public function testAVideoSearchKeepsItsVideos(): void
    {
        $browse = $this->subject('video');
        $browse->save_objects([5]);

        self::assertSame([['object_type' => LibraryItemEnum::VIDEO, 'object_id' => 5]], $browse->get_medias());
    }

    private function subject(string $type): Browse
    {
        // uncached on purpose: the saved list then lives on the object, a unit test has no tmp_browse table
        $browse = new Browse(
            $this->createStub(AjaxUriRetrieverInterface::class),
            $this->createStub(BrowseListRendererLocatorInterface::class),
            0,
            false
        );
        $browse->set_type($type);

        return $browse;
    }
}
