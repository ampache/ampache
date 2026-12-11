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

use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Drives DropboxClient against the fake server tests/Fixtures/Dropbox/api.php run by `php -S`.
 */
class DropboxClientTest extends TestCase
{
    private static string $log;
    private static int $port;

    /** @var resource|false */
    private static $server = false;

    private static string $throttle;
    private static string $tmp;

    public static function setUpBeforeClass(): void
    {
        $socket         = (string) stream_socket_get_name(stream_socket_server('tcp://127.0.0.1:0'), false);
        self::$port     = (int) substr($socket, strrpos($socket, ':') + 1);
        self::$log      = (string) tempnam(sys_get_temp_dir(), 'dropbox-log');
        self::$throttle = (string) tempnam(sys_get_temp_dir(), 'dropbox-throttle');
        self::$tmp      = (string) tempnam(sys_get_temp_dir(), 'dropbox-file');

        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/../../Fixtures/Dropbox/api.php'],
            [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['DROPBOX_LOG' => self::$log, 'DROPBOX_THROTTLE' => self::$throttle]
        );
        for ($try = 0; $try < 50 && !@fsockopen('127.0.0.1', self::$port); ++$try) {
            usleep(100000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== false) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }

        array_map(unlink(...), array_filter([self::$log, self::$log . '.token', self::$throttle, self::$tmp], is_file(...)));
    }

    public function testADownloadCutOffByTheNetworkIsAFailedDownload(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $closed = 'http://' . stream_socket_get_name($socket, false);
        fclose($socket);

        self::assertFalse((new DropboxClient('key', 'secret', 'refresh', $this->url(), $closed))->download('/Music/song.mp3', self::$tmp));
    }

    public function testADownloadFetchesTheWholeFileAndAPartialOneItsFirstTwoMegabytes(): void
    {
        $client = $this->client();

        self::assertTrue($client->download('/Music/song.mp3', self::$tmp));
        self::assertSame(3000000, filesize(self::$tmp));

        self::assertTrue($client->download('/Music/song.mp3', self::$tmp, true));
        self::assertSame(DropboxClient::PARTIAL_BYTES, filesize(self::$tmp));
        self::assertSame('bytes=0-2097151', array_slice($this->requests(), -1)[0][2]);
    }

    public function testAMissingFileHasNoMetadataAndNoDownload(): void
    {
        $client = $this->client();

        self::assertNull($client->getMetadata('/Music/gone.mp3'));
        self::assertFalse($client->download('/Music/gone.mp3', self::$tmp));
        self::assertSame(12, $client->getMetadata('/Music/Été/CD 1/09 - Wishing Well.mp3')?->size);
    }

    public function testANetworkFailureThrowsWithoutBlamingTheToken(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $closed = 'http://' . stream_socket_get_name($socket, false);
        fclose($socket);
        $client = new DropboxClient('key', 'secret', 'refresh', $closed, $closed);

        self::assertFalse($client->download('/Music/song.mp3', self::$tmp));
        try {
            $client->listFiles('/Music');
            self::fail('a closed port went through');
        } catch (RuntimeException $runtimeException) {
            self::assertSame(0, $runtimeException->getCode());
        }
    }

    public function testAnExpiredAccessTokenIsRenewedOnceAndTheCallReplayed(): void
    {
        $client = $this->client();
        self::assertNotNull($client->getMetadata('/Music/song.mp3'));

        // another client takes a newer token, which is what Dropbox expiring this one looks like
        $this->client()->getMetadata('/Music/song.mp3');
        file_put_contents(self::$log, '');

        self::assertNotNull($client->getMetadata('/Music/song.mp3'));
        self::assertSame(
            ['/2/files/get_metadata', '/oauth2/token', '/2/files/get_metadata'],
            array_column($this->requests(), 0)
        );
    }

    public function testAnOutageOfTheTokenEndpointIsNotARefusal(): void
    {
        try {
            (new DropboxClient('key', 'secret', 'flaky', $this->url(), $this->url()))->listFiles('/Music');
            self::fail('an outage went through');
        } catch (RuntimeException $runtimeException) {
            self::assertSame(503, $runtimeException->getCode());
        }
    }

    public function testARefusedRefreshTokenIsAnAuthorizationFailure(): void
    {
        $client = new DropboxClient('key', 'secret', 'revoked', $this->url(), $this->url());

        try {
            $client->listFiles('/Music');
            self::fail('a revoked refresh token went through');
        } catch (RuntimeException $runtimeException) {
            self::assertSame(401, $runtimeException->getCode());
            self::assertStringContainsString('revoked', $runtimeException->getMessage());
        }
    }

    public function testARefusedRefreshTokenStopsADownloadToo(): void
    {
        $this->expectExceptionCode(401);
        (new DropboxClient('key', 'secret', 'revoked', $this->url(), $this->url()))->download('/Music/song.mp3', self::$tmp);
    }

    public function testAThrottledCallWaitsAndRetries(): void
    {
        $client = $this->client();
        $client->getMetadata('/Music/song.mp3');
        file_put_contents(self::$throttle, '1');
        file_put_contents(self::$log, '');

        self::assertNotNull($client->getMetadata('/Music/song.mp3'));
        self::assertCount(2, $this->requests());
    }

    public function testListingFollowsThePagesAndKeepsOnlyFiles(): void
    {
        $files = $this->client()->listFiles('/Music/');

        self::assertSame(['/Music/song.mp3', '/Music/Été/CD 1/09 - Wishing Well.mp3'], array_column($files, 'path_display'));
        self::assertSame(['path' => '/Music', 'recursive' => true], json_decode($this->requests()[1][3], true));
    }

    public function testTheCodeShownAfterAllowIsTradedForTheRefreshToken(): void
    {
        self::assertSame('refresh', DropboxClient::exchangeCode('key', 'secret', 'code', $this->url()));

        $this->expectException(RuntimeException::class);
        DropboxClient::exchangeCode('key', 'secret', 'stale', $this->url());
    }

    public function testTheRootIsListedAsAnEmptyPath(): void
    {
        $this->expectExceptionCode(409);
        try {
            $this->client()->listFiles('/');
        } finally {
            self::assertSame('', json_decode(array_slice($this->requests(), -1)[0][3], true)['path']);
        }
    }

    protected function setUp(): void
    {
        file_put_contents(self::$log, '');
    }

    private function client(): DropboxClient
    {
        return new DropboxClient('key', 'secret', 'refresh', $this->url(), $this->url());
    }

    /**
     * @return list<array{0: string, 1: ?string, 2: ?string, 3: string, 4: string}>
     */
    private function requests(): array
    {
        return array_map(
            static fn(string $line): array => json_decode($line, true),
            array_filter(explode("\n", (string) file_get_contents(self::$log)))
        );
    }

    private function url(): string
    {
        return 'http://127.0.0.1:' . self::$port;
    }
}
