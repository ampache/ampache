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

use Ampache\Module\Catalog\Catalog;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Exception;

class FileSystem
{
    protected ?string $base = null;

    /**
     * fs constructor.
     * @throws Exception
     */
    public function __construct(string $base)
    {
        $this->base = $this->real($base);
        if ($this->base === '' || $this->base === '0') {
            throw new Exception('Base directory does not exist');
        }
    }

    /**
     * @return array{id: string}
     * @throws Exception
     */
    public function copy(string $fs_id, string $par, User $user): array
    {
        $dir = $this->path($fs_id);
        $this->check($dir, $user);
        $par = $this->path($par);
        $this->check($par, $user);
        $new = explode(DIRECTORY_SEPARATOR, $dir);
        $new = array_pop($new);
        $new = $par . DIRECTORY_SEPARATOR . $new;
        if (is_file($new) || is_dir($new)) {
            throw new Exception('Path already exists: ' . $new);
        }

        if (is_dir($dir)) {
            mkdir($new, 0775);
            foreach (array_diff(scandir($dir) ?: [], [".", ".."]) as $file) {
                $this->copy($this->id($dir . DIRECTORY_SEPARATOR . $file), $this->id($new), $user);
            }
        }

        if (is_file($dir)) {
            copy($dir, $new);
        }

        return ['id' => $this->id($new)];
    }

    /**
     * @return array{id: string}
     * @throws Exception
     */
    public function create(string $fs_id, string $name, bool $mkdir = false): array
    {
        $dir = $this->path($fs_id);
        debug_event('fs.ajax', 'create ' . $fs_id . ' ' . $name, 5);
        if (!$this->isValidName($name)) {
            throw new Exception('Invalid name: ' . $name);
        }

        if ($mkdir) {
            mkdir($dir . DIRECTORY_SEPARATOR . $name, 0775);
        } else {
            file_put_contents($dir . DIRECTORY_SEPARATOR . $name, '');
        }

        return ['id' => $this->id($dir . DIRECTORY_SEPARATOR . $name)];
    }

    /**
     * @return array{type: string, content: string}
     * @throws Exception
     */
    public function data(string $fs_id): array
    {
        if (strpos($fs_id, ":")) {
            $fs_id = array_map($this->id(...), explode(':', $fs_id));

            return [
                'type' => 'multiple',
                'content' => 'Multiple selected: ' . implode(' ', $fs_id)
            ];
        }

        $dir = $this->path($fs_id);
        if (is_dir($dir)) {
            return [
                'type' => 'folder',
                'content' => $fs_id
            ];
        }

        if (is_file($dir)) {
            $ext = (str_contains($dir, '.'))
                ? substr($dir, strrpos($dir, '.') + 1)
                : '';
            $dat            = ['type' => $ext];
            $dat['content'] = 'File not recognized: ' . $this->id($dir);

            return $dat;
        }

        throw new Exception('Not a valid selection: ' . $dir);
    }

    /**
     * @return array<int, array{
     *     title: string,
     *     children?: array<array{
     *         title: string,
     *         key: string,
     *         lazy: bool
     *     }>,
     *     key: string,
     *     expanded?: bool,
     *     lazy: bool,
     * }>|array<array{
     *     title: string,
     *     key: string,
     *     lazy: bool
     * }>
     * @throws Exception
     */
    public function lst(string $fs_id, bool $with_root = false): array
    {
        $dir = $this->path($fs_id);
        $lst = @scandir($dir);
        if (!$lst) {
            throw new Exception('Could not list path: ' . $dir);
        }

        $res = [];
        foreach ($lst as $item) {
            if (in_array($item, ['.', '..', null], true)) {
                continue;
            }

            if (!$this->isValidName($item)) {
                continue;
            }

            $fullPath = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($fullPath)) {
                $res[] = [
                    'title' => $item,
                    'key' => $this->id($fullPath),
                    'lazy' => true
                ];
            }
        }

        usort($res, fn($a, $b) => strcasecmp((string) $a['title'], (string) $b['title']));
        if ($with_root
        && $this->id($dir) === '/') {
            return [
                [
                    'title' => basename((string) $this->base),
                    'children' => $res,
                    'key' => '/',
                    'expanded' => true,
                    'lazy' => true
                ]
            ];
        }

