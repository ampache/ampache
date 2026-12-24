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

use JsonException;
use Override;
use Throwable;
use WpOrg\Requests\Requests;

/**
 * Talks to a slskd server over its REST API; slskd is on the admin's own network, so no proxy is used
 */
final readonly class SlskdClient implements SlskdClientInterface
{
    private const int REUSE_WITHIN = 6 * 3600;
    private const int SEARCH_POLL  = 3;
    private const int SEARCH_WAIT  = 45;

    public function __construct(
        private string $url,
        private string $apiKey,
    ) {}

    #[Override]
    public function downloads(string $peer): array
    {
        $result = $this->call('GET', '/api/v0/transfers/downloads/' . rawurlencode($peer));

        $transfers = [];
        foreach ((array) ($result['directories'] ?? []) as $directory) {
            foreach ((array) ($directory['files'] ?? []) as $file) {
                $transfers[] = [
                    'id' => (string) $file['id'],
                    'filename' => (string) $file['filename'],
                    'state' => (string) ($file['state'] ?? ''),
                ];
            }
        }

        return $transfers;
    }

    #[Override]
    public function enqueue(string $peer, array $files): array
    {
        $result = $this->call('POST', '/api/v0/transfers/downloads/' . rawurlencode($peer), $files);

        $queued = [];
        foreach ((array) ($result['enqueued'] ?? []) as $transfer) {
            $queued[] = [
                'filename' => (string) $transfer['filename'],
                'size' => (int) ($transfer['size'] ?? 0),
                'id' => (string) $transfer['id'],
            ];
        }

        return $queued;
    }

    #[Override]
    public function search(string $text): array
    {
        $searchId = $this->completedSearch($text);

        if ($searchId === null) {
            $created = $this->call('POST', '/api/v0/searches', [
                'searchText' => $text,
                'searchTimeout' => self::SEARCH_WAIT * 1000,
                'filterResponses' => true,
                'minimumResponseFileCount' => 1,
            ]);

            $searchId = (string) ($created['id'] ?? '');
            if ($searchId === '') {
                throw new SlskdException('slskd did not return a search id');
            }
        }

        $path   = '/api/v0/searches/' . rawurlencode($searchId);
        $waited = 0;
        do {
            $search = $this->call('GET', $path . '?includeResponses=true');
            if (!empty($search['isComplete'])) {
                break;
            }

            sleep(self::SEARCH_POLL);
            $waited += self::SEARCH_POLL;
        } while ($waited <= self::SEARCH_WAIT + self::SEARCH_POLL);

        if (empty($search['isComplete'])) {
            // slskd only hands over the responses of a finished search, so a slow one is stopped to collect what it found
            try {
                $this->call('PUT', $path);
            } catch (SlskdException) {
                // the search may have finished on its own just now
            }

            $search = $this->call('GET', $path . '?includeResponses=true');
        }

        $responses = [];
        foreach ((array) ($search['responses'] ?? []) as $response) {
            $files = [];
            foreach ((array) ($response['files'] ?? []) as $file) {
                $files[] = ['filename' => (string) $file['filename'], 'size' => (int) ($file['size'] ?? 0)];
            }

            $responses[] = [
                'username' => (string) ($response['username'] ?? ''),
                'hasFreeUploadSlot' => (bool) ($response['hasFreeUploadSlot'] ?? false),
                'uploadSpeed' => (int) ($response['uploadSpeed'] ?? 0),
                'queueLength' => (int) ($response['queueLength'] ?? 0),
                'files' => $files,
            ];
        }

        return $responses;
    }

    /**
     * @param null|array<mixed> $body
     * @return array<mixed>
     */
    private function call(string $method, string $path, ?array $body = null): array
    {
        $headers = ['X-API-Key' => $this->apiKey, 'Accept' => 'application/json'];
        $data    = '';
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $data                    = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $url     = $this->url . $path;
        $options = ['timeout' => 60];

        try {
            $response = match ($method) {
                'POST' => Requests::post($url, $headers, $data, $options),
                'PUT' => Requests::put($url, $headers, $data, $options),
                'DELETE' => Requests::delete($url, $headers, $options),
                default => Requests::get($url, $headers, $options),
            };
        } catch (Throwable $throwable) {
            throw new SlskdException('slskd request failed: ' . $throwable->getMessage(), 0, $throwable);
        }

        if (!$response->success) {
            throw new SlskdException(sprintf('slskd answered %d to %s %s', $response->status_code, $method, $path));
        }

        if (trim($response->body) === '') {
            return [];
        }

        try {
            $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw new SlskdException('slskd returned unreadable JSON', 0, $jsonException);
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * The id of a search for this text that slskd still holds from a recent attempt, so it is read or awaited rather than repeated
     */
    private function completedSearch(string $text): ?string
    {
        foreach ($this->call('GET', '/api/v0/searches') as $search) {
            if (
                is_array($search)
                && strcasecmp((string) ($search['searchText'] ?? ''), $text) === 0
                && (time() - (int) strtotime((string) ($search['startedAt'] ?? ''))) < self::REUSE_WITHIN
            ) {
                return (string) ($search['id'] ?? '') ?: null;
            }
        }

        return null;
    }
}
