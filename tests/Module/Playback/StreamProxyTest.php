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
use Ampache\MockeryTestCase;
use Ampache\Module\Util\UrlValidatorInterface;
use Psr\Log\LoggerInterface;

class StreamProxyTest extends MockeryTestCase
{
    /** @var array<string, mixed> */
    private array $savedServer = [];

    public function testFilterResponseHeaderDropsCookiesAndOtherHeaders(): void
    {
        $proxy = $this->subject();

        self::assertNull($proxy->filterResponseHeader('Set-Cookie: a=b; Path=/'));
        self::assertNull($proxy->filterResponseHeader('Content-Security-Policy: none'));
        self::assertNull($proxy->filterResponseHeader('Location: http://example.com'));
    }

    public function testFilterResponseHeaderKeepsStreamingHeaders(): void
    {
        $proxy = $this->subject();

        self::assertSame('Content-Length: 12', $proxy->filterResponseHeader('Content-Length: 12'));
        self::assertSame('icy-name: Radio', $proxy->filterResponseHeader('icy-name: Radio'));
        self::assertSame('Content-Type: audio/mpeg', $proxy->filterResponseHeader('Content-Type: audio/mpeg'));
    }

    public function testFilterResponseHeaderNeutralisesAPageContentType(): void
    {
        $proxy = $this->subject();

        self::assertSame('Content-Type: application/octet-stream', $proxy->filterResponseHeader('Content-Type: text/html'));
        self::assertSame('Content-Type: application/octet-stream', $proxy->filterResponseHeader('Content-Type: image/svg+xml'));
    }

    /** An iOS client over HTTP/2 got the whole file back for a range request (#4574) */
    public function testGetRequestHeadersForwardsTheClientRange(): void
    {
        $_SERVER['HTTP_RANGE']      = 'bytes=0-1';
        $_SERVER['HTTP_USER_AGENT'] = 'AppleCoreMedia/1.0.0';

        $headers = $this->subject()->getRequestHeaders();

        self::assertContains('Range: bytes=0-1', $headers);
        self::assertContains('User-Agent: AppleCoreMedia/1.0.0', $headers);
    }

    public function testGetRequestHeadersSendsNoRangeForAWholeFileRequest(): void
    {
        unset($_SERVER['HTTP_RANGE']);

        self::assertSame([], preg_grep('/^Range:/', $this->subject()->getRequestHeaders()));
    }

    public function testProxyWithCredentialsAllowsTheLanWhateverStreamProxySays(): void
    {
        $url       = 'http://192.168.1.2/rest/stream.view?u=name&p=secret&id=1';
        $logger    = $this->mock(LoggerInterface::class);
        $validator = $this->mock(UrlValidatorInterface::class);
        $config    = $this->mock(ConfigContainerInterface::class);

        $config->shouldNotReceive('getBool')->with(ConfigurationKeyEnum::STREAM_PROXY, true);
        $config->shouldReceive('getBool')->with(ConfigurationKeyEnum::SUBSONIC_DISABLE_SSL_VERIFY)->once()->andReturnFalse();
        $validator->shouldReceive('resolvePinnedTarget')->with($url, true)->once()->andReturnNull();
        $logger->shouldReceive('warning')
            ->withArgs(static fn(string $message): bool => !str_contains($message, 'secret') && !str_contains($message, 'u=name'))
            ->once();

        self::assertFalse(new StreamProxy($logger, $validator, $config)->proxy($url, true));
    }

    /** An iOS client over HTTP/2 got the whole file back for a range request (#4574) */
    public function testRelayForwardsTheClientHeadersAndSendsTheBody(): void
    {
        $_SERVER['HTTP_RANGE'] = 'bytes=0-1';

        $router = tempnam(sys_get_temp_dir(), 'relay');
        file_put_contents($router, '<?php echo $_SERVER["HTTP_RANGE"] ?? "no range";');
        $socket  = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $server = proc_open([PHP_BINARY, '-S', $address, $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

        try {
            for ($try = 0; $try < 100 && !@fsockopen('tcp://' . $address); ++$try) {
                usleep(20000);
            }

            // relay drops one buffer and flushes the next into the outermost, where the body is read
            ob_start();
            ob_start();
            ob_start();
            $proxy = new StreamProxy($this->createStub(LoggerInterface::class), $this->createStub(UrlValidatorInterface::class), $this->createStub(ConfigContainerInterface::class));
            $proxy->relay('http://' . $address . '/');
            ob_end_clean();

            self::assertSame('bytes=0-1', ob_get_clean());
        } finally {
            proc_terminate($server);
            unlink($router);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->savedServer = $_SERVER;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->savedServer;

        parent::tearDown();
    }

    private function subject(): StreamProxy
    {
        return new StreamProxy(
            $this->mock(LoggerInterface::class),
            $this->mock(UrlValidatorInterface::class),
            $this->mock(ConfigContainerInterface::class),
        );
    }
}