        return $res;
    }

    /**
     * @return array{id: string}
     * @throws Exception
     */
    public function move(string $fs_id, string $par, User $user): array
    {
        $dir = $this->path($fs_id);
        $this->check($dir, $user);
        $par = $this->path($par);
        $this->check($par, $user);
        $new = explode(DIRECTORY_SEPARATOR, $dir);
        $new = array_pop($new);
        $new = $par . DIRECTORY_SEPARATOR . $new;
        rename($dir, $new);

        return ['id' => $this->id($new)];
    }

    /**
     * @return array{status: string}
     * @throws Exception
     */
    public function remove(string $fs_id, User $user): array
    {
        $dir = $this->path($fs_id);
        if ($dir === $this->base) {
            throw new Exception('Cannot remove root');
        }

        if (is_dir($dir)) {
            foreach (array_diff(scandir($dir) ?: [], [".", ".."]) as $file) {
                $this->remove($this->id($dir . DIRECTORY_SEPARATOR . $file), $user);
            }

            if (!rmdir($dir)) {
                throw new Exception('Cannot remove dir');
            }
        }

        if (is_file($dir)) {
            $object_id = Catalog::get_id_from_file($dir, 'song');
            $song      = new Song($object_id);
            if ($song->isNew()) {
                throw new Exception('File is not in catalog');
            }

            if ($user->getId() !== $song->get_user_owner()) {
                throw new Exception('You do not have permission to delete this file');
            }

            if (!unlink($dir)) {
                throw new Exception('Cannot remove file');
            }
        }

        return ['status' => 'OK'];
    }

    /**
     * @return array{id: string}
     * @throws Exception
     */
    public function rename(string $fs_id, string $name, User $user): array
    {
        $dir = $this->path($fs_id);

        $this->check($dir, $user);

        if ($this->base && $dir === $this->base) {
            throw new Exception('Cannot rename root');
        }

        if (!$this->isValidName($name)) {
            throw new Exception('Invalid name: ' . $name);
        }

        $new = explode(DIRECTORY_SEPARATOR, $dir);
        array_pop($new);
        $new[] = $name;
        $new   = implode(DIRECTORY_SEPARATOR, $new);
        if (is_file($new) || is_dir($new)) {
            throw new Exception('Path already exists: ' . $new);
        }

        rename($dir, $new);

        return ['id' => $this->id($new)];
    }

    /**
     * check
     * @throws Exception
     */
    protected function check(string $dir, User $user): void
    {
        if (is_dir($dir)) {
            foreach (array_diff(scandir($dir) ?: [], [".", ".."]) as $file) {
                $this->check($dir . DIRECTORY_SEPARATOR . $file, $user);
            }
        }

        if (is_file($dir)) {
            // only a cataloged song carries ownership; art and not-yet-scanned files are no one's to guard
            $object_id = Catalog::get_id_from_file($dir, 'song');
            if ($object_id > 0 && new Song($object_id)->get_user_owner() !== $user->getId()) {
                throw new Exception('You do not have permission to manage this folder');
            }
        }
    }

    /**
     * id
     * @throws Exception
     */
    protected function id(string $path): string
    {
        $path = $this->real($path);
        $path = substr($path, strlen((string) $this->base));
        $path = str_replace(DIRECTORY_SEPARATOR, '/', $path);
        $path = trim($path, '/');

        return strlen($path) !== 0
            ? $path
            : '/';
    }

    /**
     * One path segment: no separator, no control character and not only dots. Accents, apostrophes and the
     * like are real album and artist names; the tree shows titles as text, so they need no further filtering.
     */
    protected function isValidName(string $name): bool
    {
        return $name !== ''
            && preg_match('/^\.+$/', $name) !== 1
            && preg_match('/[\/\\\\\x00-\x1f\x7f]/', $name) !== 1;
    }

    /**
     * path
     * @throws Exception
     */
    protected function path(string $fs_id): string
    {
        $fs_id = str_replace('/', DIRECTORY_SEPARATOR, $fs_id);
        $fs_id = trim($fs_id, DIRECTORY_SEPARATOR);

        return $this->real($this->base . DIRECTORY_SEPARATOR . $fs_id);
    }

    /**
     * @throws Exception
     */
    protected function real(string $path): string
    {
        $temp = realpath($path);
        if (!$temp) {
            throw new Exception('Path does not exist');
        }

        if (
            !in_array($this->base, [null, '', '0'], true)
            && $temp !== $this->base
            && !str_starts_with($temp, $this->base . DIRECTORY_SEPARATOR)
        ) {
            throw new Exception('Path is not inside base');
        }

        return $temp;
    }
}
