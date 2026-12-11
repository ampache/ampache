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

use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Module\Database\Query\Random;
use Ampache\Repository\Model\User;
use Ampache\Repository\SongRepository;
use Mockery;
use Psr\Log\NullLogger;

/**
 * Random picks only songs that match the type asked for, never a disabled song, never twice, and as many as exist up to the limit.
 */
class RandomDatabaseTest extends SearchDatabaseTestCase
{
    /** @var array<string, int> ids of the other rows by label */
    private static array $ids = [];

    /** @var array<string, int> song ids by label */
    private static array $songs = [];

    private User $user;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$ids['catalog1'] = self::insert('catalog', ['name' => 'one', 'catalog_type' => 'local', 'enabled' => 1]);
        self::$ids['catalog2'] = self::insert('catalog', ['name' => 'two', 'catalog_type' => 'local', 'enabled' => 1]);
        self::$ids['artistA']  = self::insert('artist', ['name' => 'Artist A']);
        self::$ids['artistB']  = self::insert('artist', ['name' => 'Artist B']);
        self::$ids['albumA']   = self::insert('album', ['name' => 'Album A', 'album_artist' => self::$ids['artistA'], 'catalog' => self::$ids['catalog1'], 'enabled' => 1]);
        self::$ids['albumB']   = self::insert('album', ['name' => 'Album B', 'album_artist' => self::$ids['artistB'], 'catalog' => self::$ids['catalog2'], 'enabled' => 1]);

        // s1 s2 are on album A (catalog 1), s3 s4 on album B (catalog 2) with s4 by artist A, x is disabled
        $layout = [
            's1' => ['albumA', 'artistA', 'catalog1', 1, 1],
            's2' => ['albumA', 'artistA', 'catalog1', 1, 1],
            's3' => ['albumB', 'artistB', 'catalog2', 2, 1],
            's4' => ['albumB', 'artistA', 'catalog2', 2, 1],
            'x' => ['albumA', 'artistA', 'catalog1', 1, 0],
        ];
        foreach ($layout as $label => [$album, $artist, $catalog, $disk, $enabled]) {
            self::$songs[$label] = self::insert('song', ['file' => '/' . $label . '.mp3', 'catalog' => self::$ids[$catalog], 'album' => self::$ids[$album], 'album_disk' => $disk, 'artist' => self::$ids[$artist], 'title' => $label, 'enabled' => $enabled]);
        }

        foreach (self::$songs as $label => $song) {
            self::insert('artist_map', ['artist_id' => self::$ids[$layout[$label][1]], 'object_id' => $song, 'object_type' => 'song']);
        }

        self::insert('artist_map', ['artist_id' => self::$ids['artistA'], 'object_id' => self::$ids['albumA'], 'object_type' => 'album']);
        self::insert('artist_map', ['artist_id' => self::$ids['artistB'], 'object_id' => self::$ids['albumB'], 'object_type' => 'album']);

        self::insert('user_flag', ['user' => 2, 'object_id' => self::$songs['s1'], 'object_type' => 'song', 'date' => time()]);
        self::insert('user_flag', ['user' => 2, 'object_id' => self::$songs['s3'], 'object_type' => 'song', 'date' => time()]);
        self::insert('user_flag', ['user' => 3, 'object_id' => self::$songs['s2'], 'object_type' => 'song', 'date' => time()]);
        self::insert('rating', ['user' => 2, 'object_id' => self::$songs['s1'], 'object_type' => 'song', 'rating' => 5]);
        self::insert('rating', ['user' => 2, 'object_id' => self::$songs['s2'], 'object_type' => 'song', 'rating' => 2]);
        self::insert('rating', ['user' => 3, 'object_id' => self::$songs['s3'], 'object_type' => 'song', 'rating' => 5]);

        self::$ids['genre'] = self::insert('tag', ['name' => 'Jazz', 'is_hidden' => 0]);
        self::insert('tag_map', ['tag_id' => self::$ids['genre'], 'object_id' => self::$songs['s2'], 'object_type' => 'song', 'user' => 2]);
        self::insert('tag_map', ['tag_id' => self::$ids['genre'], 'object_id' => self::$ids['albumB'], 'object_type' => 'album', 'user' => 2]);

