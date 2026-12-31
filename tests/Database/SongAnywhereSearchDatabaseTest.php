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
 * The song `anywhere` rule searches title, file, artist, album, comment, label and genre.
 */
class SongAnywhereSearchDatabaseTest extends SearchDatabaseTestCase
{
    /** @var array<string, int> song ids by label */
    private static array $songs = [];

    /**
     * @return array<string, array{string, string, string[]}> operator, input, expected labels
     */
    public static function rules(): array
    {
        $none = ['none', 'nodata'];

        return [
            'contains' => ['contain', 'alpha', ['title', 'file', 'artist', 'prefixed', 'album', 'comment', 'label', 'genre']],
            'contains matches the artist prefix too' => ['contain', 'The Alpha', ['prefixed']],
            'does not contain' => ['notcontain', 'alpha', $none],
            'is' => ['equal', 'Alpha Album', ['album']],
            'is not' => ['not equal', 'Alpha Album', ['title', 'file', 'artist', 'prefixed', 'comment', 'label', 'genre', 'none', 'nodata']],
            'regexp' => ['regexp', '^Alphacore$', ['genre']],
            'does not match regexp' => ['notregexp', 'alpha', $none],
            'nothing matches' => ['contain', 'zzzz', []],
            'everything lacks it' => ['notcontain', 'zzzz', ['title', 'file', 'artist', 'prefixed', 'album', 'comment', 'label', 'genre', 'none', 'nodata']],
        ];
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $genre   = self::insert('tag', ['name' => 'Alphacore', 'is_hidden' => 0]);

        $layout = [
            'title' => ['title' => 'Alpha Song', 'file' => '/t1.mp3'],
            'file' => ['title' => 'Two', 'file' => '/music/alpha/t2.mp3'],
            'artist' => ['title' => 'Three', 'artist' => 'Alphabet'],
            'prefixed' => ['title' => 'Four', 'artist' => 'Alpha Men', 'artist_prefix' => 'The'],
            'album' => ['title' => 'Five', 'album' => 'Alpha Album'],
            'comment' => ['title' => 'Six', 'comment' => 'sounds alpha'],
            'label' => ['title' => 'Seven', 'label' => 'Alpha Records'],
            'genre' => ['title' => 'Eight', 'genre' => $genre],
            'none' => ['title' => 'Nine', 'comment' => null],
            'nodata' => ['title' => 'Ten', 'data' => false],
        ];
        foreach ($layout as $label => $spec) {
            $artist = self::insert('artist', ['name' => $spec['artist'] ?? 'Plain Artist', 'prefix' => $spec['artist_prefix'] ?? null]);
            $album  = self::insert('album', ['name' => $spec['album'] ?? 'Plain Album', 'album_artist' => $artist, 'catalog' => $catalog]);
            $song   = self::insert('song', ['file' => $spec['file'] ?? '/' . $label . '.mp3', 'catalog' => $catalog, 'album' => $album, 'artist' => $artist, 'title' => $spec['title'], 'enabled' => 1]);
            self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $song, 'object_type' => 'song']);
            if (($spec['data'] ?? true) !== false) {
                self::insert('song_data', ['song_id' => $song, 'comment' => $spec['comment'] ?? null, 'label' => $spec['label'] ?? null]);
            }

            if (isset($spec['genre'])) {
                self::insert('tag_map', ['tag_id' => $spec['genre'], 'object_id' => $song, 'object_type' => 'song', 'user' => 0]);
            }

            self::$songs[$label] = $song;
        }
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('rules')]
    public function testAnywhereReturnsExactlyTheExpectedSongs(string $operator, string $input, array $expected): void
    {
        $got = $this->search('song', 'anywhere', $operator, $input);

        $this->assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$songs[$label], $expected), $got);
    }
}
