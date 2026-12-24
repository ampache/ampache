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

namespace Ampache\Module\Catalog;

use Ampache\Module\System\Core;
use RuntimeException;
use stdClass;
use WpOrg\Requests\Exception as RequestsException;
use WpOrg\Requests\Hooks;
use WpOrg\Requests\Requests;
use WpOrg\Requests\Response;

/**
 * The few Dropbox api v2 calls a catalog needs, signed with an access token renewed from the refresh token
 */
final class DropboxClient
{
    /** files bigger than this are only fetched in part when Ampache just wants their tags or art */
    public const int PARTIAL_BYTES = 2097152;

    /** a call throttled this many times gives up, so a scan cannot hang on a busy Dropbox */
    private const int THROTTLE_TRIES = 5;

    private string $accessToken = '';

    public function __construct(
        private readonly string $appKey,
        private readonly string $secret,
        private readonly string $refreshToken,
        private readonly string $apiUrl = 'https://api.dropboxapi.com',
        private readonly string $contentUrl = 'https://content.dropboxapi.com',
    ) {}

    /**
     * Trades the code Dropbox shows after "Allow" for the refresh token the catalog keeps
     * @throws RuntimeException
     */
    public static function exchangeCode(string $appKey, string $secret, string $code, string $apiUrl = 'https://api.dropboxapi.com'): string
    {
        $answer = self::token($apiUrl, ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $appKey, 'client_secret' => $secret]);
        if (!is_string($answer->refresh_token ?? null)) {
            throw new RuntimeException('Dropbox answered the code without a refresh token');
        }

