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
use Ampache\Module\Util\UtilityFactoryInterface;
use Ampache\Module\Util\WebFetcher\Exception\FetchFailedException;
use Curl\Curl;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use SEEC\PhpUnit\Helper\ConsecutiveParams;

class WebFetcherTest extends TestCase
{
    use ConsecutiveParams;

    private ConfigContainerInterface&MockObject $config;
    private LoggerInterface&MockObject $logger;
    private WebFetcher $subject;
    private UrlValidatorInterface&MockObject $urlValidator;
    private UtilityFactoryInterface&MockObject $utilityFactory;

    public function testFetchFails(): void
    {
        $uri       = 'some-uri';
        $version   = '4.5.6';
        $proxyHost = 'some-proxy-host';
        $proxyPort = 'some-proxy-port';

        $curl = $this->createMock(Curl::class);

        static::expectException(FetchFailedException::class);
        static::expectExceptionMessage(sprintf('Error fetching url: %s', $uri));

        $this->utilityFactory->expects(static::once())
            ->method('createCurl')
            ->willReturn($curl);

        $curl->expects(static::once())
            ->method('setProtocols')
            ->with(CURLPROTO_HTTP | CURLPROTO_HTTPS);
        $curl->expects(static::once())
            ->method('setRedirectProtocols')
            ->with(CURLPROTO_HTTP | CURLPROTO_HTTPS);
        $curl->expects(static::once())
            ->method('setUserAgent')
            ->with(sprintf('Ampache/%s', $version));
        $curl->expects(static::once())
            ->method('setOpt')
            ->with(CURLOPT_RESOLVE, ['some-host:80:203.0.113.10']);
        $curl->expects(static::once())
            ->method('setProxy')
            ->with($proxyHost, $proxyPort, null, null);
        $curl->expects(static::once())
            ->method('setTimeout')
            ->with(300);
        $curl->expects(static::once())
            ->method('get')
            ->with($uri);
        $curl->expects(static::once())
            ->method('close');

        $this->config->expects(static::once())
            ->method('getVersion')
            ->willReturn($version);
        $this->config->expects(static::exactly(4))
            ->method('get')
            ->with(...self::withConsecutive(
                [ConfigurationKeyEnum::PROXY_HOST],
                [ConfigurationKeyEnum::PROXY_PORT],
                [ConfigurationKeyEnum::PROXY_USER],
                [ConfigurationKeyEnum::PROXY_PASS],
            ))
            ->willReturn($proxyHost, $proxyPort, '', '');

        $this->logger->expects(static::once())
            ->method('debug')
            ->with(
                sprintf('Fetching url: %s', $uri),
                [LegacyLogger::CONTEXT_TYPE => WebFetcher::class]
            );

        $curl->error = true;

        $this->subject->fetch($uri);
    }

    public function testFetchFetchesWithProxy(): void
    {
        $uri       = 'some-uri';
        $result    = 'some-result';
        $version   = '4.5.6';
        $proxyUser = 'some-proxy-user';
        $proxyPass = 'some-proxy-pass';
        $proxyHost = 'some-proxy-host';
        $proxyPort = 'some-proxy-port';

        $curl = $this->createMock(Curl::class);

        $this->utilityFactory->expects(static::once())
            ->method('createCurl')
            ->willReturn($curl);

        $curl->expects(static::once())
            ->method('setProtocols')
            ->with(CURLPROTO_HTTP | CURLPROTO_HTTPS);
        $curl->expects(static::once())
            ->method('setRedirectProtocols')
            ->with(CURLPROTO_HTTP | CURLPROTO_HTTPS);
        $curl->expects(static::once())
            ->method('setUserAgent')
            ->with(sprintf('Ampache/%s', $version));
        $curl->expects(static::once())
            ->method('setOpt')
            ->with(CURLOPT_RESOLVE, ['some-host:80:203.0.113.10']);
        $curl->expects(static::once())
            ->method('setProxy')
            ->with($proxyHost, $proxyPort, $proxyUser, $proxyPass);
        $curl->expects(static::once())
            ->method('get')
            ->with($uri);
        $curl->expects(static::once())
            ->method('close');

        $this->config->expects(static::once())
            ->method('getVersion')
            ->willReturn($version);
        $this->config->expects(static::exactly(4))
            ->method('get')
            ->with(...self::withConsecutive(
                [ConfigurationKeyEnum::PROXY_HOST],
                [ConfigurationKeyEnum::PROXY_PORT],
                [ConfigurationKeyEnum::PROXY_USER],
                [ConfigurationKeyEnum::PROXY_PASS],
            ))
            ->willReturn($proxyHost, $proxyPort, $proxyUser, $proxyPass);

        $this->logger->expects(static::once())
            ->method('debug')
            ->with(
                sprintf('Fetching url: %s', $uri),
                [LegacyLogger::CONTEXT_TYPE => WebFetcher::class]
            );

        $curl->rawResponse = $result;

        self::assertSame(
            $result,
            $this->subject->fetch($uri)
        );
    }

    public function testFetchRefusesUnsafeUrl(): void
    {
        $uri = 'http://169.254.169.254/latest/meta-data/';

        $subject = new WebFetcher(
            $this->config,
            $this->utilityFactory,
            $this->logger,
            $validator = $this->createMock(UrlValidatorInterface::class)
        );

        $validator->expects(static::once())
            ->method('resolvePinnedTarget')
            ->with($uri)
            ->willReturn(null);

        // nothing may reach curl at all
        $this->utilityFactory->expects(static::never())
            ->method('createCurl');

        static::expectException(FetchFailedException::class);
        static::expectExceptionMessage(sprintf('Refusing to fetch url: %s', $uri));

        $subject->fetch($uri);
    }

