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
use Ampache\Repository\PlaylistFolderRepositoryInterface;
use Ampache\Repository\PodcastRepositoryInterface;
use Ampache\Repository\SongRepositoryInterface;

/**
 * A list of saved queues carries the count and md5, one queue carries its contents and neither.
 */
class PlayQueueOutputTest extends MockeryTestCase
{
    public function testJsonListHasTheCountAndNoContents(): void
    {
        $decoded = json_decode($this->json()->play_queues($this->queues()), true);

        self::assertSame(2, $decoded['total_count']);
        self::assertSame(['7', '3'], array_column($decoded['play_queue'], 'id'));
        self::assertSame([3, 1], array_column($decoded['play_queue'], 'items'));
        self::assertSame(['web', 'phone'], array_column($decoded['play_queue'], 'client'));
        self::assertArrayNotHasKey('contents', $decoded['play_queue'][0]);
        self::assertNull($decoded['play_queue'][1]['name']);
    }

    public function testJsonSingleIsFlatWithStringIdsAndTheCurrentFlag(): void
    {
        $decoded = json_decode($this->json()->play_queues([$this->withContents()], false), true);

        self::assertArrayNotHasKey('total_count', $decoded);
        self::assertSame(['7', 'web', 2, 40], [$decoded['id'], $decoded['client'], $decoded['current_track'], $decoded['current_time']]);
        self::assertSame(['10', '20'], array_column($decoded['contents'], 'id'));
        self::assertSame([false, true], array_column($decoded['contents'], 'current'));
    }

    public function testXmlListAndSingle(): void
    {
        $list   = $this->xml()->play_queues($this->queues());
        $single = $this->xml()->play_queues([$this->withContents()], list: false);

        self::assertStringContainsString('<total_count>2</total_count>', $list);
        self::assertStringContainsString('<play_queue id="7">', $list);
        self::assertStringNotContainsString('<contents', $list);
        self::assertStringNotContainsString('total_count', $single);
        self::assertStringContainsString('<current_track>2</current_track>', $single);
        self::assertStringContainsString('<contents track="2">', $single);
        self::assertStringContainsString('<current>1</current>', $single);
    }

    private function json(): Json8_Data
    {
        return new Json8_Data(...$this->repositories());
    }

    /**
     * @return list<array{client: string, name: null|string, time: int, count: int}>
     */
    private function queues(): array
    {
        return [
            ['id' => 7, 'client' => 'web', 'name' => 'Road trip', 'time' => 200, 'count' => 3],
            ['id' => 3, 'client' => 'phone', 'name' => null, 'time' => 100, 'count' => 1],
        ];
    }

    /**
     * @return array<string, object>
     */
    private function repositories(): array
    {
        return [
            $this->mock(AlbumRepositoryInterface::class),
            $this->mock(BookmarkRepositoryInterface::class),
            $this->mock(LabelRepositoryInterface::class),
            $this->mock(LicenseRepositoryInterface::class),
            $this->mock(PlaylistFolderRepositoryInterface::class),
            $this->mock(PodcastRepositoryInterface::class),
            $this->mock(SongRepositoryInterface::class),
            $this->mock(ApiChildRepositoryInterface::class),
        ];
    }

    /**
     * @return array{client: string, name: null|string, time: int, count: int, current_track: int, current_time: int, contents: list<array{track: int, object_type: string, id: int}>}
     */
    private function withContents(): array
    {
        return [
            'id' => 7,
            'client' => 'web',
            'name' => 'Road trip',
            'time' => 200,
            'count' => 2,
            'current_track' => 2,
            'current_time' => 40,
            'contents' => [
                ['track' => 1, 'object_type' => 'song', 'id' => 10],
                ['track' => 2, 'object_type' => 'video', 'id' => 20],
            ],
        ];
    }

    private function xml(): Xml8_Data
    {
        return new Xml8_Data(...$this->repositories());
    }
}
