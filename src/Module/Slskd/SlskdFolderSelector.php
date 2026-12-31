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

namespace Ampache\Module\Slskd;

/**
 * Picks the folder of a search to download: the right number of tracks, named for the album or the artist, one clean format
 *
 * File names differ from server to server, so a folder is judged on its path and its track count rather than on its file names.
 *
 * @phpstan-type SearchFile array{filename: string, size: int}
 * @phpstan-type SearchResponse array{username: string, hasFreeUploadSlot: bool, uploadSpeed: int, queueLength: int, files: list<SearchFile>}
 * @phpstan-type Candidate array{username: string, directory: string, files: list<SearchFile>, note: string}
 * @phpstan-type TrackRange array{min: int, max: int}
 */
final class SlskdFolderSelector
{
    /** Tracks a folder may hold beyond what MusicBrainz lists, for bonus and hidden tracks */
    private const int BONUS_TRACKS = 3;
    /** Words that name an edition rather than the album, so a folder may leave them out */
    private const array EDITION_WORDS = ['deluxe', 'edition', 'expanded', 'remastered', 'remaster', 'anniversary', 'version', 'bonus', 'special', 'limited', 'explicit', 'reissue'];

    /** Files a folder needs to be taken for an album when the release's own track count is not known */
    private const int MINIMUM_UNKNOWN = 4;

    private const int NAMED = 1;

    private const int NAMED_AND_EXACT = 3;

    private const int NAMED_AND_IN_RANGE = 2;

    private const int REJECTED = 0;

    /**
     * Why a search gave nothing: how many folders there were and what ruled them out
     *
     * @param list<SearchResponse> $responses
     * @param null|TrackRange $tracks
     */
    public function explain(array $responses, string $album, string $artist = '', ?array $tracks = null): string
    {
        $folders = 0;
        $format  = 0;
        $named   = 0;
        $counted = 0;
        $samples = [];

        foreach ($responses as $response) {
            foreach ($this->folders($response['files']) as $directory => $files) {
                ++$folders;
                if (DownloadFormat::format(array_column($files, 'filename')) === '') {
                    ++$format;
                    continue;
                }

                [$tier, $note] = $this->judge($directory, $album, $artist, count($files), $tracks);
                if ($tier !== self::REJECTED) {
                    continue;
                }

                if ($note === 'tracks' || $note === 'few') {
                    ++$counted;
                } else {
                    ++$named;
                }

                if (count($samples) < 3) {
                    $samples[] = basename(str_replace('\\', '/', $directory)) . ' (' . count($files) . ')';
                }
            }
        }

        return sprintf(
            T_('%1$d responses, %2$d audio folders, %3$d without flac or mp3, %4$d not naming "%5$s", %6$d with the wrong track count%7$s%8$s'),
            count($responses),
            $folders,
            $format,
            $named,
            $album,
            $counted,
            ($tracks !== null) ? sprintf(T_(' (expected %s)'), ($tracks['min'] === $tracks['max']) ? (string) $tracks['min'] : $tracks['min'] . '-' . $tracks['max']) : '',
            ($samples !== []) ? sprintf(T_(', e.g. %s'), implode(' | ', $samples)) : ''
        );
    }

    /**
     * Every folder of a search with the verdict the selection gives it, the best first
     *
     * @param list<SearchResponse> $responses
     * @param null|TrackRange $tracks
     * @return list<array{username: string, directory: string, files: int, format: string, accepted: bool, verdict: string}>
     */
    public function review(array $responses, string $album, string $artist = '', ?array $tracks = null): array
    {
        $rows = [];
        foreach ($responses as $response) {
            foreach ($this->folders($response['files']) as $directory => $files) {
                $format = DownloadFormat::format(array_column($files, 'filename'));
                if ($format === '') {
                    $rows[] = [self::REJECTED, ['username' => $response['username'], 'directory' => $directory, 'files' => count($files), 'format' => '-', 'accepted' => false, 'verdict' => T_('No flac or mp3')]];
                    continue;
                }

                [$tier, $note] = $this->judge($directory, $album, $artist, count($files), $tracks);
                $verdict       = match ($note) {
                    'tracks' => T_('Wrong track count'),
                    'few' => T_('Too few files for an album'),
                    'name' => T_('Name does not match'),
                    default => $note,
                };
                $rows[] = [$tier, ['username' => $response['username'], 'directory' => $directory, 'files' => count($files), 'format' => $format, 'accepted' => $tier !== self::REJECTED, 'verdict' => $verdict]];
            }
        }

        usort($rows, static fn(array $a, array $b): int => $b[0] <=> $a[0]);

        return array_map(static fn(array $row): array => $row[1], $rows);
    }

