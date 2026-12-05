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
 * The last play and skip rules on albums, disks and artists date an item by its own streams, its songs, or both,
 * count only the searching user's history, and list an item that was never played for the "is not" forms.
 */
class LastPlaySkipRuleDatabaseTest extends SearchDatabaseTestCase
{
    private const int DAYS = 20;

    /**
     * @var array<string, array{album: ?int, song: ?int, skip: ?int, artist: ?int, user: int}> days ago of each history row, and whose it is
     */
    private const array ITEMS = [
        'recent' => ['album' => 5, 'song' => 30, 'skip' => 3, 'artist' => 5, 'user' => 2],
        'old' => ['album' => 40, 'song' => 40, 'skip' => 40, 'artist' => 40, 'user' => 2],
        'never' => ['album' => null, 'song' => null, 'skip' => null, 'artist' => null, 'user' => 2],
        'other' => ['album' => 1, 'song' => 1, 'skip' => 1, 'artist' => 1, 'user' => 99],
    ];

    private const array RULES = ['last_play_album', 'last_play_artist', 'last_play_song', 'last_skip_album', 'last_skip_artist', 'last_skip_song', 'last_play_or_skip_album', 'last_play_or_skip_artist', 'last_play_or_skip_song'];

    /** @var array<string, array<string, int>> ids by type and label */
    private static array $ids = [];

    /**
     * @return array<string, array{string, string, string, list<string>}> type, rule, operator, expected labels
     */
    public static function cases(): array
    {
        $cases = [];
        foreach (['album', 'album_disk', 'artist', 'song'] as $type) {
            foreach (self::RULES as $rule) {
                preg_match('/^(last_play_or_skip|last_play|last_skip)_(album|artist|song)$/', $rule, $parts);
                if ($type === 'song' && $parts[2] === 'song') {
                    continue;
                }

                foreach (['lt', 'gt', 'notlt', 'notgt'] as $operator) {
                    $cases[sprintf('%s %s %s', $type, $rule, $operator)] = [$type, $rule, $operator, self::expected($type, $parts[1], $parts[2], $operator)];
                }
            }
        }

        return $cases;
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $now     = time();
        $n       = 0;
        foreach (self::ITEMS as $label => $item) {
            $artist = self::insert('artist', ['name' => $label]);
            $album  = self::insert('album', ['name' => $label, 'album_artist' => $artist, 'catalog' => $catalog]);
            $disk   = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => $catalog]);
            $song   = self::insert('song', ['file' => '/' . $label . '.mp3', 'catalog' => $catalog, 'album' => $album, 'album_disk' => $disk, 'artist' => $artist, 'title' => $label, 'enabled' => 1]);
            self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $song, 'object_type' => 'song']);
            self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $album, 'object_type' => 'album']);
            self::insert('album_map', ['album_id' => $album, 'object_id' => $artist, 'object_type' => 'album']);
            self::insert('album_map', ['album_id' => $album, 'object_id' => $artist, 'object_type' => 'song']);
            self::$ids['album'][$label]      = $album;
            self::$ids['album_disk'][$label] = $disk;
            self::$ids['artist'][$label]     = $artist;
            self::$ids['song'][$label]       = $song;

            $rows = [
                ['album', $album, 'stream', $item['album']],
                ['song', $song, 'stream', $item['song']],
                ['song', $song, 'skip', $item['skip']],
                ['artist', $artist, 'stream', $item['artist']],
            ];
            foreach ($rows as [$type, $id, $countType, $days]) {
                if ($days === null) {
                    continue;
                }

                self::insert('object_count', ['object_type' => $type, 'object_id' => $id, 'date' => $now - ($days * 86400) - (++$n), 'user' => $item['user'], 'agent' => 'test', 'count_type' => $countType]);
            }
        }
    }

    /**
     * @return list<string>
     */
    private static function expected(string $type, string $family, string $level, string $operator): array
    {
        $labels = [];
        foreach (self::ITEMS as $label => $item) {
            if ($item['user'] !== 2) {
                $days = null;
            } else {
                $own  = ($level === 'song') ? $item['song'] : $item[$level];
                $days = match ($family) {
                    'last_play' => $own,
                    'last_skip' => $item['skip'],
                    default => self::newest([$item['skip'], ($level === 'song' || $level === 'album' || $level === 'artist') ? $item['song'] : null]),
                };
            }

            $matches = match ($operator) {
                'lt' => $days !== null && $days > self::DAYS,
                'gt' => $days !== null && $days < self::DAYS,
                'notlt' => $days === null || $days <= self::DAYS,
                default => $days === null || $days >= self::DAYS,
            };
            if ($matches) {
                $labels[] = $label;
            }
        }

        return $labels;
    }

    /**
     * @param list<?int> $days
     */
    private static function newest(array $days): ?int
    {
        $days = array_filter($days, static fn(?int $day): bool => $day !== null);

        return ($days === []) ? null : min($days);
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('cases')]
    public function testTheRuleDatesTheItemByTheHistoryItNames(string $type, string $rule, string $operator, array $expected): void
    {
        $got = array_values(array_unique($this->search($type, $rule, $operator, (string) self::DAYS)));

        $this->assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$ids[$type][$label], $expected), $got);
    }
}
