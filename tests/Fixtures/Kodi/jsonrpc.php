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

// A fake Kodi JSON-RPC endpoint for `php -S`: logs each call to KODI_LOG, rejected ones included,
// and answers like Kodi 21. A method named in the KODI_FAIL file gets a JSON-RPC error.

$request = json_decode((string) file_get_contents('php://input'), true);
file_put_contents((string) getenv('KODI_LOG'), json_encode([$request['method'], $request['params']]) . "\n", FILE_APPEND);

if (($_SERVER['PHP_AUTH_USER'] ?? '') !== 'kodi' || ($_SERVER['PHP_AUTH_PW'] ?? '') !== 'secret') {
    http_response_code(401);

    return;
}

header('Content-Type: application/json');
if (in_array($request['method'], file((string) getenv('KODI_FAIL'), FILE_IGNORE_NEW_LINES) ?: [], true)) {
    echo json_encode(['id' => $request['id'], 'jsonrpc' => '2.0', 'error' => ['code' => -32100, 'message' => 'Failed to execute method.']]);

    return;
}

$results = [
    'JSONRPC.Ping' => 'pong',
    'Application.GetProperties' => ['volume' => 42],
    'Player.GetActivePlayers' => [['playerid' => 0, 'type' => 'audio']],
    'Player.GetItem' => ['item' => ['file' => 'http://example.com/2.mp3', 'label' => 'Two']],
    'Player.GetProperties' => ['speed' => 0, 'repeat' => 'all', 'shuffled' => true, 'position' => 1],
    'Playlist.GetItems' => [
        'limits' => ['start' => 0, 'end' => 2, 'total' => 2],
        'items' => [['file' => 'http://example.com/1.mp3', 'label' => 'One'], ['file' => 'http://example.com/2.mp3', 'label' => 'Two']],
    ],
];

echo json_encode(['id' => $request['id'], 'jsonrpc' => '2.0', 'result' => $results[$request['method']] ?? 'OK']);
