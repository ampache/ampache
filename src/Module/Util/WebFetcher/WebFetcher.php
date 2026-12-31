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

namespace Ampache\Module\Util\WebFetcher;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\System\LegacyLogger;
use Ampache\Module\Util\UrlValidatorInterface;
use Ampache\Module\Util\WebFetcher\Exception\FetchFailedException;
use Psr\Log\LoggerInterface;

/**
 * Provides functionality for downloading web-content
 */
final readonly class WebFetcher implements WebFetcherInterface
{
    /** @var int How many redirects a fetch will follow, each one checked before it is followed */
    private const int MAX_REDIRECTS = 10;
    /** @var int Curl operation timeout in seconds */
    private const int TIMEOUT = 300;

    public function __construct(
        private ConfigContainerInterface $config,
        private CurlClientInterface $curlClient,
        private LoggerInterface $logger,
        private UrlValidatorInterface $urlValidator,
    ) {}

    /**
     * Fetches and returns the uris content
     *
     * @throws FetchFailedException
     */
    public function fetch(string $uri): string
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $target = $this->assertFetchable($uri);

            $this->logger->debug(
                sprintf('Fetching url: %s', $uri),
                [LegacyLogger::CONTEXT_TYPE => self::class]
            );

            $result = $this->curlClient->execute(
                $this->getOptions($target) + [CURLOPT_URL => $uri, CURLOPT_RETURNTRANSFER => true]
            );

            $location = $this->getRedirect($result);
            if ($location !== null) {
                $uri = $location;
                continue;
            }

            if ($result->error !== '') {
                throw new FetchFailedException(
                    sprintf('Error fetching url: %s', $uri)
                );
            }

            return $result->body;
        }

        throw new FetchFailedException(
            sprintf('Too many redirects fetching url: %s', $uri)
        );
    }

    /**
     * Fetches the uris content and saves it directly to a file
     *
     * @throws FetchFailedException
     */
    public function fetchToFile(
        string $uri,
        string $destinationFilePath,
    ): void {
        // only a complete download takes the destination name, and a part left by a killed process is resumed
        $partFilePath = $destinationFilePath . '.part';

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $target = $this->assertFetchable($uri);

            clearstatcache(true, $partFilePath);
            $offset = is_file($partFilePath) ? (int) filesize($partFilePath) : 0;
            $handle = @fopen($partFilePath, 'ab');
            if ($handle === false) {
                throw new FetchFailedException(
                    sprintf('Error downloading to file: %s. Reason: the file cannot be written', $destinationFilePath)
                );
            }

            $options = $this->getOptions($target) + [CURLOPT_URL => $uri, CURLOPT_REFERER => $uri, CURLOPT_FILE => $handle];
            if ($offset > 0) {
                $options[CURLOPT_RESUME_FROM] = $offset;
            }

            $result   = $this->curlClient->execute($options);
            $location = $this->getRedirect($result);
            if ($location !== null) {
                // the redirect body is not part of the file
                ftruncate($handle, $offset);
                fclose($handle);
                $uri = $location;
                continue;
            }

            fclose($handle);

            // a server that cannot resume gets asked for the whole file instead
            if ($offset > 0 && $result->error !== '') {
                @unlink($partFilePath);
                continue;
            }

            if ($result->error !== '' || !@rename($partFilePath, $destinationFilePath)) {
                @unlink($partFilePath);

                throw new FetchFailedException(
                    sprintf('Error downloading to file: %s. Reason: %s', $destinationFilePath, $result->error)
                );
            }

            $this->logger->notice(
                sprintf('Download to file completed: %s', $destinationFilePath),
                [LegacyLogger::CONTEXT_TYPE => self::class]
            );

            return;
        }

        throw new FetchFailedException(
            sprintf('Too many redirects downloading url: %s', $uri)
        );
    }

    /**
     * Refuses a url the server must not request on someone else's behalf, and returns the address to pin the
     * connection to, so a name that resolves differently between this check and curl's own lookup can't slip
     * a private address past it
     *
     * @return array{host: string, port: int, address: string}
     * @throws FetchFailedException
     */
    private function assertFetchable(string $uri): array
    {
        $target = $this->urlValidator->resolvePinnedTarget($uri);
        if ($target === null) {
            $this->logger->warning(
                sprintf('Refusing to fetch url: %s', $uri),
                [LegacyLogger::CONTEXT_TYPE => self::class]
            );

            throw new FetchFailedException(
                sprintf('Refusing to fetch url: %s', $uri)
            );
        }

        return $target;
    }

    /**
     * The curl options shared by every request
     *
     * @param array{host: string, port: int, address: string} $target
     * @return array<int, mixed>
     */
    private function getOptions(array $target): array
    {
        $proxyHost = $this->config->get(ConfigurationKeyEnum::PROXY_HOST);
        $proxyPort = $this->config->get(ConfigurationKeyEnum::PROXY_PORT);
        $proxyUser = $this->config->get(ConfigurationKeyEnum::PROXY_USER);
        $proxyPass = $this->config->get(ConfigurationKeyEnum::PROXY_PASS);

        $options = [
            // php pins these to http/https already; setting them keeps that true whatever the runtime allows
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_USERAGENT => sprintf('Ampache/%s', $this->config->getVersion()),
            // pins the connection to the validated address, so curl's own DNS lookup can't be answered differently
            CURLOPT_RESOLVE => [sprintf('%s:%d:%s', $target['host'], $target['port'], $target['address'])],
        ];

        if ($proxyHost && $proxyPort) {
            $options[CURLOPT_PROXY]     = $proxyHost;
            $options[CURLOPT_PROXYPORT] = (int) $proxyPort;

            if ((string) $proxyUser !== '' && (string) $proxyPass !== '') {
                $options[CURLOPT_PROXYUSERPWD] = $proxyUser . ':' . $proxyPass;
            }
        }

        return $options;
    }

    /**
     * The absolute url a redirect response points at, or null when the response is not a redirect
     *
     * Redirects are followed by hand because curl would follow them without asking whether the target may be reached.
     */
    private function getRedirect(CurlResult $result): ?string
    {
        if ($result->status < 300 || $result->status > 399 || $result->redirectUrl === '') {
            return null;
        }

        return $result->redirectUrl;
    }
}
