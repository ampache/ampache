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

use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Module\Database\RandomIdSampler;
use Ampache\Repository\AlbumRepository;
use Ampache\Repository\ArtistRepository;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\PodcastEpisodeRepository;
use Ampache\Repository\PodcastRepository;
use Ampache\Repository\SongRepository;
use Ampache\Repository\VideoRepository;
use Mockery;
use Psr\Log\NullLogger;

/**
 * The cached play, skip and song totals are rebuilt from the history and from the rows under them, stale values included.
 */
class CountMaintenanceDatabaseTest extends SearchDatabaseTestCase
{
    public function testAlbumAndArtistSkipsFollowTheirSongsAndZeroWhenNoneRemain(): void
    {
        $artist = self::insert('artist', ['name' => 'Skipper', 'total_skip' => 9]);
        $album  = self::insert('album', ['name' => 'Skips', 'catalog' => 1, 'total_skip' => 9]);
        $song   = self::insert('song', ['file' => '/a1.mp3', 'catalog' => 1, 'album' => $album, 'total_skip' => 2]);
        self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $song, 'object_type' => 'song']);
        $this->history('song', $song, 'skip', 2);
        $quiet     = self::insert('artist', ['name' => 'Quiet', 'total_skip' => 4]);
        $quietSong = self::insert('song', ['file' => '/a2.mp3', 'catalog' => 1, 'album' => $album, 'total_skip' => 0]);
        self::insert('artist_map', ['artist_id' => $quiet, 'object_id' => $quietSong, 'object_type' => 'song']);

        $albums  = $this->albums();
        $artists = $this->artists();
        $albums->updateAllSkipCounts();
        $artists->updateAllSkipCounts();

        self::assertSame(2, $this->totals('album', $album)[1]);
        self::assertSame(2, $this->totals('artist', $artist)[1]);
        self::assertSame(0, $this->totals('artist', $quiet)[1], 'an artist whose songs have no skip history reads 0');
    }

    public function testAlbumAndArtistSongCountsDropDisabledSongs(): void
    {
        $catalog = self::insert('catalog', ['name' => 'Cnt', 'catalog_type' => 'local', 'rename_pattern' => '', 'sort_pattern' => '', 'enabled' => 1]);
        $artist  = self::insert('artist', ['name' => 'Counted', 'song_count' => 5]);
        $album   = self::insert('album', ['name' => 'Counted', 'catalog' => $catalog, 'song_count' => 5, 'enabled' => 1]);
        foreach ([1, 0] as $i => $enabled) {
            $song = self::insert('song', ['file' => '/n' . $i . '.mp3', 'catalog' => $catalog, 'album' => $album, 'enabled' => $enabled]);
            self::insert('artist_map', ['artist_id' => $artist, 'object_id' => $song, 'object_type' => 'song']);
        }

        $this->albums()->updateAllCounts();
        $this->artists()->updateAllCounts();

        self::assertSame(1, (int) self::$pdo->query('SELECT `song_count` FROM `album` WHERE `id` = ' . $album)->fetchColumn());
        self::assertSame(1, (int) self::$pdo->query('SELECT `song_count` FROM `artist` WHERE `id` = ' . $artist)->fetchColumn());

        self::$pdo->exec('UPDATE `song` SET `enabled` = 0 WHERE `album` = ' . $album);
        $this->albums()->updateAllCounts();
        $this->artists()->updateAllCounts();

        self::assertSame(0, (int) self::$pdo->query('SELECT `song_count` FROM `album` WHERE `id` = ' . $album)->fetchColumn());
        self::assertSame(0, (int) self::$pdo->query('SELECT `song_count` FROM `artist` WHERE `id` = ' . $artist)->fetchColumn());
    }

    public function testAnArtistKeepsSkipsThatOnlyTheSummaryHolds(): void
    {
        $summarized = self::insert('artist', ['name' => 'Summarized', 'total_skip' => 3]);
        $song       = self::insert('song', ['file' => '/a3.mp3', 'catalog' => 1, 'total_skip' => 3]);
        self::insert('artist_map', ['artist_id' => $summarized, 'object_id' => $song, 'object_type' => 'song']);
        self::insert('object_count_summary', ['object_type' => 'song', 'object_id' => $song, 'user' => 1, 'count_type' => 'skip', 'count' => 3, 'date_from' => 1, 'date_to' => 2]);
        $silent = self::insert('artist', ['name' => 'Silent', 'total_skip' => 5]);
        self::insert('artist_map', ['artist_id' => $silent, 'object_id' => self::insert('song', ['file' => '/a4.mp3', 'catalog' => 1]), 'object_type' => 'song']);

        $this->artists()->updateAllSkipCounts();

        self::assertSame(3, $this->totals('artist', $summarized)[1]);
        self::assertSame(0, $this->totals('artist', $silent)[1]);
    }

    public function testAPodcastTotalsItsEpisodesAndZeroesWhenTheyAreGone(): void
    {
        $podcast = self::insert('podcast', ['feed' => 'https://example.com/a.xml', 'catalog' => 1, 'total_count' => 3, 'total_skip' => 3]);
        $empty   = self::insert('podcast', ['feed' => 'https://example.com/b.xml', 'catalog' => 1, 'total_count' => 6, 'total_skip' => 6]);
        self::insert('podcast_episode', ['file' => '/p1.mp3', 'catalog' => 1, 'podcast' => $podcast, 'total_count' => 2, 'total_skip' => 1]);
        self::insert('podcast_episode', ['file' => '/p2.mp3', 'catalog' => 1, 'podcast' => $podcast, 'total_count' => 3, 'total_skip' => 0]);

        $this->podcasts()->updateAllCounts();

        self::assertSame(5, $this->totals('podcast', $podcast)[0]);
        self::assertSame(1, $this->totals('podcast', $podcast)[1]);
        self::assertSame([0, 0], array_slice($this->totals('podcast', $empty), 0, 2), 'a podcast with no episodes has nothing to total');
    }

    public function testASongWithPlaysButNoSkipsLosesItsStaleSkips(): void
    {
        $song = self::insert('song', ['file' => '/m4.mp3', 'catalog' => 1, 'total_count' => 1, 'total_skip' => 7, 'played' => 1]);
        $this->history('song', $song, 'stream', 1);

        $repo = $this->songs();
        $repo->resetCountsWithoutHistory();
        $repo->updateAllCounts();

        self::assertSame([1, 0, 1], $this->totals('song', $song));
    }

    public function testRecountingOneVideoDropsSkipsThatHaveNoHistory(): void
    {
        $video = self::insert('video', ['file' => '/v3.mkv', 'catalog' => 1, 'total_count' => 1, 'total_skip' => 2, 'played' => 1]);
        $this->history('video', $video, 'stream', 1);

        $this->videos()->updateCounts($video);

        self::assertSame([1, 0, 1], $this->totals('video', $video));
    }

    public function testRecountingOneVideoKeepsItsSkips(): void
    {
        $video = self::insert('video', ['file' => '/v2.mkv', 'catalog' => 1, 'total_count' => 0, 'total_skip' => 2, 'played' => 0]);
        $this->history('video', $video, 'skip', 2);

        $this->videos()->updateCounts($video);

        self::assertSame(2, $this->totals('video', $video)[1], 'skip rows exist, so the skips stay');
    }

    public function testResettingKeepsTotalsThatOnlyTheSummaryHolds(): void
    {
        $summarized = self::insert('song', ['file' => '/m5.mp3', 'catalog' => 1, 'total_count' => 5, 'total_skip' => 2, 'played' => 1]);
        $nothing    = self::insert('song', ['file' => '/m6.mp3', 'catalog' => 1, 'total_count' => 4, 'total_skip' => 3, 'played' => 1]);
        foreach (['stream' => 5, 'skip' => 2] as $countType => $count) {
            self::insert('object_count_summary', ['object_type' => 'song', 'object_id' => $summarized, 'user' => 1, 'count_type' => $countType, 'count' => $count, 'date_from' => 1, 'date_to' => 2]);
        }

        $this->songs()->resetCountsWithoutHistory();

        self::assertSame([5, 2, 1], $this->totals('song', $summarized));
        self::assertSame([0, 0, 0], $this->totals('song', $nothing));
    }

    public function testSongTotalsFollowTheHistoryAndZeroWhenItIsGone(): void
    {
        $played  = self::insert('song', ['file' => '/m1.mp3', 'catalog' => 1, 'total_count' => 9, 'total_skip' => 9, 'played' => 1]);
        $nothing = self::insert('song', ['file' => '/m2.mp3', 'catalog' => 1, 'total_count' => 4, 'total_skip' => 4, 'played' => 1]);
        $summary = self::insert('song', ['file' => '/m3.mp3', 'catalog' => 1, 'total_count' => 0, 'total_skip' => 0, 'played' => 0]);
        $this->history('song', $played, 'stream', 2);
        $this->history('song', $played, 'skip', 1);
        self::$pdo->exec(sprintf("INSERT INTO `object_count_summary` (`object_type`, `object_id`, `user`, `count_type`, `count`, `date_from`, `date_to`) VALUES ('song', %d, 1, 'stream', 5, 1, 2)", $summary));

        $repo = $this->songs();
        $repo->resetCountsWithoutHistory();
        $repo->updateAllCounts();

        self::assertSame([2, 1, 1], $this->totals('song', $played));
        self::assertSame([0, 0, 0], $this->totals('song', $nothing));
        self::assertSame([5, 0, 1], $this->totals('song', $summary), 'consolidated plays still count and mark the song played');
    }

    public function testVideoAndEpisodeTotalsAreRebuiltFromTheirOwnHistory(): void
    {
        $video   = self::insert('video', ['file' => '/v1.mkv', 'catalog' => 1, 'total_count' => 8, 'total_skip' => 8, 'played' => 1]);
        $feed    = self::insert('podcast', ['feed' => 'https://example.com/e.xml', 'catalog' => 1]);
        $episode = self::insert('podcast_episode', ['file' => '/e1.mp3', 'catalog' => 1, 'podcast' => $feed, 'total_count' => 8, 'total_skip' => 8, 'played' => 1]);
        $this->history('video', $video, 'stream', 3);
        $this->history('video', $video, 'skip', 2);
        $this->history('podcast_episode', $episode, 'skip', 2);

        $this->videos()->updateAllCounts();
        $this->episodes()->updateAllCounts();

        self::assertSame([3, 2, 1], $this->totals('video', $video));
        self::assertSame([0, 2, 0], $this->totals('podcast_episode', $episode), 'an episode only ever skipped keeps its skips and is not played');
    }

    private function albums(): AlbumRepository
    {
        $connection = new DbaDatabaseConnection();

        return new AlbumRepository($connection, new NullLogger(), new RandomIdSampler($connection));
    }

    private function artists(): ArtistRepository
    {
        $connection = new DbaDatabaseConnection();

        return new ArtistRepository($connection, new NullLogger(), new RandomIdSampler($connection));
    }

    private function episodes(): PodcastEpisodeRepository
    {
        return new PodcastEpisodeRepository(Mockery::mock(ModelFactoryInterface::class), new DbaDatabaseConnection(), Mockery::mock(ConfigContainerInterface::class), new NullLogger());
    }

    private function history(string $type, int $id, string $countType, int $rows): void
    {
        for ($i = 0; $i < $rows; $i++) {
            self::insert('object_count', ['object_type' => $type, 'object_id' => $id, 'date' => 1000 + $i, 'user' => 1, 'agent' => 'a', 'count_type' => $countType]);
        }
    }

    private function podcasts(): PodcastRepository
    {
        return new PodcastRepository(Mockery::mock(ModelFactoryInterface::class), new DbaDatabaseConnection(), new NullLogger());
    }

    private function songs(): SongRepository
    {
        return new SongRepository(new DbaDatabaseConnection(), new NullLogger());
    }

    /**
     * @return list<int> total_count, total_skip and played where the table has them
     */
    private function totals(string $table, int $id): array
    {
        $played = in_array($table, ['song', 'video', 'podcast_episode'], true) ? ', `played`' : ', 0';
        $row    = self::$pdo->query(sprintf('SELECT `total_count`, `total_skip`%s FROM `%s` WHERE `id` = %d', $played, $table, $id))->fetch(\PDO::FETCH_NUM);

        return array_map(intval(...), $row);
    }

    private function videos(): VideoRepository
    {
        return new VideoRepository(new DbaDatabaseConnection(), Mockery::mock(ConfigContainerInterface::class), Mockery::mock(ModelFactoryInterface::class), new NullLogger());
    }
}
