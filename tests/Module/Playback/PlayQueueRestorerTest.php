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

namespace Ampache\Module\Playback;

use Ampache\Module\Database\Exception\QueryFailedException;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserPlaylistRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PlayQueueRestorerTest extends TestCase
{
    private Tmp_Playlist&MockObject $playlist;
    private UserPlaylistRepositoryInterface&MockObject $repository;
    private PlayQueueRestorer $subject;
    private User&MockObject $user;

    public function testRestoreDoesNothingBeforeTheQueueTableExists(): void
    {
        $this->repository->method('getLatestClient')->willThrowException(new QueryFailedException());
        $this->user->expects($this->never())->method('getPlaylist');

        self::assertFalse($this->subject->restore($this->user));
    }

    public function testRestoreDoesNothingWithoutASavedQueue(): void
    {
        $this->repository->method('getLatestClient')->willReturn('');
        $this->user->expects($this->never())->method('getPlaylist');

        self::assertFalse($this->subject->restore($this->user));
    }

    public function testRestoreFillsAnEmptyQueueAndReportsAResumePoint(): void
    {
        $this->repository->method('getLatestClient')->willReturn('Ampache Web');
        $this->playlist->method('has_items')->willReturn(false);
        $this->repository->method('getQueueItems')->willReturn([
            ['object_type' => 'song', 'object_id' => '5', 'random_type' => null, 'current_track' => '0'],
            ['object_type' => 'random', 'object_id' => '2', 'random_type' => 'album', 'current_track' => '1'],
            ['object_type' => 'podcast_episode', 'object_id' => '7', 'random_type' => null, 'current_track' => '0'],
        ]);

        $added = [];
        $this->playlist->method('add_object')->willReturnCallback(static function (int $id, LibraryItemEnum $type) use (&$added): bool {
            $added[] = [$type->value, $id];

            return true;
        });

        $this->playlist->expects($this->once())->method('add_random')->with('album', 2);

        self::assertTrue($this->subject->restore($this->user));
        self::assertSame([['song', 5], ['podcast_episode', 7]], $added);
    }

    public function testRestoreLeavesAQueueThatAlreadyHasItems(): void
    {
        $this->repository->method('getLatestClient')->willReturn('Ampache Web');
        $this->playlist->method('has_items')->willReturn(true);
        $this->playlist->expects($this->never())->method('add_object');

        self::assertFalse($this->subject->restore($this->user));
    }

    public function testRestoreSkipsAGuest(): void
    {
        $guest = $this->createMock(User::class);
        $guest->method('getId')->willReturn(-1);
        $this->repository->expects($this->never())->method('getLatestClient');

        self::assertFalse($this->subject->restore($guest));
    }

    protected function setUp(): void
    {
        $this->repository = $this->createMock(UserPlaylistRepositoryInterface::class);
        $this->playlist   = $this->createMock(Tmp_Playlist::class);
        $this->user       = $this->createMock(User::class);
        $this->user->method('getId')->willReturn(3);
        $this->user->method('getPlaylist')->willReturn($this->playlist);

        $this->subject = new PlayQueueRestorer($this->repository);
    }
}
