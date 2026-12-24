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

// A fake Seafile server for `php -S`: logs each request to SEAFILE_LOG, api calls need the token "secret".
// While the SEAFILE_THROTTLE file holds a positive count, api calls get a 429 and the count goes down.

$path  = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
$query = [];
parse_str((string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_QUERY), $query);
file_put_contents((string) getenv('SEAFILE_LOG'), json_encode([$path, $query, $_SERVER['HTTP_RANGE'] ?? null]) . "\n", FILE_APPEND);

$files = [
    '/song.mp3' => str_repeat('a', 3000000),
    '/Été Bloom/CD 1/09 - Wishing Well.mp3' => 'wishing well',
];

if (str_starts_with($path, '/files/')) {
    $content = $files[rawurldecode(substr($path, 6))] ?? null;
    if ($content === null) {
        http_response_code(404);

        return;
    }

    if (preg_match('/^bytes=(\d+)-(\d+)$/', $_SERVER['HTTP_RANGE'] ?? '', $range)) {
        http_response_code(206);
        $content = substr($content, (int) $range[1], (int) $range[2] - (int) $range[1] + 1);
    }

    echo $content;

    return;
}

header('Content-Type: application/json');
if ($path === '/api2/auth-token/') {
    if (($_POST['username'] ?? '') !== 'me@example.com' || ($_POST['password'] ?? '') !== 'pass') {
        http_response_code(400);
        echo json_encode(['non_field_errors' => ['Unable to login with provided credentials.']]);

        return;
    }

    echo json_encode(['token' => 'secret']);

    return;
}

if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Token secret') {
    http_response_code(401);
    echo json_encode(['detail' => 'Invalid token']);

    return;
}

$throttle = (int) file_get_contents((string) getenv('SEAFILE_THROTTLE'));
if ($throttle > 0) {
    file_put_contents((string) getenv('SEAFILE_THROTTLE'), (string) ($throttle - 1));
    http_response_code(429);
    echo json_encode(['detail' => 'Request was throttled. Expected available in 0 seconds.']);

    return;
}

// a file entry as Seafile lists it: a recursive listing drops the trailing slash of parent_dir
$entry = static function (string $file, bool $recursive) use ($files): array {
    $parent = rtrim(dirname($file), '/') . '/';
    if ($recursive && $parent !== '/') {
        $parent = rtrim($parent, '/');
    }

    return ['type' => 'file', 'name' => basename($file), 'size' => strlen($files[$file]), 'parent_dir' => $parent];
};

if ($path === '/api2/repos/') {
    echo json_encode([['id' => 'other-id', 'name' => 'Other'], ['id' => 'music-id', 'name' => 'Music']]);
} elseif ($path === '/api/v2.1/repos/music-id/dir/' && ($query['recursive'] ?? '') === '1') {
    echo json_encode(['dirent_list' => array_map(static fn(string $file): array => $entry($file, true), array_keys($files))]);
} elseif ($path === '/api/v2.1/repos/music-id/dir/') {
    $listed = array_filter(array_keys($files), static fn(string $file): bool => rtrim(dirname($file), '/') . '/' === $query['p']);
    if ($listed === [] && $query['p'] !== '/') {
        http_response_code(404);
        echo json_encode(['error_msg' => 'Folder not found.']);

        return;
    }

    echo json_encode(['dirent_list' => array_map(static fn(string $file): array => $entry($file, false), array_values($listed))]);
} elseif ($path === '/api2/repos/music-id/file/' && isset($files[$query['p']])) {
    echo json_encode('http://' . $_SERVER['HTTP_HOST'] . '/files' . implode('/', array_map(rawurlencode(...), explode('/', $query['p']))));
} else {
    http_response_code(404);
    echo json_encode(['error_msg' => 'Not found.']);
}
