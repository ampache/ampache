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

namespace Ampache\Module\Util\MusicBrainz;

use DateTimeImmutable;
use DateTimeZone;
use MusicBrainz\Exception;
use MusicBrainz\HttpAdapters\AbstractHttpAdapter;
use WpOrg\Requests\Exception as RequestsException;
use WpOrg\Requests\Requests;
use WpOrg\Requests\Response;

/**
 * The library's adapter with the wait between calls configurable, in hundredths, instead of a hardcoded second
 */
class ThrottledHttpAdapter extends AbstractHttpAdapter
{
    /** Errors about the request itself, the callers read the json of these. */
    private const array REQUEST_ERRORS = [400, 404];

    /** Errors that are likely to be gone after a short wait. */
    private const array RETRY_STATUS = [429, 502, 503, 504];

    private readonly int $throttle;

    /**
     * $retries is how often a temporary error is tried again, $maxRetryAfter the longest wait in seconds
     * that a server can ask for.
     */
    public function __construct(
        ?string $endpoint = null,
        int $throttle = 100,
        private readonly MusicBrainzStatus $status = new MusicBrainzStatus(),
        private readonly int $retries = 0,
        private readonly int $maxRetryAfter = 60,
    ) {
        // 0 stays a deliberate opt-out for a private mirror; anything else is clamped into the public
        // server's own safe range, so a stray admin-entered value can neither hammer it nor stall every call
        $this->throttle = ($throttle <= 0) ? 0 : max(100, min(1000, $throttle));

        $endpoint = trim((string) $endpoint);
        if ($endpoint !== '') {
            // a mirror typed as a bare host/IP is assumed plain http, never forced onto https
            if (!str_contains($endpoint, '://')) {
                $endpoint = 'http://' . $endpoint;
            }

            // an unusable url keeps the public server, the way the library does, rather than failing every scan
            if (
                in_array(parse_url($endpoint, PHP_URL_SCHEME), ['http', 'https'], true)
                && filter_var($endpoint, FILTER_VALIDATE_URL)
            ) {
                $this->endpoint = $endpoint;
            }
        }
    }

    /**
     * Perform an HTTP request on MusicBrainz
     *
     * @param array<string, string> $params
     * @param array<string, string> $options
     * @param bool $returnArray force json_decode to return an array instead of an object
     * @return array<array-key, mixed>|object
     * @throws Exception
     */
    public function call(
        string $path,
        array $params = [],
        array $options = [],
        bool $isAuthRequired = false,
        bool $returnArray = false,
    ): array|object {
        if (($options['user-agent'] ?? null) == '') {
            throw new Exception('You must set a valid User Agent before accessing the MusicBrainz API');
        }

        $url = $this->endpoint . '/' . $path;
        $i   = 0;
        foreach ($params as $name => $value) {
            $url .= ($i++ === 0) ? '?' : '&';
            // AbstractFilter already urlencodes the Lucene escaped Query parts, so don't do it twice
            $url .= $name . '=' . $value;
        }

        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => $options['user-agent'],
        ];

        $requestOptions = [];
        if ($isAuthRequired) {
            if (
                ($options['user'] ?? null) != null
                && ($options['password'] ?? null) != null
            ) {
                $requestOptions['auth'] = [$options['user'], $options['password']];
            } else {
                throw new Exception('Authentication is required');
            }
        }

        if ($this->status->isDown()) {
            $this->status->recordSkippedLookup();

            throw new Exception('MusicBrainz is not available, skipped ' . $path);
        }

        try {
            $request = $this->requestWithRetries($url, $headers, $requestOptions);
        } catch (RequestsException $error) {
            $this->status->recordFailure();

            throw new Exception('MusicBrainz request failed: ' . $error->getMessage(), 0, $error);
        }

        $code     = (int) $request->status_code;
        $response = json_decode($request->body, $returnArray);

        // a non-JSON body (seen from musicbrainz.org under load) decodes to null here.
        if (
            ($code >= 400 && !in_array($code, self::REQUEST_ERRORS, true))
            || (!is_array($response) && !is_object($response))
        ) {
            $this->status->recordFailure();

            throw new Exception(sprintf('MusicBrainz request to %s failed with HTTP %d', $url, $code), $code);
        }

        $this->status->recordSuccess();

        return $response;
    }

    /**
     * The only line that reaches the network, so a test can watch what call() does around it
     *
     * @param array<string, string> $headers
     * @param array<string, mixed> $options
     */
    protected function request(string $url, array $headers, array $options): Response
    {
        return Requests::get($url, $headers, $options);
    }

    protected function wait(float $seconds): void
    {
        usleep((int) ($seconds * 1000000));
    }

    /**
     * The header holds seconds or a date.
     */
    private function getRetryAfter(?Response $response): int
    {
        $header = trim((string) ($response?->headers['retry-after'] ?? ''));
        if (ctype_digit($header)) {
            return min($this->maxRetryAfter, (int) $header);
        }

        $date = DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $header, new DateTimeZone('UTC'));

        return ($date === false)
            ? 0
            : max(0, min($this->maxRetryAfter, $date->getTimestamp() - time()));
    }

    /**
     * Send the request again after 2, 4, 8... seconds while the error looks temporary.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed> $options
     * @throws RequestsException
     */
    private function requestWithRetries(string $url, array $headers, array $options): Response
    {
        for ($attempt = 1; ; $attempt++) {
            $response = null;
            $error    = null;
            try {
                $response = $this->request($url, $headers, $options);
                $reason   = 'HTTP ' . (int) $response->status_code;
            } catch (RequestsException $error) {
                $reason = $error->getMessage();
            }

            $isTemporary = !$response instanceof Response || in_array($response->status_code, self::RETRY_STATUS, true);
            if (!$isTemporary || $attempt > $this->retries) {
                break;
            }

            $seconds = max(2 ** $attempt, $this->throttle / 100, $this->getRetryAfter($response));
            debug_event(self::class, sprintf('MusicBrainz request failed (%s), trying again in %d seconds', $reason, $seconds), 3);
            $this->wait((float) $seconds);
        }

        $this->waitBeforeTheNextCall();

        if (!$response instanceof Response) {
            throw $error;
        }

        return $response;
    }

    private function waitBeforeTheNextCall(): void
    {
        // a mirror of your own is not bound by the rule the wait exists for, and can answer far below the
        // one call a second the public server allows: the setting counts hundredths, which usleep takes as micro
        if ($this->throttle > 0) {
            $this->wait($this->throttle / 100);
        }
    }
}