    public function testFetchToFileDownloads(): void
    {
        $uri                 = 'some-uri';
        $destinationFilePath = 'some-path';
        $version             = '1.2.3';

        $curl = $this->createMock(Curl::class);

        $this->config->expects(static::once())
            ->method('getVersion')
            ->willReturn($version);

        $this->utilityFactory->expects(static::once())
            ->method('createCurl')
            ->willReturn($curl);

        $curl->expects(static::once())
            ->method('setProtocols')
            ->with(CURLPROTO_HTTP | CURLPROTO_HTTPS);
        $curl->expects(static::once())
            ->method('setRedirectProtocols')
            ->with(CURLPROTO_HTTP | CURLPROTO_HTTPS);
        $curl->expects(static::once())
            ->method('setUserAgent')
            ->with(sprintf('Ampache/%s', $version));
        $curl->expects(static::once())
            ->method('setOpt')
            ->with(CURLOPT_RESOLVE, ['some-host:80:203.0.113.10']);
        $curl->expects(static::once())
            ->method('setReferer')
            ->with($uri);
        $curl->expects(static::once())
            ->method('download')
            ->with($uri, $destinationFilePath)
            ->willReturn(true);
        $curl->expects(static::once())
            ->method('close');

        $this->logger->expects(static::once())
            ->method('notice')
            ->with(
                sprintf('Download to file completed: %s', $destinationFilePath),
                [LegacyLogger::CONTEXT_TYPE => WebFetcher::class]
            );

        $this->subject->fetchToFile($uri, $destinationFilePath);
    }

    public function testFetchToFileRefusesUnsafeUrl(): void
    {
        $uri = 'http://127.0.0.1:8080/admin';

        $subject = new WebFetcher(
            $this->config,
            $this->utilityFactory,
            $this->logger,
            $validator = $this->createMock(UrlValidatorInterface::class)
        );

        $validator->expects(static::once())
            ->method('resolvePinnedTarget')
            ->with($uri)
            ->willReturn(null);

        $this->utilityFactory->expects(static::never())
            ->method('createCurl');

        static::expectException(FetchFailedException::class);
        static::expectExceptionMessage(sprintf('Refusing to fetch url: %s', $uri));

        $subject->fetchToFile($uri, 'some-path');
    }

    public function testFetchToFileThrowsIfFetchErrors(): void
    {
        $uri                 = 'some-uri';
        $destinationFilePath = 'some-path';
        $version             = '1.2.3';

        $curl = $this->createMock(Curl::class);

        static::expectException(FetchFailedException::class);
        static::expectExceptionMessage(sprintf('Error downloading to file: %s', $destinationFilePath));

        $this->config->expects(static::once())
            ->method('getVersion')
            ->willReturn($version);

        $this->utilityFactory->expects(static::once())
            ->method('createCurl')
            ->willReturn($curl);

        $curl->expects(static::once())
            ->method('setProtocols')
            ->with(CURLPROTO_HTTP | CURLPROTO_HTTPS);
        $curl->expects(static::once())
            ->method('setRedirectProtocols')
            ->with(CURLPROTO_HTTP | CURLPROTO_HTTPS);
        $curl->expects(static::once())
            ->method('setUserAgent')
            ->with(sprintf('Ampache/%s', $version));
        $curl->expects(static::once())
            ->method('setOpt')
            ->with(CURLOPT_RESOLVE, ['some-host:80:203.0.113.10']);
        $curl->expects(static::once())
            ->method('setReferer')
            ->with($uri);
        $curl->expects(static::once())
            ->method('download')
            ->with($uri, $destinationFilePath)
            ->willReturn(false);
        $curl->expects(static::once())
            ->method('close');

        $this->subject->fetchToFile($uri, $destinationFilePath);
    }

    public function testFetchValidatesEveryRedirectTarget(): void
    {
        $uri      = 'https://feed.example/rss';
        $redirect = 'http://169.254.169.254/latest/meta-data/';
        $version  = '1.2.3';

        $curl = $this->createMock(Curl::class);

        $subject = new WebFetcher(
            $this->config,
            $this->utilityFactory,
            $this->logger,
            $validator = $this->createMock(UrlValidatorInterface::class)
        );

        $this->utilityFactory->expects(static::once())
            ->method('createCurl')
            ->willReturn($curl);

        $validator->expects(static::exactly(2))
            ->method('resolvePinnedTarget')
            ->with(...self::withConsecutive([$uri], [$redirect]))
            ->willReturn(['host' => 'some-host', 'port' => 80, 'address' => '203.0.113.10'], null);

        $curl->expects(static::once())
            ->method('get')
            ->with($uri);
        $curl->expects(static::once())
            ->method('getResponseHeaders')
            ->willReturn(['Location' => $redirect]);
        $curl->httpStatusCode = 302;

        $this->config->method('getVersion')
            ->willReturn($version);

        static::expectException(FetchFailedException::class);
        static::expectExceptionMessage(sprintf('Refusing to fetch url: %s', $redirect));

        $subject->fetch($uri);
    }

    protected function setUp(): void
    {
        $this->config         = $this->createMock(ConfigContainerInterface::class);
        $this->utilityFactory = $this->createMock(UtilityFactoryInterface::class);
        $this->logger         = $this->createMock(LoggerInterface::class);
        $this->urlValidator   = $this->createMock(UrlValidatorInterface::class);

        // the fetch tests are about the curl setup, so the url is allowed unless a test says otherwise
        $this->urlValidator->method('resolvePinnedTarget')
            ->willReturn(['host' => 'some-host', 'port' => 80, 'address' => '203.0.113.10']);

        $this->subject = new WebFetcher(
            $this->config,
            $this->utilityFactory,
            $this->logger,
            $this->urlValidator
        );
    }
}