        self::$ids['label'] = self::insert('label', ['name' => 'Label', 'category' => 'x']);
        self::insert('label_asso', ['label' => self::$ids['label'], 'artist' => self::$ids['artistB'], 'album' => null]);
    }

    public function testAdvancedWithNoRulesPicksEnabledSongsOnceUpToTheLimit(): void
    {
        $random = new Random(new SongRepository(new DbaDatabaseConnection(), new NullLogger()));

        $this->assertPicked(['s1', 's2', 's3', 's4'], $random->advanced('song', ['limit' => 100]));
        self::assertCount(2, $random->advanced('song', ['limit' => 2]));
        self::assertEqualsCanonicalizing($this->ids(['s1', 's2', 's3', 's4']), $random->advanced('album', ['limit' => 100]));
    }

    public function testAlbumDiskPicksOnlyThatDisk(): void
    {
        $this->assertPicked(['s3', 's4'], Random::get_album(100, $this->user, 2, true));
    }

    public function testAlbumPicksOnlyThatAlbumsEnabledSongs(): void
    {
        $this->assertPicked(['s1', 's2'], Random::get_album(100, $this->user, self::$ids['albumA']));
    }

    public function testArtistPicksSongCreditAlbumCreditOrEither(): void
    {
        $this->assertPicked(['s1', 's2', 's4'], Random::get_artist(100, $this->user, self::$ids['artistA'], 'song'));
        $this->assertPicked(['s1', 's2'], Random::get_artist(100, $this->user, self::$ids['artistA'], 'album'));
        $this->assertPicked(['s1', 's2', 's4'], Random::get_artist(100, $this->user, self::$ids['artistA']));
    }

    public function testCatalogPicksOnlyThatCatalog(): void
    {
        $this->assertPicked(['s3', 's4'], Random::get_catalog(100, $this->user, self::$ids['catalog2']));
    }

    public function testDefaultHonorsTheLimit(): void
    {
        $picked = Random::get_default(2, $this->user);

        self::assertCount(2, $picked);
        self::assertCount(2, array_unique($picked));
        self::assertEmpty(array_diff($picked, $this->ids(['s1', 's2', 's3', 's4'])));
    }

    public function testDefaultPicksEveryEnabledSongOnceWhenTheLimitIsLarge(): void
    {
        $this->assertPicked(['s1', 's2', 's3', 's4'], Random::get_default(100, $this->user));
    }

    public function testFavoritePicksTheUsersFlaggedSongsOrTheRest(): void
    {
        $this->assertPicked(['s1', 's3'], Random::get_favorite(100, $this->user));
        $this->assertPicked(['s2', 's4'], Random::get_favorite(100, $this->user, false));
    }

    public function testGenrePicksOnlySongsCarryingTheGenre(): void
    {
        $this->assertPicked(['s2'], Random::get_genre(100, $this->user, self::$ids['genre']));
    }

    public function testLabelPicksSongsOfTheLabelsArtist(): void
    {
        $this->assertPicked(['s3'], Random::get_label(100, $this->user, self::$ids['label']));
    }

    public function testNothingMatchingPicksNothing(): void
    {
        self::assertSame([], Random::get_album(10, $this->user, 999999));
        self::assertSame([], Random::get_genre(10, $this->user, 999999));
        self::assertSame(0, Random::get_single_song('catalog', $this->user, 999999));
    }

    public function testRatingPicksThisUsersRatingsAtOrAboveTheStars(): void
    {
        $this->assertPicked(['s1'], Random::get_rating(100, $this->user, 5));
        $this->assertPicked(['s1', 's2'], Random::get_rating(100, $this->user, 2));
        $this->assertPicked(['s3', 's4'], Random::get_rating(100, $this->user, 0));
    }

    public function testSingleSongDispatchesOnTheType(): void
    {
        self::assertContains(Random::get_single_song('album', $this->user, self::$ids['albumB']), $this->ids(['s3', 's4']));
        self::assertSame(self::$songs['s2'], Random::get_single_song('genre', $this->user, self::$ids['genre']));
        self::assertSame(self::$songs['s1'], Random::get_single_song('rating', $this->user, 5));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->user     = Mockery::mock(User::class);
        $this->user->id = 2;
        $this->user->shouldReceive('getId')->andReturn(2);
    }

    /**
     * @param int[] $picked
     */
    private function assertPicked(array $labels, array $picked): void
    {
        self::assertSame(count($picked), count(array_unique($picked)), 'a song was picked twice');
        self::assertEqualsCanonicalizing($this->ids($labels), $picked);
    }

    /**
     * @param string[] $labels
     * @return int[]
     */
    private function ids(array $labels): array
    {
        return array_map(static fn(string $label): int => self::$songs[$label], $labels);
    }
}
