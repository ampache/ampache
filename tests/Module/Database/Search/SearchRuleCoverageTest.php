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

namespace Ampache\Module\Database\Search;

use Ampache\MockeryTestCase;

/**
 * Every rule a search class handles is named by a test under tests/Database, or listed here as not yet covered.
 */
class SearchRuleCoverageTest extends MockeryTestCase
{
    /** @var array<string, list<string>> rules with no database test, by search class */
    private const array UNCOVERED = [
        'AlbumDiskSearch' => ['duplicate_mbid_group', 'duplicate_tracks', 'favorite', 'genre_count_album', 'my_flagged_album', 'my_flagged_artist', 'my_flagged_song', 'myplayedartist', 'no_genre', 'smartplaylist', 'songrating', 'weight_album', 'weight_artist', 'weight_song'],
        'AlbumSearch' => ['duplicate_mbid_group', 'duplicate_tracks', 'favorite', 'genre_count_album', 'last_play_album', 'last_play_artist', 'last_play_or_skip_album', 'last_play_or_skip_artist', 'last_play_or_skip_song', 'last_play_song', 'last_skip_album', 'last_skip_artist', 'last_skip_song', 'my_flagged_album', 'my_flagged_artist', 'my_flagged_song', 'myplayedartist', 'no_genre', 'smartplaylist', 'songrating', 'weight_album', 'weight_artist', 'weight_song'],
        'ArtistSearch' => ['favorite', 'genre_count_album', 'last_play_album', 'last_play_artist', 'last_play_or_skip_album', 'last_play_or_skip_artist', 'last_play_or_skip_song', 'last_play_song', 'last_skip_album', 'last_skip_artist', 'last_skip_song', 'my_flagged_album', 'my_flagged_artist', 'my_flagged_song', 'no_genre', 'songrating', 'weight_album', 'weight_artist', 'weight_song'],
        'FolderSearch' => ['my_flagged_folder', 'parent_id', 'parent_name', 'parent_path', 'path', 'playable'],
        'PodcastEpisodeSearch' => ['favorite', 'my_flagged_podcast', 'my_flagged_podcast_episode', 'podcast_episoderating', 'podcastrating', 'weight_podcast', 'weight_podcast_episode'],
        'PodcastSearch' => ['favorite', 'my_flagged_podcast', 'my_flagged_podcast_episode', 'podcast_episoderating', 'podcastrating', 'weight_podcast', 'weight_podcast_episode'],
        'SongSearch' => ['album_genre', 'duplicate_tracks', 'favorite', 'favorite_album', 'favorite_artist', 'genre_count_album', 'last_play_album', 'last_play_artist', 'last_play_or_skip_album', 'last_play_or_skip_artist', 'last_skip_album', 'last_skip_artist', 'license', 'metadata', 'my_flagged_album', 'my_flagged_artist', 'my_flagged_song', 'myplayedalbum', 'myplayedartist', 'no_genre', 'no_license', 'recent_updated', 'smartplaylist', 'weight_album', 'weight_artist', 'weight_song'],
        'TagSearch' => ['video_count'],
    ];

    public function testEveryRuleIsCoveredOrListed(): void
    {
        $tests   = $this->databaseTestSource();
        $missing = [];
        $stale   = [];

        foreach ($this->rulesBySearchClass() as $class => $rules) {
            foreach ($rules as $rule) {
                $covered = str_contains($tests, "'" . $rule . "'");
                $listed  = in_array($rule, self::UNCOVERED[$class] ?? [], true);
                if (!$covered && !$listed) {
                    $missing[] = $class . ':' . $rule;
                }

                if ($covered && $listed) {
                    $stale[] = $class . ':' . $rule;
                }
            }
        }

        self::assertSame([], $missing, 'add a database test for each rule, or list it in UNCOVERED');
        self::assertSame([], $stale, 'a database test now names these rules, remove them from UNCOVERED');
    }

    private function databaseTestSource(): string
    {
        $source = '';
        foreach (glob(__DIR__ . '/../../../Database/*.php') ?: [] as $file) {
            if (!str_ends_with($file, 'SearchRuleSmokeDatabaseTest.php') && !str_ends_with($file, 'SearchDatabaseTestCase.php')) {
                $source .= (string) file_get_contents($file);
            }
        }

        return $source;
    }

    /**
     * @return array<string, list<string>>
     */
    private function rulesBySearchClass(): array
    {
        $rules = [];
        foreach (glob(__DIR__ . '/../../../../src/Module/Database/Search/*Search.php') ?: [] as $file) {
            if (preg_match('/switch \(\$rule\[0\]\) \{(.*)\n\s+\} \/\/ switch on ruletype/s', (string) file_get_contents($file), $block) !== 1) {
                continue;
            }

            preg_match_all("/case '([a-z_0-9]+)':/", $block[1], $names);
            $rules[basename($file, '.php')] = array_values(array_unique($names[1]));
        }

        self::assertNotEmpty($rules);

        return $rules;
    }
}
