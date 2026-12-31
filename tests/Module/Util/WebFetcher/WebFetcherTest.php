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
use Ampache\Module\Util\UrlValidatorInterface;
use Ampache\Module\Util\WebFetcher\Exception\FetchFailedException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class WebFetcherTest extends TestCase
{
    private ConfigContainerInterface&MockObject $config;
    private CurlClientInterface&MockObject $curlClient;
    private string $destination;

    /** @var array<string, mixed> */
    private array $settings = [];

    private WebFetcher $subject;
    private UrlValidatorInterface&MockObject $urlValidator;

    public function testFetchFails(): void
    {
        $this->allowEverything();
        $this->curlClient->method('execute')
            ->willReturn(new CurlResult('', 404, '', 'HTTP status 404'));

        $this->expectException(FetchFailedException::class);
        $this->expectExceptionMessage('Error fetching url: http://some-host/');

        $this->subject->fetch('http://some-host/');
    }

    public function testFetchRefusesUnsafeUrl(): void
    {
        $this->urlValidator->method('resolvePinnedTarget')->willReturn(null);
        $this->curlClient->expects(static::never())->method('execute');

        $this->expectException(FetchFailedException::class);
        $this->expectExceptionMessage('Refusing to fetch url');

        $this->subject->fetch('http://169.254.169.254/');
    }

    public function testFetchSendsTheExpectedOptions(): void
    {
        $this->allowEverything();

        $this->curlClient->expects(static::once())
            ->method('execute')
            ->willReturnCallback(static function (array $options): CurlResult {
                self::assertSame('http://some-host/', $options[CURLOPT_URL]);
                self::assertSame('Ampache/1.2.3', $options[CURLOPT_USERAGENT]);
                self::assertSame(['some-host:80:203.0.113.10'], $options[CURLOPT_RESOLVE]);
                self::assertSame(CURLPROTO_HTTP | CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
                self::assertFalse($options[CURLOPT_FOLLOWLOCATION]);
                self::assertSame(300, $options[CURLOPT_TIMEOUT]);
                self::assertArrayNotHasKey(CURLOPT_PROXY, $options);

                return new CurlResult('some-result');
            });

        self::assertSame('some-result', $this->subject->fetch('http://some-host/'));
    }

    public function testFetchToFileDownloadsAfterARedirect(): void
    {
        $this->allowEverything();

        $this->curlClient->expects(static::exactly(2))
            ->method('execute')
            ->willReturnCallback(static function (array $options): CurlResult {
                if ($options[CURLOPT_URL] === 'http://some-host/') {
                    fwrite($options[CURLOPT_FILE], 'moved');

                    return new CurlResult('', 302, 'http://some-host/file');
                }

                self::assertSame('http://some-host/file', $options[CURLOPT_REFERER]);
                fwrite($options[CURLOPT_FILE], 'content');

                return new CurlResult();
            });

        $this->subject->fetchToFile('http://some-host/', $this->destination);

        self::assertStringEqualsFile($this->destination, 'content');
        self::assertFileDoesNotExist($this->destination . '.part');
    }

    public function testFetchToFileLeavesNothingBehindOnFailure(): void
    {
        $this->allowEverything();
        $this->curlClient->method('execute')
            ->willReturnCallback(static function (array $options): CurlResult {
                fwrite($options[CURLOPT_FILE], 'partial');

                return new CurlResult('', 200, '', 'connection reset');
            });

        try {
            $this->subject->fetchToFile('http://some-host/', $this->destination);
            self::fail('expected the download to fail');
        } catch (FetchFailedException $error) {
            self::assertStringContainsString('connection reset', $error->getMessage());
        }

        self::assertFileDoesNotExist($this->destination);
        self::assertFileDoesNotExist($this->destination . '.part');
    }

    public function testFetchToFileRestartsWhenTheServerCannotResume(): void
    {
        $this->allowEverything();
        file_put_contents($this->destination . '.part', 'old');

        $this->curlClient->expects(static::exactly(2))
            ->method('execute')
            ->willReturnCallback(static function (array $options): CurlResult {
                if (isset($options[CURLOPT_RESUME_FROM])) {
                    return new CurlResult('', 200, '', 'cannot resume');
                }

                fwrite($options[CURLOPT_FILE], 'content');

                return new CurlResult();
            });

        $this->subject->fetchToFile('http://some-host/', $this->destination);

        self::assertStringEqualsFile($this->destination, 'content');
    }

    public function testFetchToFileResumesAPartialDownload(): void
    {
        $this->allowEverything();
        file_put_contents($this->destination . '.part', 'con');

        $this->curlClient->expects(static::exactly(2))
            ->method('execute')
            ->willReturnCallback(static function (array $options): CurlResult {
                self::assertSame(3, $options[CURLOPT_RESUME_FROM]);

                if ($options[CURLOPT_URL] === 'http://some-host/') {
                    fwrite($options[CURLOPT_FILE], 'moved');

                    return new CurlResult('', 302, 'http://some-host/file');
                }

                fwrite($options[CURLOPT_FILE], 'tent');

                return new CurlResult('', 206);
            });

        $this->subject->fetchToFile('http://some-host/', $this->destination);

        self::assertStringEqualsFile($this->destination, 'content');
    }

    public function testFetchUsesTheProxy(): void
    {
        $this->allowEverything();
        $this->settings = [
            ConfigurationKeyEnum::PROXY_HOST => 'proxy',
            ConfigurationKeyEnum::PROXY_PORT => '3128',
            ConfigurationKeyEnum::PROXY_USER => 'user',
            ConfigurationKeyEnum::PROXY_PASS => 'pass',
        ];

        $this->curlClient->expects(static::once())
            ->method('execute')
            ->willReturnCallback(static function (array $options): CurlResult {
                self::assertSame('proxy', $options[CURLOPT_PROXY]);
                self::assertSame(3128, $options[CURLOPT_PROXYPORT]);
                self::assertSame('user:pass', $options[CURLOPT_PROXYUSERPWD]);

                return new CurlResult();
            });

        $this->subject->fetch('http://some-host/');
    }

    public function testFetchValidatesEveryRedirectTarget(): void
    {
        $redirect = 'http://169.254.169.254/latest/meta-data/';

        $this->urlValidator->expects(static::exactly(2))
            ->method('resolvePinnedTarget')
            ->willReturnCallback(static fn(string $uri): ?array => ($uri === $redirect)
                ? null
                : ['host' => 'some-host', 'port' => 80, 'address' => '203.0.113.10']);
        $this->curlClient->expects(static::once())
            ->method('execute')
            ->willReturn(new CurlResult('', 302, $redirect));

        $this->expectException(FetchFailedException::class);
        $this->expectExceptionMessage(sprintf('Refusing to fetch url: %s', $redirect));

        $this->subject->fetch('http://some-host/');
    }

    protected function setUp(): void
    {
        $this->config       = $this->createMock(ConfigContainerInterface::class);
        $this->curlClient   = $this->createMock(CurlClientInterface::class);
        $this->urlValidator = $this->createMock(UrlValidatorInterface::class);
        $this->destination  = sys_get_temp_dir() . '/' . uniqid('webfetcher', true);

        $this->config->method('getVersion')->willReturn('1.2.3');
        $this->config->method('get')->willReturnCallback(fn(string $key): mixed => $this->settings[$key] ?? null);

        $this->subject = new WebFetcher(
            $this->config,
            $this->curlClient,
            $this->createMock(LoggerInterface::class),
            $this->urlValidator
        );
    }

    protected function tearDown(): void
    {
        @unlink($this->destination);
        @unlink($this->destination . '.part');
    }

    private function allowEverything(): void
    {
        $this->urlValidator->method('resolvePinnedTarget')
            ->willReturn(['host' => 'some-host', 'port' => 80, 'address' => '203.0.113.10']);
    }
}
