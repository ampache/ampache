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
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A negative `limit` or `offset` reaches `array_slice()`, which reads it as "from the end of the list": `limit=-5`
 * dropped the last five items and `offset=-1` returned only the last one. Both now behave as if not sent.
 */
class OutputWindowClampTest extends MockeryTestCase
{
    /**
     * @return array<string, array{0: int|string, 1: int|string, 2: list<string>}>
     */
    public static function windowProvider(): array
    {
        return [
            'nothing set' => [0, 0, ['1', '2', '3', '4']],
            'a page' => [2, 1, ['2', '3']],
            'negative limit' => [-2, 0, ['1', '2', '3', '4']],
            'negative offset' => [0, -1, ['1', '2', '3', '4']],
            'both negative' => ['-5', '-3', ['1', '2', '3', '4']],
            'negative limit with a real offset' => [-1, 1, ['2', '3', '4']],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('windowProvider')]
    public function testJson8WindowIgnoresNegativeValues(int|string $limit, int|string $offset, array $expected): void
    {
        $subject = new Json8_Data(...$this->repositories());
        $subject->set_limit($limit);
        $subject->set_offset($offset);

        $decoded = json_decode($subject->deleted('video', $this->rows()), true);

        self::assertSame($expected, array_column($decoded['deleted_video'], 'id'));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('windowProvider')]
    public function testXml8WindowIgnoresNegativeValues(int|string $limit, int|string $offset, array $expected): void
    {
        $subject = new Xml8_Data(...$this->repositories());
        $subject->set_limit($limit);
        $subject->set_offset($offset);

        preg_match_all('/<deleted_video id="(\d+)"/', $subject->deleted('video', $this->rows()), $found);

        self::assertSame($expected, $found[1]);
    }

    /**
     * @return array<int, object>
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
     * @return list<array{id: int, addition_time: int, delete_time: int, title: string, file: string, catalog: int, total_count: int, total_skip: int}>
     */
    private function rows(): array
    {
        $rows = [];
        foreach ([1, 2, 3, 4] as $id) {
            $rows[] = ['id' => $id, 'addition_time' => 1, 'delete_time' => 2, 'title' => 'v' . $id, 'file' => '/f' . $id, 'catalog' => 1, 'total_count' => 0, 'total_skip' => 0];
        }

        return $rows;
    }
}
