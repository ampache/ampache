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

use Ampache\Module\Database\DatabaseConnectionInterface;
use Ampache\Repository\Model\LibraryItemEnum;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LowRatedSongFilterTest extends TestCase
{
    /** @return array<string, array{0: mixed, 1: ?int}> */
    public static function thresholdProvider(): array
    {
        return [
            'blank is off' => ['', null],
            'null is off' => [null, null],
            'text is off' => ['abc', null],
            'negative is off' => ['-1', null],
            'zero is off' => ['0', null],
            'int zero is off' => [0, null],
            'one' => ['1', 1],
            'padded' => [' 2 ', 2],
            'clamped to five stars' => ['9', 5],
        ];
    }

    /**
     * @param list<int> $ids
     * @return array<int, array{object_type: LibraryItemEnum, object_id: int}>
     */
    private static function songs(array $ids): array
    {
        return array_map(
            static fn(int $id): array => ['object_type' => LibraryItemEnum::SONG, 'object_id' => $id],
            $ids
        );
    }

    public function testFilterDropsTheSongsRatedAtOrBelowTheThreshold(): void
    {
        $result = $this->subject([1 => 5, 2 => 1, 3 => 2, 4 => 3])->filter(self::songs([1, 2, 3, 4]), 7, 2);

        self::assertSame([1, 4], array_column($result, 'object_id'));
    }

    public function testFilterIgnoresAnAnonymousUser(): void
    {
        $medias = self::songs([1, 2]);

        self::assertSame($medias, $this->subject([1 => 1], 0)->filter($medias, -1, 1));
    }

    public function testFilterKeepsTheWholeListWhenEverySongWouldBeSkipped(): void
    {
        $medias = self::songs([1, 2]);

        self::assertSame($medias, $this->subject([1 => 1, 2 => 1])->filter($medias, 7, 1));
    }

    public function testFilterKeepsUnratedSongs(): void
    {
        $result = $this->subject([1 => 4, 3 => 1])->filter(self::songs([1, 2, 3]), 7, 1);

        self::assertSame([1, 2], array_column($result, 'object_id'));
    }

    public function testFilterSkipsTheQueryForAnEmptyList(): void
    {
        self::assertSame([], $this->subject([], 0)->filter([], 7, 1));
    }

    #[DataProvider('thresholdProvider')]
    public function testThresholdFromReadsThePreference(mixed $setting, ?int $expected): void
    {
        self::assertSame($expected, $this->subject([], 0)->thresholdFrom($setting));
    }

    /** @param array<int, int> $ratings song id => stars */
    private function subject(array $ratings, int $expectedQueries = 1): LowRatedSongFilter
    {
        $rows = [];
        foreach ($ratings as $id => $stars) {
            $rows[] = ['object_id' => $id, 'rating' => $stars];
        }

        $statement = $this->createMock(PDOStatement::class);
        $statement->method('fetch')->willReturnOnConsecutiveCalls(...[...$rows, false]);

        $connection = $this->createMock(DatabaseConnectionInterface::class);
        $connection->expects($this->exactly($expectedQueries))->method('query')->willReturn($statement);

        return new LowRatedSongFilter($connection);
    }
}
