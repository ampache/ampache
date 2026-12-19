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
 * The song rules that read a plain `song` column, `song_data` or a date: three songs, a disabled one and an orphan.
 */
class SongColumnRuleDatabaseTest extends SearchDatabaseTestCase
{
    private const int DAY = 86400;

    /** @var array<string, int> song ids by label */
    private static array $songs = [];

    /**
     * @return array<string, array{string, string, string, string[]}> rule, operator, input, expected labels
     */
    public static function rules(): array
    {
        return [
            'composer contains' => ['composer', 'contain', 'ach', ['a']],
            'composer is not' => ['composer', 'not equal', 'Bach', ['b', 'c', 'o']],
            'composer starts with' => ['composer', 'start', 'Moz', ['b']],
            'track is' => ['track', 'equal', '2', ['b']],
            'track at least' => ['track', 'gte', '2', ['b', 'c']],
            'year before' => ['year', 'lt', '2000', ['a', 'o']],
            'year is not' => ['year', 'ne', '2000', ['a', 'c', 'o']],
            'time in minutes at least' => ['time', 'gte', '4', ['b', 'c']],
            'time in minutes before' => ['time', 'lt', '4', ['a', 'o']],
            'bpm at least' => ['bpm', 'gte', '120', ['b', 'c']],
            'bpm before' => ['bpm', 'lt', '120', ['a']],
            'bitrate at least' => ['bitrate', 'gte', '256', ['b', 'c']],
            'bitrate is' => ['bitrate', 'equal', '128', ['a']],
            'file contains' => ['file', 'contain', '/b.', ['b']],
            'file is not' => ['file', 'not equal', '/a.mp3', ['b', 'c', 'o']],
            'file ends with' => ['file', 'end', 'c.mp3', ['c']],
            'played is true' => ['played', 'true', '1', ['b']],
            'played is false' => ['played', 'false', '0', ['a', 'c', 'o']],
            'enabled is true' => ['enabled', 'true', '1', ['a', 'b', 'c', 'o']],
            'enabled is false finds nothing as disabled songs are hidden' => ['enabled', 'false', '0', []],
            'added after' => ['added', 'gt', '2021-06-01', ['c']],
            'added before' => ['added', 'lt', '2021-06-01', ['a', 'b', 'o']],
            'updated after' => ['updated', 'gt', '2021-06-01', ['c']],
            'updated before' => ['updated', 'lt', '2021-06-01', ['a', 'b', 'o']],
            'added within the last days' => ['days_added', 'gt', '5', ['c']],
            'added more than days ago' => ['days_added', 'lt', '5', ['a', 'b', 'o']],
            'updated within the last days' => ['days_updated', 'gt', '5', ['c']],
            'mbid is' => ['mbid', 'equal', 'mbid-b', ['b']],
            'mbid is empty' => ['mbid', 'equal', '', ['c', 'o']],
            'album mbid is' => ['mbid_album', 'equal', 'album-a', ['a']],
            'has a waveform' => ['waveform', 'true', '1', ['b']],
            'has no waveform' => ['waveform', 'false', '0', ['a', 'c', 'o']],
            'orphaned album' => ['orphaned_album', 'true', '1', ['o']],
            'recent added' => ['recent_added', 'add', '2', ['c', 'b']],
            'none matches every song' => ['none', 'true', '1', ['a', 'b', 'c', 'o']],
            'id is' => ['id', 'equal', '@a', ['a']],
        ];
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $now     = time();
        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $rows    = [
            'a' => ['composer' => 'Bach', 'track' => 1, 'year' => 1990, 'time' => 120, 'bpm' => 90, 'bitrate' => 128000, 'played' => 0, 'added' => strtotime('2020-01-01'), 'updated' => strtotime('2020-01-01'), 'mbid' => 'mbid-a', 'album_mbid' => 'album-a', 'waveform' => null],
            'b' => ['composer' => 'Mozart', 'track' => 2, 'year' => 2000, 'time' => 240, 'bpm' => 120, 'bitrate' => 256000, 'played' => 1, 'added' => strtotime('2021-01-01'), 'updated' => strtotime('2021-01-01'), 'mbid' => 'mbid-b', 'album_mbid' => 'album-b', 'waveform' => 'wave'],
            'c' => ['composer' => 'Handel', 'track' => 3, 'year' => 2010, 'time' => 360, 'bpm' => 150, 'bitrate' => 320000, 'played' => 0, 'added' => $now - self::DAY, 'updated' => $now - self::DAY, 'mbid' => null, 'album_mbid' => 'album-c', 'waveform' => null],
        ];

        foreach ($rows as $label => $row) {
            $artist = self::insert('artist', ['name' => 'Artist ' . $label]);
            $album  = self::insert('album', ['name' => 'Album ' . $label, 'album_artist' => $artist, 'catalog' => $catalog, 'mbid' => $row['album_mbid'], 'enabled' => 1]);
            $song   = self::insert('song', [
                'file' => '/' . $label . '.mp3',
                'catalog' => $catalog,
                'album' => $album,
                'artist' => $artist,
                'title' => $label,
                'composer' => $row['composer'],
                'track' => $row['track'],
                'year' => $row['year'],
                'time' => $row['time'],
                'bitrate' => $row['bitrate'],
                'played' => $row['played'],
                'enabled' => 1,
                'mbid' => $row['mbid'],
                'addition_time' => $row['added'],
                'update_time' => $row['updated'],
            ]);
            self::insert('song_data', ['song_id' => $song, 'bpm' => $row['bpm'], 'waveform' => $row['waveform']]);
            self::$songs[$label] = $song;
        }

        $artist           = self::insert('artist', ['name' => 'Artist o']);
        self::$songs['o'] = self::insert('song', ['file' => '/o.mp3', 'catalog' => $catalog, 'album' => 999999, 'artist' => $artist, 'title' => 'o', 'enabled' => 1, 'addition_time' => strtotime('2019-01-01'), 'update_time' => strtotime('2019-01-01')]);
        self::insert('song_data', ['song_id' => self::$songs['o']]);
        self::insert('song', ['file' => '/d.mp3', 'catalog' => $catalog, 'album' => self::insert('album', ['name' => 'Album d', 'album_artist' => $artist, 'catalog' => $catalog, 'enabled' => 1]), 'artist' => $artist, 'title' => 'd', 'enabled' => 0]);
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('rules')]
    public function testRuleReturnsExactlyTheExpectedSongs(string $rule, string $operator, string $input, array $expected): void
    {
        if (str_starts_with($input, '@')) {
            $input = (string) self::$songs[substr($input, 1)];
        }

        $got = array_values(array_unique($this->search('song', $rule, $operator, $input)));

        self::assertEqualsCanonicalizing(
            array_map(static fn(string $label): int => self::$songs[$label], $expected),
            $got
        );
    }
}
