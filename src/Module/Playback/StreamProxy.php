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

namespace Ampache\Module\Playback;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\System\Core;
use Ampache\Module\System\LegacyLogger;
use Ampache\Module\Util\UrlValidatorInterface;
use CurlHandle;
use Psr\Log\LoggerInterface;

/**
 * Streams a remote url back to the client instead of redirecting to it.
 *
 * The browser only ever sees this server, so a preview or a radio station is same-origin like any local song. That
 * matters because a `MediaElementSourceNode` cannot be undone once created: a cross-origin resource reaching the
 * web player's audio graph afterwards is silenced, which is what a mixed queue of local, radio and preview items hits.
 */
final readonly class StreamProxy implements StreamProxyInterface
{
    /** @var int How many redirects a proxied stream will follow, each one checked before it is connected to */
    private const int MAX_REDIRECTS = 10;

    /** @var int How many times a connection to the same (already-resolved) url is retried after it drops */
    private const int MAX_RETRIES = 3;

    /** @var int Pause between retries, so a station having a bad moment is not hammered while it recovers */
    private const int RETRY_DELAY_SECONDS = 1;

    public function __construct(
        private LoggerInterface $logger,
        private UrlValidatorInterface $urlValidator,
        private ConfigContainerInterface $configContainer,
    ) {}

    /**
     * The header line safe to pass on from a remote response, or null; a non-media content type is replaced so it never renders as a page
     */
    public function filterResponseHeader(string $header): ?string
    {
        $parts = explode(':', $header, 2);
        if (count($parts) < 2) {
            return null;
        }

        $name  = strtolower(trim($parts[0]));
        $value = trim($parts[1]);

        if (in_array($name, ['content-length', 'content-range', 'accept-ranges', 'last-modified'], true) || str_starts_with($name, 'icy-')) {
            return $parts[0] . ': ' . $value;
        }

        if ($name !== 'content-type') {
            return null;
        }

        $isMedia = preg_match('~^(audio|video)/[\w.+-]+\s*(;|$)|^(application/ogg|application/octet-stream|binary/octet-stream)\s*(;|$)~i', $value) === 1;

        return 'Content-Type: ' . ($isMedia ? $value : 'application/octet-stream');
    }

    public function getRequestHeaders(): array
    {
        // $_SERVER names a header whatever its casing, so an HTTP/2 client's `range` is still forwarded
        $reqheaders = [];
        if (!empty($_SERVER['HTTP_USER_AGENT'])) {
            $reqheaders[] = 'User-Agent: ' . $_SERVER['HTTP_USER_AGENT'];
        }

        if (!empty($_SERVER['HTTP_RANGE'])) {
            $reqheaders[] = 'Range: ' . $_SERVER['HTTP_RANGE'];
        }

        $reqheaders[] = 'X-Forwarded-For: ' . Core::get_user_ip();

        return $reqheaders;
    }

    public function proxy(string $url, bool $hasCredentials = false, array $authHeaders = []): bool
    {
        // some hosts kill a long-running php process, so an admin can force every caller back to a redirect
        if (!$hasCredentials && !$this->configContainer->getBool(ConfigurationKeyEnum::STREAM_PROXY, true)) {
            return false;
        }

        if (!function_exists('curl_version')) {
            return false;
        }

        // a station or a preview can hold this request open far longer than PHP's own execution time limit
        set_time_limit(0);

        // a mutable holder rather than a by-reference closure capture, so the write callback's read of a
        // value the header callback assigns later is typed by its declared property, not narrowed to the
        // literal null/false it holds at the point the closures are defined; one instance lives for the
        // whole call, so a reconnect after a drop still knows the client already has a response open
        $redirect = new StreamRedirect();
        $origin   = [parse_url($url, PHP_URL_SCHEME), parse_url($url, PHP_URL_HOST), parse_url($url, PHP_URL_PORT)];

        // only a catalog server holding a login is verified, many radio stations have a broken certificate chain
        $verify = $hasCredentials && !$this->configContainer->getBool(ConfigurationKeyEnum::SUBSONIC_DISABLE_SSL_VERIFY);

        // the url comes from a stored live_stream/remote row, so it is refetched from the network on every
        // play; each hop is followed by hand below rather than left to curl, so its own address can be
        // validated and pinned before connecting instead of curl re-resolving the hostname unchecked
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $target = $this->urlValidator->resolvePinnedTarget($url, $hasCredentials);
            if ($target === null) {
                $this->logger->warning(
                    'Stream proxy refusing url: ' . $this->redact($url),
                    [LegacyLogger::CONTEXT_TYPE => self::class]
                );

                return false;
            }

            $headers = ($origin === [parse_url($url, PHP_URL_SCHEME), parse_url($url, PHP_URL_HOST), parse_url($url, PHP_URL_PORT)])
                ? $authHeaders
                : [];

            for ($attempt = 0; $attempt <= self::MAX_RETRIES; $attempt++) {
                $curl = curl_init($url);
                if (!$curl) {
                    return $redirect->started;
                }

                $this->logger->debug(
                    'Stream proxy: ' . $this->redact($url),
                    [LegacyLogger::CONTEXT_TYPE => self::class]
                );

                $redirect->resetLocation();

                curl_setopt_array(
                    $curl,
                    [
                        CURLOPT_FAILONERROR => true,
                        CURLOPT_HTTPHEADER => array_merge($this->getRequestHeaders(), $headers),
                        CURLOPT_HEADER => false,
                        CURLOPT_RETURNTRANSFER => false,
                        CURLOPT_FOLLOWLOCATION => false,
                        CURLOPT_RESOLVE => [sprintf('%s:%d:%s', $target['host'], $target['port'], $target['address'])],
                        CURLOPT_WRITEFUNCTION => function (CurlHandle $curl, string $data) use ($redirect): int {
                            unset($curl);

                            // a redirect response's own body, if it has one, is never the media the client asked for
                            if ($redirect->location !== null) {
                                return strlen($data);
                            }

                            $redirect->started = true;
                            echo $data;
                            ob_flush();
                            flush();

                            return strlen($data);
                        },
                        // a catalog server answers a refused login with a document rather than a status, which is not a stream
                        CURLOPT_HEADERFUNCTION => fn(CurlHandle $curl, string $header): int => ($hasCredentials && preg_match('~^content-type:\s*(application/json|(text|application)/xml)~i', $header) === 1)
                            ? 0
                            : $this->captureHeader($curl, $header, $redirect),
                        CURLOPT_SSL_VERIFYPEER => $verify,
                        CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
                        // a radio station never ends, so the transfer must not time out
                        CURLOPT_TIMEOUT => 0,
                    ]
                );

                $success = curl_exec($curl) !== false;
                $error   = curl_error($curl);

                if ($redirect->location !== null) {
                    $url = $redirect->location;

                    continue 2;
                }

                if ($success) {
                    return true;
                }

                $this->logger->error(
                    'Stream proxy error: ' . $error,
                    [LegacyLogger::CONTEXT_TYPE => self::class]
                );

                // never sent a byte: the caller can still fall back to redirecting the client itself
                if (!$redirect->started) {
                    return false;
                }

                // already streaming: the client's response is already committed, so there is nothing left
                // to fall back to but reconnecting into it, and nothing to report if this was the last try
                if ($attempt === self::MAX_RETRIES) {
                    return true;
                }

                sleep(self::RETRY_DELAY_SECONDS);
            }
        }

        $this->logger->warning(
            'Stream proxy: too many redirects fetching ' . $this->redact($url),
            [LegacyLogger::CONTEXT_TYPE => self::class]
        );

        return false;
    }

    public function relay(string $url, ?array $requestHeaders = null): void
    {
        set_time_limit(0);
        ob_end_clean();

        if ($requestHeaders === null) {
            header('Access-Control-Allow-Origin: *');
            $requestHeaders = $this->getRequestHeaders();
        }

        // fetching it here rather than redirecting suits the clients that fail to follow a redirect
        $this->logger->debug(
            'Stream relay: ' . $url,
            [LegacyLogger::CONTEXT_TYPE => self::class]
        );

        $curl = curl_init($url);
        if ($curl === false) {
            return;
        }

        curl_setopt_array(
            $curl,
            [
                CURLOPT_FAILONERROR => true,
                CURLOPT_HTTPHEADER => $requestHeaders,
                CURLOPT_HEADER => false,
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_WRITEFUNCTION => static function (CurlHandle $curl, string $data): int {
                    unset($curl);
                    echo $data;
                    if (ob_get_level() > 0) {
                        ob_flush();
                    }

                    flush();

                    return strlen($data);
                },
                CURLOPT_HEADERFUNCTION => static function (CurlHandle $curl, string $header): int {
                    $rheader = trim($header);
                    $rhpart  = explode(':', $rheader);
                    if (count($rhpart) > 1) {
                        if ($rhpart[0] !== 'Transfer-Encoding') {
                            header($rheader);
                        }
                    } elseif (str_starts_with($header, 'HTTP/')) {
                        http_response_code(curl_getinfo($curl, CURLINFO_HTTP_CODE));
                    }

                    return strlen($header);
                },
                // Default trusted chain is crap anyway and currently no custom CA option
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_TIMEOUT => 0,
            ]
        );

        if (curl_exec($curl) === false) {
            $this->logger->error(
                'Stream relay error: ' . curl_error($curl),
                [LegacyLogger::CONTEXT_TYPE => self::class]
            );
        }
    }

    /**
     * Reads one response header line; a Location is recorded rather than followed, so the caller can validate
     * and pin the next hop itself instead of curl reconnecting to a hostname nobody re-checked
     */
    private function captureHeader(CurlHandle $curl, string $header, StreamRedirect $redirect): int
    {
        $rheader = trim($header);
        $rhpart  = explode(':', $rheader);
        // the status line carries no colon, and a range request has to keep its 206 rather than fall back to 200
        if (preg_match('~^HTTP/[\d.]+\s+(\d{3})~', $rheader, $matches) === 1) {
            http_response_code((int) $matches[1]);

            return strlen($header);
        }

        if (strcasecmp($rhpart[0], 'Location') === 0 && count($rhpart) > 1) {
            $redirect->location = $this->resolveRedirectLocation($curl, trim(substr($rheader, strlen($rhpart[0]) + 1)));

            return strlen($header);
        }

        // a reconnect's headers reach here too, but the client's response is already committed to the first
        // attempt's, and PHP would only warn that headers are already sent for no effect
        if (!$redirect->started) {
            $forward = $this->filterResponseHeader($rheader);
            if ($forward !== null) {
                header($forward);
                header('X-Content-Type-Options: nosniff');
                header("Content-Security-Policy: sandbox; default-src 'none'");
            }
        }

        return strlen($header);
    }

    /**
     * The url with any login or session values masked, so it can be logged
     */
    private function redact(string $url): string
    {
        return (string) preg_replace('/([?&](?:u|p|t|s|apiKey|ssid)=)[^&]*/', '$1***', $url);
    }

    /**
     * The absolute url a Location header points at, resolving a relative one against the url that answered it
     */
    private function resolveRedirectLocation(CurlHandle $curl, string $location): string
    {
        if ($location === '' || parse_url($location, PHP_URL_SCHEME) !== null) {
            return $location;
        }

        $base = parse_url(curl_getinfo($curl, CURLINFO_EFFECTIVE_URL));

        return sprintf(
            '%s://%s%s%s',
            $base['scheme'] ?? 'http',
            $base['host'] ?? '',
            isset($base['port']) ? ':' . $base['port'] : '',
            str_starts_with($location, '/') ? $location : '/' . $location
        );
    }
}
