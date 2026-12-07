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

use Ampache\Config\AmpConfig;
use Ampache\Module\System\AmpError;
use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use WpOrg\Requests\Exception\Http\Status401;

/**
 * Drives SeafileAdapter against the fake server tests/Fixtures/Seafile/api.php run by `php -S`.
 */
class SeafileAdapterTest extends TestCase
{
    private static string $log;
    private static int $port;

    /** @var resource|false */
    private static $server = false;

    private static string $throttle;
    private static string $tmp;

    /**
     * @return list<array{0: string, 1: string}>
     */
    public static function folderPathDataProvider(): array
    {
        return [
            ['music|/|song.mp3', 'music/song.mp3'],
            ['music|/Artist/Album|01 Track.mp3', 'music/Artist/Album/01 Track.mp3'],
            ['Music|/Été Bloom/CD 1/|09 - Wishing Well.mp3', 'Music/Été Bloom/CD 1/09 - Wishing Well.mp3'],
            ['music|/Artist/|a|b.mp3', 'music/Artist/a|b.mp3'],
            ['|/Artist|song.mp3', 'Artist/song.mp3'],
            ['no-separators.mp3', 'no-separators.mp3'],
        ];
    }

    public static function setUpBeforeClass(): void
    {
        $socket         = (string) stream_socket_get_name(stream_socket_server('tcp://127.0.0.1:0'), false);
        self::$port     = (int) substr($socket, strrpos($socket, ':') + 1);
        self::$log      = (string) tempnam(sys_get_temp_dir(), 'seafile-log');
        self::$throttle = (string) tempnam(sys_get_temp_dir(), 'seafile-throttle');
        self::$tmp      = sys_get_temp_dir() . '/seafile-' . uniqid();
        mkdir(self::$tmp);

        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/../../Fixtures/Seafile/api.php'],
            [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['SEAFILE_LOG' => self::$log, 'SEAFILE_THROTTLE' => self::$throttle]
        );
        for ($try = 0; $try < 50 && !@fsockopen('127.0.0.1', self::$port); ++$try) {
            usleep(100000);
        }

        AmpConfig::set('tmp_dir_path', self::$tmp, true);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== false) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }

        array_map(unlink(...), (array) glob(self::$tmp . '/*/*'));
        array_map(rmdir(...), (array) glob(self::$tmp . '/*'));
        rmdir(self::$tmp);
        unlink(self::$log);
        unlink(self::$throttle);
        AmpConfig::set('tmp_dir_path', '', true);
    }

    public function testADownloadFetchesTheWholeFileAndAPartialOneItsFirstTwoMegabytes(): void
    {
        $adapter = $this->prepared();
        $file    = $adapter->get_file('/', 'song.mp3');
        self::assertInstanceOf(stdClass::class, $file);

        self::assertSame(3000000, filesize($adapter->download($file)));
        self::assertSame(2097153, filesize($adapter->download($file, true)));
        self::assertSame('bytes=0-2097152', array_slice($this->requests(), -1)[0][2]);
    }

    public function testALoginGetsTheApiTokenAndAWrongPasswordThrows(): void
    {
        self::assertSame('secret', SeafileAdapter::request_api_key('http://127.0.0.1:' . self::$port . '/', 'me@example.com', 'pass'));

        $this->expectException(Exception::class);
        SeafileAdapter::request_api_key('http://127.0.0.1:' . self::$port, 'me@example.com', 'wrong');
    }

    public function testAMissingFolderHasNoFile(): void
    {
        self::assertNull($this->prepared()->get_file('/Gone/', 'song.mp3'));
    }

    public function testAnUnknownLibraryIsAnError(): void
    {
        $adapter = new SeafileAdapter('http://127.0.0.1:' . self::$port, 'Missing', 1, 'secret');

        self::assertFalse($adapter->prepare());
        self::assertSame(-1, $adapter->for_all_files(static fn(stdClass $file): int => 1));
        self::assertStringContainsString('"Missing"', AmpError::get('general'));
    }

    public function testAThrottledCallWaitsAndRetries(): void
    {
        file_put_contents(self::$throttle, '1');

        self::assertTrue($this->adapter()->prepare());
        self::assertCount(2, $this->requests());
    }

    public function testAWrongTokenThrows(): void
    {
        $this->expectException(Status401::class);

        $this->adapter('wrong')->prepare();
    }

    public function testFilesOfANestedFolderAreFoundByTheirStoredPath(): void
    {
        $adapter = $this->prepared();
        $path    = $adapter->from_virtual_path('Music|/Été Bloom/CD 1/|09 - Wishing Well.mp3');
        $file    = $adapter->get_file($path['path'], $path['filename']);

        self::assertInstanceOf(stdClass::class, $file);
        self::assertSame('wishing well', file_get_contents($adapter->download($file)));

        $requests = $this->requests();
        self::assertSame(['/api/v2.1/repos/music-id/dir/', ['p' => '/Été Bloom/CD 1/'], null], $requests[0]);
        self::assertSame('/Été Bloom/CD 1/09 - Wishing Well.mp3', $requests[1][1]['p']);
    }

    public function testTheScanListsTheWholeLibraryInOneCall(): void
    {
        $adapter = $this->prepared();
        $paths   = [];

        $added = $adapter->for_all_files(static function (stdClass $file) use ($adapter, &$paths): int {
            $paths[] = $adapter->to_virtual_path($file);

            return 1;
        });

        self::assertSame(2, $added);
        self::assertSame(['Music|/|song.mp3', 'Music|/Été Bloom/CD 1/|09 - Wishing Well.mp3'], $paths);
        self::assertSame([['/api/v2.1/repos/music-id/dir/', ['p' => '/', 'recursive' => '1', 't' => 'f'], null]], $this->requests());
    }

    #[DataProvider('folderPathDataProvider')]
    public function testToFolderPathReplacesVirtualSeparators(string $virtual, string $expected): void
    {
        self::assertSame($expected, SeafileAdapter::to_folder_path($virtual));
    }

    public function testTwoDownloadsOfOneFileKeepItsNameInTheirOwnFolder(): void
    {
        $adapter = $this->prepared();
        $file    = $adapter->get_file('/', 'song.mp3');
        self::assertInstanceOf(stdClass::class, $file);

        $first  = $adapter->download($file, true);
        $second = $adapter->download($file, true);

        self::assertNotSame($first, $second);
        self::assertSame('song.mp3', basename($first));
        self::assertSame('song.mp3', basename($second));
    }

    protected function setUp(): void
    {
        file_put_contents(self::$log, '');
        file_put_contents(self::$throttle, '0');
    }

    private function adapter(string $token = 'secret'): SeafileAdapter
    {
        return new SeafileAdapter('http://127.0.0.1:' . self::$port, 'Music', 1, $token);
    }

    /**
     * a ready adapter, its library lookup cleared from the request log
     */
    private function prepared(): SeafileAdapter
    {
        $adapter = $this->adapter();
        $adapter->prepare();
        $this->requests();

        return $adapter;
    }

    /**
     * the requests the server got since the last read: path, query and Range header
     * @return list<array{0: string, 1: array<string, string>, 2: ?string}>
     */
    private function requests(): array
    {
        $requests = array_map(
            static fn(string $line): array => json_decode($line, true),
            file(self::$log, FILE_IGNORE_NEW_LINES) ?: []
        );
        file_put_contents(self::$log, '');

        return $requests;
    }
}