        return $answer->refresh_token;
    }

    /**
     * POSTs through the configured proxy; a network failure throws like an error status, with code 0
     * @param array<string, string> $headers
     * @param array<string, string>|string|null $body
     * @param array<string, mixed> $options
     * @throws RuntimeException
     */
    private static function send(string $url, array $headers, array|string|null $body, array $options = []): Response
    {
        try {
            return Requests::post($url, $headers, $body, Core::requests_options($options + ['timeout' => 60]));
        } catch (RequestsException $requestsException) {
            throw new RuntimeException($requestsException->getMessage(), 0, $requestsException);
        }
    }

    /**
     * Both the code exchange and the token renewal end here; a refusal throws Dropbox's own explanation
     * @param array<string, string> $form
     * @throws RuntimeException
     */
    private static function token(string $apiUrl, array $form): stdClass
    {
        $response = self::send($apiUrl . '/oauth2/token', [], $form);
        $answer   = json_decode($response->body);
        if (!$response->success || !$answer instanceof stdClass) {
            throw new RuntimeException((string) ($answer->error_description ?? $answer->error ?? $response->body), (int) $response->status_code);
        }

        return $answer;
    }

    /**
     * Writes a file, or its first PARTIAL_BYTES, straight to $outfile; false when Dropbox does not send it
     * @throws RuntimeException when Dropbox no longer accepts the catalog, code 401
     */
    public function download(string $path, string $outfile, bool $partial = false): bool
    {
        $headers = ['Dropbox-API-Arg' => (string) json_encode(['path' => $path])];
        if ($partial) {
            $headers['Range'] = 'bytes=0-' . (self::PARTIAL_BYTES - 1);
        }

        // a whole song can outlast any fixed limit, so only a download that stalls for a minute gives up
        $hooks = new Hooks();
        $hooks->register('curl.before_send', static function ($handle): void {
            curl_setopt_array($handle, [CURLOPT_TIMEOUT => 0, CURLOPT_LOW_SPEED_LIMIT => 1, CURLOPT_LOW_SPEED_TIME => 60]);
        });

        try {
            $this->post($this->contentUrl . '/2/files/download', $headers, null, ['hooks' => $hooks, 'filename' => $outfile]);
        } catch (RuntimeException $runtimeException) {
            if (is_file($outfile)) {
                unlink($outfile);
            }

            if ($runtimeException->getCode() === 401) {
                throw $runtimeException;
            }

            debug_event(self::class, 'download ' . $path . ': ' . $runtimeException->getMessage(), 3);

            return false;
        }

        return true;
    }

    /**
     * The metadata of a file or folder, null when Dropbox has nothing at that path
     * @throws RuntimeException
     */
    public function getMetadata(string $path): ?stdClass
    {
        try {
            return $this->rpc('/2/files/get_metadata', ['path' => $path]);
        } catch (RuntimeException $runtimeException) {
            if ($runtimeException->getCode() === 409 && str_contains($runtimeException->getMessage(), 'not_found')) {
                return null;
            }

            throw $runtimeException;
        }
    }

    /**
     * Every file under a folder and its subfolders, following Dropbox's pages
     * @return stdClass[]
     * @throws RuntimeException
     */
    public function listFiles(string $path): array
    {
        // Dropbox names the root "" and refuses "/"
        $page  = $this->rpc('/2/files/list_folder', ['path' => rtrim($path, '/'), 'recursive' => true]);
        $files = [];
        while (true) {
            foreach ($page->entries as $entry) {
                if ($entry->{'.tag'} === 'file') {
                    $files[] = $entry;
                }
            }

            if (!$page->has_more) {
                return $files;
            }

            $page = $this->rpc('/2/files/list_folder/continue', ['cursor' => $page->cursor]);
        }
    }

    /**
     * Renews an expired token once and waits out throttling; any other error throws its HTTP status as code
     * @param array<string, string> $headers
     * @param array<string, mixed> $options
     * @throws RuntimeException
     */
    private function post(string $url, array $headers, ?string $body, array $options = []): Response
    {
        $renewed   = false;
        $throttled = 0;
        while (true) {
            if ($this->accessToken === '') {
                try {
                    $this->accessToken = (string) (self::token($this->apiUrl, ['grant_type' => 'refresh_token', 'refresh_token' => $this->refreshToken, 'client_id' => $this->appKey, 'client_secret' => $this->secret])->access_token ?? '');
                } catch (RuntimeException $runtimeException) {
                    // only Dropbox refusing the refresh token disconnects the catalog, an outage does not
                    $code = $runtimeException->getCode();
                    if ($code === 400) {
                        $code = 401;
                    }

                    throw new RuntimeException($runtimeException->getMessage(), $code, $runtimeException);
                }
            }

            $response = self::send($url, $headers + ['Authorization' => 'Bearer ' . $this->accessToken], $body, $options);
            if ($response->status_code === 401 && !$renewed) {
                $this->accessToken = '';
                $renewed           = true;

                continue;
            }

            if ($response->status_code === 429 && ++$throttled < self::THROTTLE_TRIES) {
                $secs = (int) ($response->headers['retry-after'] ?? 1);
                debug_event(self::class, sprintf('Throttled by Dropbox, waiting %d seconds.', $secs), 5);
                sleep($secs);

                continue;
            }

            if (!$response->success) {
                // a download writes its body to the file, Dropbox's explanation included
                $error = $response->body;
                if (isset($options['filename']) && is_file((string) $options['filename'])) {
                    $error = (string) file_get_contents((string) $options['filename']);
                }

                throw new RuntimeException((string) (json_decode($error)->error_summary ?? $error), (int) $response->status_code);
            }

            return $response;
        }
    }

    /**
     * An api call answered with json; anything else, such as an html error page, throws
     * @param array<string, mixed> $arguments
     * @throws RuntimeException
     */
    private function rpc(string $endpoint, array $arguments): stdClass
    {
        $answer = json_decode($this->post($this->apiUrl . $endpoint, ['Content-Type' => 'application/json'], (string) json_encode($arguments))->body);
        if (!$answer instanceof stdClass) {
            throw new RuntimeException('Dropbox answered ' . $endpoint . ' with something else than json');
        }

        return $answer;
    }
}
