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

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The play history rules of a song search. A song nobody played has no history rows, and still has played, skipped
 * and played-or-skipped counts of 0 that a numeric operator has to see.
 */
class SongPlayHistoryDatabaseTest extends SearchDatabaseTestCase
{
    private const int OTHER_USER = 99;

    /**
     * @var array<string, array{streams: int[], skips: int[], other: int[]}> days ago of this user's streams and skips, and of another user's streams
     */
    private const array SONGS = [
        'never' => ['streams' => [], 'skips' => [], 'other' => []],
        'once' => ['streams' => [3], 'skips' => [], 'other' => []],
        'thrice' => ['streams' => [1, 2, 40], 'skips' => [], 'other' => []],
        'skipped' => ['streams' => [], 'skips' => [4, 50], 'other' => []],
        'both' => ['streams' => [60, 61], 'skips' => [2], 'other' => []],
        'others' => ['streams' => [], 'skips' => [], 'other' => [1, 1, 2, 3, 4]],
        'oldplay' => ['streams' => [30], 'skips' => [], 'other' => []],
    ];
    private const int USER = 2;

    /** @var array<string, int> song ids by label */
    private static array $songs = [];

    /**
     * @return array<string, array{string, string, int}> rule, operator, input
     */
    public static function counts(): array
    {
        $cases = [];
        foreach (['myplayed_times', 'myskipped_times', 'myplayed_or_skipped_times'] as $rule) {
            foreach (['gte', 'lte', 'equal', 'ne', 'gt', 'lt'] as $operator) {
                foreach ([0, 1, 2] as $input) {
                    $cases[sprintf('%s %s %d', $rule, $operator, $input)] = [$rule, $operator, $input];
                }
            }
        }

        return $cases;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function historyRules(): array
    {
        return ['last_play' => ['last_play'], 'last_skip' => ['last_skip'], 'last_play_or_skip' => ['last_play_or_skip']];
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $artist  = self::insert('artist', ['name' => 'Artist']);
        $album   = self::insert('album', ['name' => 'Album', 'album_artist' => $artist, 'catalog' => $catalog]);
        $date    = 0;
        foreach (self::SONGS as $label => $data) {
            $song = self::insert('song', ['file' => '/' . $label . '.mp3', 'catalog' => $catalog, 'album' => $album, 'artist' => $artist, 'title' => $label, 'enabled' => 1]);
            foreach ([['stream', self::USER, $data['streams']], ['skip', self::USER, $data['skips']], ['stream', self::OTHER_USER, $data['other']]] as [$countType, $user, $days]) {
                foreach ($days as $daysAgo) {
                    self::insert('object_count', ['object_type' => 'song', 'object_id' => $song, 'date' => time() - ($daysAgo * 86400) - (++$date), 'user' => $user, 'agent' => 'test', 'count_type' => $countType]);
                }
            }

            self::$songs[$label] = $song;
        }
    }

    #[DataProvider('counts')]
    public function testACountRuleSeesASongNobodyPlayed(string $rule, string $operator, int $input): void
    {
        $expected = [];
        foreach (self::SONGS as $label => $data) {
            $count = match ($rule) {
                'myplayed_times' => count($data['streams']),
                'myskipped_times' => count($data['skips']),
                default => count($data['streams']) + count($data['skips']),
            };
            $holds = match ($operator) {
                'gte' => $count >= $input,
                'lte' => $count <= $input,
                'equal' => $count === $input,
                'ne' => $count !== $input,
                'gt' => $count > $input,
                default => $count < $input,
            };
            if ($holds) {
                $expected[] = self::$songs[$label];
            }
        }

        $this->assertEqualsCanonicalizing($expected, array_values(array_unique($this->search('song', $rule, $operator, (string) $input))));
    }

    #[DataProvider('historyRules')]
    public function testDaysOperatorsAreComplements(string $rule): void
    {
        foreach ([['lt', 'notlt'], ['gt', 'notgt']] as [$positive, $negative]) {
            $yes = array_values(array_unique($this->search('song', $rule, $positive, '10')));
            $no  = array_values(array_unique($this->search('song', $rule, $negative, '10')));

            $this->assertSame([], array_values(array_intersect($yes, $no)), $rule . ' ' . $positive);
            $this->assertEqualsCanonicalizing(array_values(self::$songs), array_merge($yes, $no), $rule . ' ' . $positive . ' and ' . $negative . ' must cover every song');
        }
    }

    #[DataProvider('historyRules')]
    public function testDaysOperatorsUseTheLastDate(string $rule): void
    {
        foreach (['lt', 'gt', 'notlt', 'notgt'] as $operator) {
            $expected = [];
            foreach (self::SONGS as $label => $data) {
                $dates = match ($rule) {
                    'last_play' => $data['streams'],
                    'last_skip' => $data['skips'],
                    default => [...$data['streams'], ...$data['skips']],
                };
                // the newest event is the smallest number of days ago
                $last  = ($dates === []) ? null : min($dates);
                $older = $last !== null && $last > 10;
                $newer = $last !== null && $last < 10;
                $holds = match ($operator) {
                    'lt' => $older,
                    'gt' => $newer,
                    'notlt' => !$older,
                    default => !$newer,
                };
                if ($holds) {
                    $expected[] = self::$songs[$label];
                }
            }

            $this->assertEqualsCanonicalizing($expected, array_values(array_unique($this->search('song', $rule, $operator, '10'))), $rule . ' ' . $operator);
        }
    }

    #[DataProvider('historyRules')]
    public function testPlayedByMeIsAnswerForTheCurrentUserOnly(string $rule): void
    {
        $played = array_values(array_unique($this->search('song', 'myplayed', 'true', '1')));
        $not    = array_values(array_unique($this->search('song', 'myplayed', 'false', '0')));

        $expectedPlayed = [];
        foreach (self::SONGS as $label => $data) {
            if ($data['streams'] !== []) {
                $expectedPlayed[] = self::$songs[$label];
            }
        }

        $this->assertEqualsCanonicalizing($expectedPlayed, $played);
        $this->assertEqualsCanonicalizing(array_values(self::$songs), array_merge($played, $not));
        $this->assertSame([], array_intersect($played, $not));
    }
}
