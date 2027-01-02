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

namespace Ampache\Module\Util;

use Ampache\Config\AmpConfig;
use Ampache\Module\Art\Art;
use Ampache\Module\Art\Collector\MetaTagCollectorModule;
use Ampache\Module\Catalog\Catalog_local;
use Ampache\Module\System\Core;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\Tag;
use Ampache\Repository\Model\User;
use Throwable;

/**
 * Files a user has sent but not published yet, kept on disk so a closed tab or a crash loses nothing.
 *
 * They wait outside every catalog, in `<local_metadata_dir>/upload-pending/<user id>/`, and `state.json`
 * beside them holds how they are grouped into albums and what the user changed.
 */
final readonly class UploadStaging
{
    /** Days a file may wait unpublished before it is deleted */
    public const int KEEP_DAYS = 7;

    private const string DIR = 'upload-pending';

    /** The id3v2 frame each field the page edits is written to */
    private const array ID3V2_NAMES = [
        'title' => 'title',
        'artist' => 'artist',
        'albumartist' => 'band',
        'album' => 'album',
        'year' => 'year',
        'genre' => 'genre',
        'track' => 'track_number',
    ];

    private const array IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    /** The vorbis comment each field the page edits is written to */
    private const array VORBIS_NAMES = [
        'title' => 'title',
        'artist' => 'artist',
        'albumartist' => 'albumartist',
        'album' => 'album',
        'year' => 'date',
        'genre' => 'genre',
        'track' => 'tracknumber',
    ];

    public function __construct(
        private string $dir,
    ) {}

    /**
     * The waiting files of one user, or null when local_metadata_dir is not set.
     */
    public static function forUser(User $user): ?self
    {
        $root = self::root();
        if ($root === null) {
            return null;
        }

        return new self($root . DIRECTORY_SEPARATOR . $user->getId());
    }

    /**
     * Deletes the files left unpublished past the delay, for every user, with what no longer has a file.
     */
    public static function garbage_collection(): void
    {
        $root = self::root();
        if ($root === null) {
            return;
        }

        $limit = time() - self::KEEP_DAYS * 86400;
        foreach (glob($root . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $dir) {
            new self($dir)->expire($limit);
        }
    }

    /**
     * How many files wait unpublished across every user and the disk space they take, for the debug page.
     *
     * @return array{path: string, files: int, bytes: int}|null
     */
    public static function usage(): ?array
    {
        $root = self::root();
        if ($root === null) {
            return null;
        }

        $usage = ['path' => $root, 'files' => 0, 'bytes' => 0];
        foreach (glob($root . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $dir) {
            $usage['files'] += count(new self($dir)->load()['items']);
            foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                $usage['bytes'] += (int) filesize($file);
            }
        }

        return $usage;
    }

    /**
     * The album artist a file's tags name, its artist when they name none.
     *
     * @param array<string, mixed> $tags
     */
    private static function albumArtist(array $tags): string
    {
        if ($tags['albumartist'] !== '') {
            return $tags['albumartist'];
        }

        return $tags['artist'];
    }

    /**
     * The folder holding every user's waiting files, or null when local_metadata_dir is not set.
     */
    private static function root(): ?string
    {
        $metadata_dir = (string) AmpConfig::get('local_metadata_dir', '');
        if ($metadata_dir === '') {
            return null;
        }

        return rtrim($metadata_dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . self::DIR;
    }

    private static function text(mixed $value): string
    {
        return mb_substr(trim((string) $value), 0, 255);
    }

    /**
     * The staged image of an album group, or null when it has none.
     *
     * @return array{raw: string, mime: string}|null
     */
    public function cover(string $group_id): ?array
    {
        $group = $this->load()['groups'][$group_id] ?? null;
        if ($group === null || $group['cover'] === null) {
            return null;
        }

        $raw = @file_get_contents($this->path($group_id . '.cover'));
        if ($raw === false) {
            return null;
        }

        return ['raw' => $raw, 'mime' => $group['cover']];
    }

    /**
     * Publishes one album with the user's changes written in its tags; a failed file stays with its reason.
     *
     * @return array{errors: array<string, string>, published: array<string, int>} reason or song id by file
     */
    public function publish(Catalog_local $catalog, UtilityFactoryInterface $utilityFactory, User $user, string $group_id, string $folder): array
    {
        $errors    = [];
        $published = [];
        $state     = $this->load();
        $group     = $state['groups'][$group_id] ?? null;
        if ($group === null) {
            return ['errors' => $errors, 'published' => $published];
        }

        $rootdir   = Upload::get_root($catalog, $user->username);
        $targetdir = null;
        if ($rootdir !== null) {
            $targetdir = Upload::check_target_dir($rootdir, $folder);
        }

        $album_id = 0;
        if (AmpConfig::get('licensing') && $group['license'] === '') {
            $errors = array_fill_keys($group['items'], ['error' => T_('Choose a license before publishing')]);
        } elseif ($targetdir === null) {
            $errors = array_fill_keys($group['items'], ['error' => T_('The target folder could not be found')]);
        } else {
            foreach ($group['items'] as $item_id) {
                $result = $this->publishItem($catalog, $utilityFactory, $user, $state['items'][$item_id], $group, $targetdir, $album_id);
                if ($result['error'] !== null) {
                    $errors[$item_id] = $result;
                    continue;
                }

                $published[$item_id] = $result['song'];
                if ($album_id === 0 && $result['song'] > 0) {
                    $album_id = new Song($result['song'])->album;
                }
            }
        }

        if ($album_id > 0 && $group['cover'] !== null) {
            $art = new Art($album_id, 'album');
            $raw = @file_get_contents($this->path($group_id . '.cover'));
            if (!$art->has_db_info() && $raw !== false) {
                $art->insert($raw, $group['cover']);
            }
        }

        $item_state = $state['items'];
        $this->mutate(function (array $state) use ($published, $errors, $item_state, $group, $group_id): array {
            foreach (array_keys($published) as $item_id) {
                unset($state['items'][$item_id]);
            }

            foreach ($errors as $item_id => $error) {
                // a purge run while the file sat in the catalog forgot it; it is back, so it is listed again
                if (!isset($state['items'][$item_id])) {
                    $state['items'][$item_id]      = $item_state[$item_id];
                    $state['groups'][$group_id] ??= ['items' => []] + $group;
                    $state['groups'][$group_id]['items'][] = $item_id;
                }

                // kept until the next try, so a reload still shows why a file stayed behind
                $state['items'][$item_id]['error'] = $error['error'];
                if (isset($error['tags'])) {
                    $state['items'][$item_id]['tags'] = $error['tags'];
                }
            }

            return $this->prune($state);
        });

        return ['errors' => array_map(static fn(array $error): string => $error['error'], $errors), 'published' => $published];
    }

    /**
     * The albums in order with their files, and whether each album's artist and album already exist.
     *
     * @return list<array<string, mixed>>
     */
    public function read(Catalog_local $catalog): array
    {
        $state  = $this->load();
        $groups = [];
        foreach ($state['groups'] as $group_id => $group) {
            $artist_id = 0;
            if ($group['artist'] !== '') {
                $artist_id = (int) Artist::check($group['artist'], '', null, true);
            }

            // the year of the album is that of its files, or the lookup misses an album that has one
            $year     = (int) ($state['items'][$group['items'][0]]['year'] ?? 0);
            $album_id = 0;
            if ($artist_id > 0 && $group['album'] !== '') {
                $album_id = Album::check($catalog->getId(), $group['album'], $year, null, null, $artist_id, null, null, null, null, null, null, true);
            }

            $items = [];
            foreach ($group['items'] as $item_id) {
                $items[] = $state['items'][$item_id];
            }

            $groups[] = ['id' => (string) $group_id, 'artist_id' => $artist_id, 'album_id' => $album_id, 'cover' => $group['cover'] !== null, 'items' => $items] + $group;
        }

        return $groups;
    }

    /**
     * Drops staged files for good.
     *
     * @param string[] $item_ids
     */
    public function remove(array $item_ids): void
    {
        $this->mutate(function (array $state) use ($item_ids): array {
            foreach ($item_ids as $item_id) {
                if (isset($state['items'][$item_id])) {
                    @unlink($this->path($state['items'][$item_id]['file']));
                    unset($state['items'][$item_id]);
                }
            }

            return $this->prune($state);
        });
    }

    /**
     * Leaves the album without a cover, until a file dropped in it later brings its own.
     */
    public function removeCover(string $group_id): void
    {
        $this->mutate(fn(array $state): array => $this->writeCover($state, $group_id, null));
    }

    /**
     * Puts back the first cover found in the album's files, or none when they have no cover.
     */
    public function resetCover(string $group_id): void
    {
        // the files are read before the lock, as a drop in progress would wait on them
        $art   = null;
        $state = $this->load();
        foreach ($state['groups'][$group_id]['items'] ?? [] as $item_id) {
            $art = $this->fileArt($this->path($state['items'][$item_id]['file']));
            if ($art !== null) {
                break;
            }
        }

        $this->mutate(fn(array $state): array => $this->writeCover($state, $group_id, $art));
    }

    /**
     * Stores the albums the page sent back, known files and offered licenses only: a stale page adds nothing.
     *
     * @param array<mixed> $layout
     * @param int[] $license_ids
     */
    public function save(array $layout, array $license_ids): void
    {
        $this->mutate(function (array $state) use ($layout, $license_ids): array {
            $groups = [];
            $seen   = [];
            $was    = [];
            foreach ($state['groups'] as $group_id => $group) {
                foreach ($group['items'] as $item_id) {
                    $was[$item_id] = $group_id;
                }
            }

            foreach ($layout['groups'] ?? [] as $group) {
                $group_id = (string) ($group['id'] ?? '');
                if (!preg_match('/^[a-f0-9]{16}$/', $group_id)) {
                    continue;
                }

                $items = [];
                foreach ($group['items'] ?? [] as $item) {
                    $item_id = (string) ($item['id'] ?? '');
                    if (!isset($state['items'][$item_id]) || isset($seen[$item_id])) {
                        continue;
                    }

                    $seen[$item_id]           = true;
                    $items[]                  = $item_id;
                    $old                      = $state['items'][$item_id];
                    $state['items'][$item_id] = [
                        'title' => self::text($item['title'] ?? $old['title']),
                        'artist' => self::text($item['artist'] ?? $old['artist']),
                        'albumartist' => self::text($item['albumartist'] ?? $old['albumartist']),
                        // year and track are small columns of the song: a larger number fails the insert
                        'year' => max(0, min(9999, (int) ($item['year'] ?? $old['year']))),
                        'genre' => self::text($item['genre'] ?? $old['genre']),
                        'track' => max(0, min(32767, (int) ($item['track'] ?? $old['track']))),
                    ] + $old;
                }

                $license = '';
                if (in_array((int) ($group['license'] ?? 0), $license_ids, true)) {
                    $license = (string) (int) $group['license'];
                }

                // an album split off in the page takes the cover of the one its first track came from
                $cover = $state['groups'][$group_id]['cover'] ?? null;
                $kept  = $state['groups'][$group_id]['cover_kept'] ?? true;
                $from  = $was[$items[0] ?? ''] ?? '';
                if (
                    !isset($state['groups'][$group_id])
                    && ($state['groups'][$from]['cover'] ?? null) !== null
                    && copy($this->path($from . '.cover'), $this->path($group_id . '.cover'))
                ) {
                    $cover = $state['groups'][$from]['cover'];
                    $kept  = $state['groups'][$from]['cover_kept'] ?? true;
                }

                $groups[$group_id] = [
                    'album' => self::text($group['album'] ?? ''),
                    'artist' => self::text($group['artist'] ?? ''),
                    'license' => $license,
                    'cover' => $cover,
                    'cover_kept' => $kept,
                    'items' => $items,
                ];
            }

            // a file the page did not list keeps its place rather than being orphaned
            foreach ($state['groups'] as $group_id => $group) {
                foreach ($group['items'] as $item_id) {
                    if (!isset($seen[$item_id]) && isset($state['items'][$item_id])) {
                        $groups[$group_id] ??= ['items' => []] + $group;
                        $groups[$group_id]['items'][] = $item_id;
                    }
                }
            }

            $state['groups'] = $groups;

            return $this->prune($state);
        });
    }

    /**
     * Keeps a cover for an album until it is published, when its bytes are a jpeg, png, gif or webp image.
     */
    public function setCover(string $group_id, string $raw): bool
    {
        if (!in_array(Core::image_mime($raw), self::IMAGE_TYPES, true)) {
            return false;
        }

        $done = false;
        $this->mutate(function (array $state) use ($group_id, $raw, &$done): array {
            $state = $this->writeCover($state, $group_id, $raw);
            $done  = ($state['groups'][$group_id]['cover'] ?? null) !== null;

            return $state;
        });

        return $done;
    }

    /**
     * Takes a freshly posted file in, reads its tags and files it under the album they name.
     */
    public function stage(Catalog_local $catalog, UtilityFactoryInterface $utilityFactory, string $tmp_name, string $filename): bool
    {
        // two files of one drop arrive side by side, and the second finds the folder the first just made
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            return false;
        }

        $item_id = bin2hex(random_bytes(8));
        $file    = $item_id . '.' . strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $path    = $this->path($file);
        if (!move_uploaded_file($tmp_name, $path)) {
            return false;
        }

        $tags = $this->tags($catalog, $utilityFactory, $path, $filename);
        $art  = $this->fileArt($path);

        $this->mutate(function (array $state) use ($item_id, $file, $filename, $tags, $art, $path): array {
            $state['items'][$item_id] = [
                'id' => $item_id,
                'file' => $file,
                'filename' => Upload::clean_filename($filename),
                'size' => (int) filesize($path),
                'tags' => $tags,
                'title' => $tags['title'],
                'artist' => '',
                'albumartist' => '',
                'year' => $tags['year'],
                'genre' => $tags['genre'],
                'track' => $tags['track'],
            ];

            $album_artist = self::albumArtist($tags);
            $album        = mb_strtolower($tags['album']);
            $mine         = mb_strtolower($album_artist);

            // the files already waiting are compared by their tags, as the album fields may have been edited
            $group_id = null;
            $guest_of = null;
            foreach ($state['groups'] as $id => $group) {
                $exact = mb_strtolower($group['album']) === $album && mb_strtolower($group['artist']) === $mine;
                foreach ($group['items'] as $other) {
                    $other_tags = $state['items'][$other]['tags'];
                    if (mb_strtolower($other_tags['album']) !== $album) {
                        continue;
                    }

                    $theirs = mb_strtolower(self::albumArtist($other_tags));
                    if ($theirs === $mine) {
                        $exact = true;
                    }

                    // without an album artist tag a guest changes the track artist, not the album
                    if (
                        $album !== ''
                        && ($other_tags['albumartist'] === '' || $tags['albumartist'] === '')
                        && (
                            ($other_tags['albumartist'] === '' && $tags['albumartist'] === '')
                            || str_contains($theirs, $mine)
                            || str_contains($mine, $theirs)
                        )
                    ) {
                        $guest_of ??= (string) $id;
                    }
                }

                if ($exact) {
                    $group_id = (string) $id;
                    break;
                }
            }

            $group_id ??= $guest_of;
            // a real album artist tag names the album better than a track artist with its guests
            if ($group_id !== null && $tags['albumartist'] !== '') {
                foreach ($state['groups'][$group_id]['items'] as $other) {
                    $other_tags = $state['items'][$other]['tags'];
                    if ($other_tags['albumartist'] === '' && $other_tags['artist'] === $state['groups'][$group_id]['artist']) {
                        $state['groups'][$group_id]['artist'] = $tags['albumartist'];
                        break;
                    }
                }
            }

            if ($group_id === null) {
                $group_id                   = bin2hex(random_bytes(8));
                $state['groups'][$group_id] = ['album' => $tags['album'], 'artist' => $album_artist, 'license' => '', 'cover' => null, 'items' => []];
            }

            // in front of the first file that comes after it, leaving the order the user set alone
            $items    = $state['groups'][$group_id]['items'];
            $position = count($items);
            foreach ($items as $index => $other) {
                $other_tags = $state['items'][$other]['tags'];
                if ([$other_tags['disk'], $other_tags['track']] > [$tags['disk'], $tags['track']]) {
                    $position = $index;
                    break;
                }
            }

            array_splice($items, $position, 0, [$item_id]);
            $state['groups'][$group_id]['items'] = $items;

            if ($state['groups'][$group_id]['cover'] === null) {
                return $this->writeCover($state, $group_id, $art);
            }

            return $state;
        });

        return true;
    }

    /**
     * How many files the user still has to publish, and when the oldest of them will be deleted.
     *
     * @return array{files: int, expires: ?int}
     */
    public function summary(): array
    {
        $items  = $this->load()['items'];
        $oldest = null;
        foreach ($items as $item) {
            $time = @filemtime($this->path($item['file']));
            if ($time !== false) {
                $oldest = min($oldest ?? PHP_INT_MAX, $time);
            }
        }

        $summary = ['files' => count($items), 'expires' => null];
        if ($oldest !== null) {
            $summary['expires'] = $oldest + self::KEEP_DAYS * 86400;
        }

        return $summary;
    }

    /**
     * What the user changed on one file against its own tags, field by field.
     *
     * @param array<string, mixed> $item
     * @param array<string, mixed> $group
     * @return array<string, string>
     */
    private function changes(array $item, array $group): array
    {
        $tags    = $item['tags'];
        $changes = [];

        $tag_album_artist = self::albumArtist($tags);

        $album_artist = $group['artist'];
        if ($item['albumartist'] !== '') {
            $album_artist = $item['albumartist'];
        }

        if ($album_artist !== '' && $album_artist !== $tag_album_artist) {
            $changes['albumartist'] = $album_artist;
        }

        $fields = [
            'artist' => $item['artist'],
            'album' => $group['album'],
            'title' => $item['title'],
            'year' => (string) $item['year'],
            'genre' => $item['genre'],
            'track' => (string) $item['track'],
        ];
        foreach ($fields as $field => $value) {
            if ($value !== '' && $value !== '0' && $value !== (string) $tags[$field]) {
                $changes[$field] = $value;
            }
        }

        return $changes;
    }

    /**
     * Deletes the files older than the limit and forgets them.
     */
    private function expire(int $limit): void
    {
        $this->mutate(function (array $state) use ($limit): array {
            $kept = ['state.json' => true, 'state.lock' => true];
            foreach (array_keys($state['groups']) as $group_id) {
                $kept[$group_id . '.cover'] = true;
            }

            // a file the state never listed, left by a crash while it was being received, goes as well
            foreach (glob($this->path('*')) ?: [] as $file) {
                if (!isset($kept[basename($file)]) && (int) filemtime($file) < $limit) {
                    @unlink($file);
                }
            }

            return $this->prune($state);
        });
    }

    /**
     * The cover embedded in a file, when it is an image the page can show.
     */
    private function fileArt(string $path): ?string
    {
        $raw = MetaTagCollectorModule::gatherFileArt($path)[0]['raw'] ?? null;
        if ($raw === null || !in_array(Core::image_mime($raw), self::IMAGE_TYPES, true)) {
            return null;
        }

        return $raw;
    }

    /**
     * @return array{groups: array<string, array{album: string, artist: string, license: string, cover: ?string, cover_kept?: bool, items: string[]}>, items: array<string, array<string, mixed>>}
     */
    private function load(): array
    {
        $raw   = @file_get_contents($this->path('state.json'));
        $state = null;
        if ($raw !== false) {
            $state = json_decode($raw, true);
        }

        if (!is_array($state)) {
            return ['groups' => [], 'items' => []];
        }

        return $state + ['groups' => [], 'items' => []];
    }

    /**
     * Changes the state under a lock, renamed into place so a lockless reader never sees half of it.
     */
    private function mutate(callable $change): void
    {
        // stage() makes the folder: without one there is nothing to change
        $handle = @fopen($this->path('state.lock'), 'c');
        if ($handle === false) {
            return;
        }

        flock($handle, LOCK_EX);
        $state = $change($this->load());
        $temp  = $this->path('state.json.' . getmypid());
        if (file_put_contents($temp, json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE)) !== false) {
            rename($temp, $this->path('state.json'));
        }

        flock($handle, LOCK_UN);
        fclose($handle);
    }

    private function path(string $name): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . $name;
    }

    /**
     * Drops files whose audio has gone from the disk, empty albums and images no album has any more.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function prune(array $state): array
    {
        foreach ($state['items'] as $item_id => $item) {
            if (!is_file($this->path($item['file']))) {
                unset($state['items'][$item_id]);
            }
        }

        foreach ($state['groups'] as $group_id => $group) {
            $state['groups'][$group_id]['items'] = array_values(array_filter($group['items'], static fn(string $item_id): bool => isset($state['items'][$item_id])));
            if ($state['groups'][$group_id]['items'] === []) {
                unset($state['groups'][$group_id]);
            }
        }

        foreach (glob($this->path('*.cover')) ?: [] as $cover) {
            if (!isset($state['groups'][basename($cover, '.cover')])) {
                @unlink($cover);
            }
        }

        return $state;
    }

    /**
     * Moves one file into the catalog with what the page changed, or says why it could not.
     *
     * @param array<string, mixed> $item
     * @param array<string, mixed> $group
     * @return array{error: ?string, song: int, tags?: array<string, mixed>}
     */
    private function publishItem(Catalog_local $catalog, UtilityFactoryInterface $utilityFactory, User $user, array $item, array $group, string $targetdir, int $album_id): array
    {
        $base       = pathinfo($item['filename'], PATHINFO_FILENAME);
        $extension  = pathinfo($item['filename'], PATHINFO_EXTENSION);
        $wanted     = $targetdir . DIRECTORY_SEPARATOR . $item['filename'];
        $targetfile = $wanted;
        // two discs often name files alike: unlike the classic page, the second is numbered
        for ($number = 2; file_exists($targetfile) && $number < 100; $number++) {
            $targetfile = $targetdir . DIRECTORY_SEPARATOR . $base . ' (' . $number . ').' . $extension;
        }

        if (file_exists($targetfile)) {
            return ['error' => T_('A file with this name is already in the folder'), 'song' => 0];
        }

        $staged  = $this->path($item['file']);
        $changes = $this->changes($item, $group);
        // a missing title is read from the file name, now numbered: written, the song keeps its own title
        $numbered = $targetfile !== $wanted && $item['tags']['title'] === $base;
        $title    = $item['title'];
        if ($title === '') {
            $title = $base;
        }

        if ($numbered) {
            $changes['title'] ??= $title;
        }

        $left = $this->writeTags($catalog, $utilityFactory, $staged, $item, $changes);
        if ($numbered) {
            // a writer that says nothing would leave the numbered name, read back as the same title
            $left['title'] ??= $title;
        }

        // a file that stays keeps the tags just written, so the page shows those rather than the old ones
        if (!rename($staged, $targetfile)) {
            return ['error' => T_('The file could not be moved into the catalog'), 'song' => 0, 'tags' => $this->tags($catalog, $utilityFactory, $staged, $item['filename'])];
        }

        // what the tags could not carry goes through the catalog options and the song once it exists
        $request = ['license' => $group['license']];
        // a renamed album keeps its album artist; the option also names the song's, put back after the insert
        $album_artist = $left['albumartist'] ?? null;
        if ($album_artist === null && isset($left['album'])) {
            $album_artist = $changes['albumartist'] ?? self::albumArtist($item['tags']);
        }

        if ($album_artist !== null) {
            $request['artist_name'] = $album_artist;
            $left['artist'] ??= $changes['artist'] ?? $item['tags']['artist'];
        }

        if (isset($left['album'])) {
            // the album the first file of the group landed in, as a lookup by name would also match the year
            $request['album_name'] = $left['album'];
            if ($album_id > 0) {
                unset($request['album_name']);
                $request['album_id'] = $album_id;
            }
        }

        $song_id = 0;
        try {
            $added = Upload::add_to_catalog($catalog, $targetdir, $targetfile, $request, $user->getId(), $song_id);
        } catch (Throwable) {
            $added = false;
        }

        // a song made before a later step failed is in the catalog all the same, and stays there
        if (!$added && !$song_id) {
            // back where it waited, so the user can fix it and try again
            @rename($targetfile, $staged);

            return ['error' => T_('The file could not be added to the catalog'), 'song' => 0, 'tags' => $this->tags($catalog, $utilityFactory, $staged, $item['filename'])];
        }

        if ($song_id > 0) {
            $this->updateSong(new Song($song_id), $user, $left);
        }

        return ['error' => null, 'song' => (int) $song_id];
    }

    /**
     * What the catalog will read from a file, the file name standing in for a missing title as it does there.
     *
     * @return array{title: string, artist: string, albumartist: string, album: string, track: int, disk: int, year: int, genre: string, time: int, format: string, bitrate: int, rate: int, mode: string}
     */
    private function tags(Catalog_local $catalog, UtilityFactoryInterface $utilityFactory, string $path, string $filename): array
    {
        $tags = [];
        try {
            $vainfo = $utilityFactory->createVaInfo($path, $catalog->get_gather_types('music'));
            $vainfo->gather_tags();
            $tags = VaInfo::clean_tag_info($vainfo->tags, VaInfo::get_tag_type($vainfo->tags), $path);
        } catch (Throwable) {
            // an unreadable file still waits with its name, and the user can fill it in
        }

        $genre = $tags['genre'] ?? '';
        if (is_array($genre)) {
            $genre = implode(', ', $genre);
        }

        // without a title tag the catalog falls back on the file name, here the staged one, not the user's
        $title = self::text($tags['title'] ?? '');
        if ($title === '' || str_starts_with($title, pathinfo($path, PATHINFO_FILENAME))) {
            $title = pathinfo(Upload::clean_filename($filename), PATHINFO_FILENAME);
        }

        return [
            'title' => $title,
            'artist' => self::text($tags['artist'] ?? ''),
            'albumartist' => self::text($tags['albumartist'] ?? ''),
            'album' => self::text($tags['album'] ?? ''),
            'track' => (int) ($tags['track'] ?? 0),
            'disk' => (int) ($tags['disk'] ?? 0),
            'year' => (int) ($tags['year'] ?? 0),
            'genre' => self::text((string) $genre),
            'time' => (int) ($tags['time'] ?? 0),
            'format' => strtoupper(pathinfo(Upload::clean_filename($filename), PATHINFO_EXTENSION)),
            'bitrate' => (int) ($tags['bitrate'] ?? 0),
            'rate' => (int) ($tags['rate'] ?? 0),
            'mode' => (string) ($tags['mode'] ?? ''),
        ];
    }

    /**
     * What the file could not carry in its tags, set on the song the catalog made of it.
     *
     * @param array<string, string> $left
     */
    private function updateSong(Song $song, User $user, array $left): void
    {
        $data = array_intersect_key($left, array_flip(['title', 'track', 'year']));
        if (isset($left['artist'])) {
            // same rule as the upload page: never onto an artist another account owns
            $artist_id = (int) Upload::check_artist($left['artist'], $user->getId());
            $owner     = new Artist($artist_id)->get_user_owner();
            if ($artist_id > 0 && (!$owner || $owner === $user->getId())) {
                $data['artist'] = $artist_id;
            }
        }

        if ($data !== []) {
            $song->update($data);
            // the page lists the song as it is now, not as it was read before the change
            Song::remove_from_cache('song', $song->getId());
        }

        if (isset($left['genre'])) {
            Tag::update_tag_list($left['genre'], 'song', $song->getId(), true, $user->getId());
        }
    }

    /**
     * Gives an album the cover in these bytes, or takes its cover away for none.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function writeCover(array $state, string $group_id, ?string $raw): array
    {
        if (!isset($state['groups'][$group_id])) {
            return $state;
        }

        $state['groups'][$group_id]['cover']      = null;
        $state['groups'][$group_id]['cover_kept'] = true;
        @unlink($this->path($group_id . '.cover'));
        if ($raw !== null && file_put_contents($this->path($group_id . '.cover'), $raw) !== false) {
            $state['groups'][$group_id]['cover'] = Core::image_mime($raw);
            // a cover from the files is shown even when the server's art size limits will leave it out
            $state['groups'][$group_id]['cover_kept'] = Art::check_dimensions(Core::image_dimensions($raw));
        }

        return $state;
    }

    /**
     * Writes the changes into the file's tags, keeping its pictures, and returns those the file still lacks.
     *
     * @param array<string, mixed> $item
     * @param array<string, string> $changes
     * @return array<string, string>
     */
    private function writeTags(Catalog_local $catalog, UtilityFactoryInterface $utilityFactory, string $path, array $item, array $changes): array
    {
        if ($changes === [] || !VaInfo::canWriteTags($path)) {
            return $changes;
        }

        $vainfo   = $utilityFactory->createVaInfo($path);
        $result   = $vainfo->read_id3();
        $existing = VaInfo::existingTags($result);
        $format   = $result['fileformat'] ?? '';
        // a vorbis field may hold several values, id3v2.3 refuses a repeated text frame
        $ndata = array_map(array_values(...), $existing);
        $names = self::VORBIS_NAMES;
        if ($format === 'mp3') {
            $ndata = $vainfo->prepare_metadata_for_writing($existing);
            $names = self::ID3V2_NAMES;
        }

        $pictures = VaInfo::existingPictures($result);
        if ($pictures !== []) {
            $ndata['attached_picture'] = $pictures;
        }

        // a second date tag would come back over the year written: an id3v2.4 date is no id3v2.3 frame
        if (isset($changes['year'])) {
            unset($ndata['recording_time'], $ndata['year']);
        }

        foreach ($changes as $field => $value) {
            $ndata[$names[$field]] = [$value];
        }

        if ($format === 'mp3') {
            VaInfo::mergeId3v2Totals($ndata, $existing, (int) ($changes['track'] ?? $item['tags']['track']), (int) $item['tags']['disk']);
        }

        try {
            $vainfo->write_id3($ndata);
        } catch (Throwable) {
            return $changes;
        }

        // read back, as the writer says nothing when a tool is missing or a tag was refused
        $written = $this->tags($catalog, $utilityFactory, $path, $item['filename']);
        $left    = [];
        foreach ($changes as $field => $value) {
            if ((string) $written[$field] !== $value) {
                $left[$field] = $value;
            }
        }

        return $left;
    }
}
