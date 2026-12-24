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

// A fake Dropbox for `php -S`, serving both the api and the content host. Each request is logged to DROPBOX_LOG.
// The refresh token "refresh" and the code "code" are good; each token request hands out a new access token, and
// only the latest one is accepted. While the DROPBOX_THROTTLE file holds a positive count, calls get a 429.

$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = (string) file_get_contents('php://input');
$arg  = (string) ($_SERVER['HTTP_DROPBOX_API_ARG'] ?? '');
file_put_contents((string) getenv('DROPBOX_LOG'), json_encode([$path, $_SERVER['HTTP_AUTHORIZATION'] ?? null, $_SERVER['HTTP_RANGE'] ?? null, $body, $arg]) . "\n", FILE_APPEND);

$tokens = getenv('DROPBOX_LOG') . '.token';
$answer = static function (int $status, array $json): void {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($json);
};

if ($path === '/oauth2/token') {
    if (($_POST['refresh_token'] ?? '') === 'flaky') {
        $answer(503, ['error' => 'temporarily_unavailable']);

        return true;
    }

    $good = ($_POST['grant_type'] ?? '') === 'refresh_token'
        ? ($_POST['refresh_token'] ?? '') === 'refresh'
        : ($_POST['code'] ?? '') === 'code';
    if (!$good || ($_POST['client_id'] ?? '') !== 'key' || ($_POST['client_secret'] ?? '') !== 'secret') {
        $answer(400, ['error' => 'invalid_grant', 'error_description' => 'refresh token is invalid or revoked']);

        return true;
    }

    $token = 'access' . ((int) @file_get_contents($tokens) + 1);
    file_put_contents($tokens, substr($token, 6));
    $answer(200, ['access_token' => $token, 'refresh_token' => 'refresh', 'expires_in' => 14400]);

    return true;
}

if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer access' . (int) @file_get_contents($tokens)) {
    $answer(401, ['error_summary' => 'expired_access_token/']);

    return true;
}

$throttle = (int) @file_get_contents((string) getenv('DROPBOX_THROTTLE'));
if ($throttle > 0) {
    file_put_contents((string) getenv('DROPBOX_THROTTLE'), (string) ($throttle - 1));
    header('Retry-After: 1');
    $answer(429, ['error_summary' => 'too_many_requests/']);

    return true;
}

$files = [
    '/Music/song.mp3' => str_repeat('a', 3000000),
    '/Music/Été/CD 1/09 - Wishing Well.mp3' => 'wishing well',
];
$entry = static fn(string $name): array => ['.tag' => 'file', 'name' => basename($name), 'path_display' => $name, 'size' => strlen($files[$name])];

$json = json_decode($body, true) ?: json_decode($arg, true) ?: [];
switch ($path) {
    case '/2/files/list_folder':
        if ($json['path'] !== '/Music') {
            $answer(409, ['error_summary' => 'path/not_found/']);

            return true;
        }

        $answer(200, ['entries' => [['.tag' => 'folder', 'name' => 'Été', 'path_display' => '/Music/Été'], $entry('/Music/song.mp3')], 'cursor' => 'page2', 'has_more' => true]);

        return true;
    case '/2/files/list_folder/continue':
        $answer(200, ['entries' => [$entry('/Music/Été/CD 1/09 - Wishing Well.mp3')], 'cursor' => 'end', 'has_more' => false]);

        return true;
    case '/2/files/get_metadata':
    case '/2/files/download':
        if (!isset($files[$json['path']])) {
            $answer(409, ['error_summary' => 'path/not_found/']);

            return true;
        }

        if ($path === '/2/files/get_metadata') {
            $answer(200, $entry($json['path']));

            return true;
        }

        $content = $files[$json['path']];
        if (preg_match('/bytes=0-(\d+)/', (string) ($_SERVER['HTTP_RANGE'] ?? ''), $range)) {
            http_response_code(206);
            $content = substr($content, 0, (int) $range[1] + 1);
        }

        echo $content;

        return true;
}

$answer(400, ['error_summary' => 'unknown endpoint ' . $path]);

return true;