    /**
     * @param list<SearchResponse> $responses
     * @param null|TrackRange $tracks the fewest and most tracks the release is known to have
     * @return null|Candidate
     */
    public function select(array $responses, string $album, bool $preferFlac = true, string $artist = '', ?array $tracks = null): ?array
    {
        $best      = null;
        $bestScore = null;

        foreach ($responses as $response) {
            foreach ($this->folders($response['files']) as $directory => $files) {
                $names  = array_column($files, 'filename');
                $format = DownloadFormat::format($names);
                if ($format === '') {
                    continue;
                }

                [$tier, $note] = $this->judge($directory, $album, $artist, count($files), $tracks);
                if ($tier === self::REJECTED) {
                    continue;
                }

                $score = [
                    $tier,
                    (int) DownloadFormat::isClean($names),
                    ($format === ($preferFlac ? 'flac' : 'mp3')) ? 1 : 0,
                    (int) $response['hasFreeUploadSlot'],
                    -$response['queueLength'],
                    $response['uploadSpeed'],
                ];

                if ($bestScore === null || $score > $bestScore) {
                    $best      = ['username' => $response['username'], 'directory' => $directory, 'files' => $files, 'note' => $note];
                    $bestScore = $score;
                }
            }
        }

        return $best;
    }

    /**
     * @return list<string>
     */
    private function albumWords(string $album): array
    {
        $words = array_filter(explode(' ', $this->normalize($album)), static fn(string $word): bool => $word !== '');
        $kept  = array_values(array_filter($words, static fn(string $word): bool => !in_array($word, self::EDITION_WORDS, true)));

        return ($kept !== []) ? $kept : array_values($words);
    }

    /**
     * The share of the words that appear in the path as whole words
     *
     * @param list<string> $words
     */
    private function coverage(string $path, array $words): float
    {
        if ($words === []) {
            return 0.0;
        }

        $found = 0;
        foreach ($words as $word) {
            if (str_contains($path, ' ' . $word . ' ')) {
                ++$found;
            }
        }

        return $found / count($words);
    }

    /**
     * The audio files of a response grouped by folder, with the CD1 and CD2 folders of one album joined into it
     *
     * @param list<SearchFile> $files
     * @return array<string, list<SearchFile>>
     */
    private function folders(array $files): array
    {
        $folders = [];
        foreach ($files as $file) {
            if (DownloadFormat::extensions([$file['filename']]) === []) {
                continue;
            }

            $position  = strrpos($file['filename'], '\\');
            $directory = ($position === false) ? '' : substr($file['filename'], 0, $position);

            if (preg_match('/^(.*)\\\\(?:cd|disc|disk)\s*\d+[^\\\\]*$/i', $directory, $parent) === 1) {
                $directory = $parent[1];
            }

            $folders[$directory][] = $file;
        }

        return $folders;
    }

    /**
     * Rates a folder: 0 rejects it, and the note says why or what matched
     *
     * @param null|TrackRange $tracks
     * @return array{0: int, 1: string}
     */
    private function judge(string $directory, string $album, string $artist, int $count, ?array $tracks): array
    {
        $path        = ' ' . $this->normalize($directory) . ' ';
        $words       = $this->albumWords($album);
        $artistWords = array_values(array_filter(explode(' ', $this->normalize($artist)), static fn(string $word): bool => $word !== '' && $word !== 'the'));
        $artistHit   = $artistWords !== [] && $this->coverage($path, $artistWords) === 1.0;
        $coverage    = $this->coverage($path, $words);
        $inRange     = ($tracks === null) ? null : ($count >= $tracks['min'] && $count <= $tracks['max'] + self::BONUS_TRACKS);

        if ($inRange === false) {
            return [self::REJECTED, 'tracks'];
        }

        // a title of a few letters is found inside too many paths, so the artist has to be there as well
        if ($words === [] || (mb_strlen(implode('', $words)) <= 3 && !$artistHit)) {
            return [self::REJECTED, 'name'];
        }

        if ($coverage < 1.0 && !($coverage >= 0.5 && $artistHit && $inRange === true)) {
            return [self::REJECTED, 'name'];
        }

        // without a track count to check, the artist has to be in the path and a folder has to be big enough to be an album
        if ($tracks === null && $artistWords !== [] && !$artistHit) {
            return [self::REJECTED, 'name'];
        }

        if ($tracks === null && $count < self::MINIMUM_UNKNOWN) {
            return [self::REJECTED, 'few'];
        }

        if ($tracks !== null && $count >= $tracks['min'] && $count <= $tracks['max']) {
            return [self::NAMED_AND_EXACT, sprintf(T_('%d files, as many as the release has'), $count)];
        }

        if ($tracks !== null) {
            return [self::NAMED_AND_IN_RANGE, sprintf(T_('%1$d files, close to the %2$d the release has'), $count, $tracks['max'])];
        }

        return [self::NAMED, sprintf(T_('%d files, the release track count is not known'), $count)];
    }

    private function normalize(string $text): string
    {
        $text = str_replace(["'", '’', '`'], '', mb_strtolower($text));
        $text = str_replace('&', ' and ', $text);

        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text));
    }
}
