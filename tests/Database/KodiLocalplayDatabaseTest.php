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

namespace Ampache\Database;

use Ampache\Config\AmpConfig;
use Ampache\DatabaseTestCase;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Module\Playback\Localplay\Xbmc\AmpacheXbmc;
use Ampache\Module\Playback\Stream_Url;
use Ampache\Repository\PreferenceRepository;
use Ampache\Repository\PreferenceRepositoryInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * Drives the Kodi localplay against tests/Fixtures/Kodi/jsonrpc.php served by `php -S`, with its instance in the test database.
 */
class KodiLocalplayDatabaseTest extends DatabaseTestCase
{
    private static string $fail;
    private static string $log;
    private static int $port;

    /** @var resource|false */
    private static $server = false;

    private AmpacheXbmc $kodi;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // install() logs and adds the active instance preference through the container
        $previous       = $GLOBALS['dic'] ?? null;
        $GLOBALS['dic'] = new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                if ($id === PreferenceRepositoryInterface::class) {
                    return new PreferenceRepository(new DbaDatabaseConnection(), new NullLogger());
                }

                return new NullLogger();
            }

            public function has(string $id): bool
            {
                return true;
            }
        };
        try {
            new AmpacheXbmc()->install();
        } finally {
            $GLOBALS['dic'] = $previous;
        }

        $socket     = (string) stream_socket_get_name(stream_socket_server('tcp://127.0.0.1:0'), false);
        self::$port = (int) substr($socket, strrpos($socket, ':') + 1);
        self::$log  = (string) tempnam(sys_get_temp_dir(), 'kodi-log');
        self::$fail = (string) tempnam(sys_get_temp_dir(), 'kodi-fail');

        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/../Fixtures/Kodi/jsonrpc.php'],
            [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['KODI_LOG' => self::$log, 'KODI_FAIL' => self::$fail]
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

        @unlink(self::$log);
        @unlink(self::$fail);

        parent::tearDownAfterClass();
    }

    public function testAKodiErrorMakesTheControlFail(): void
    {
        file_put_contents(self::$fail, "Player.Stop\n");
        $this->connect('secret');

        self::assertFalse($this->kodi->stop());
        self::assertTrue($this->kodi->next());
    }

    public function testAWrongPasswordFailsToConnectAndSendsNothingMore(): void
    {
        self::assertFalse($this->connect('wrong'));
        self::assertFalse($this->kodi->play());
        self::assertSame([], $this->kodi->status());
        self::assertSame([], $this->calls());
    }

    public function testConnectPingsTheActiveInstance(): void
    {
        self::assertTrue($this->connect('secret'));
        self::assertSame([['JSONRPC.Ping', []]], $this->calls());
    }

    public function testEachControlSendsItsMethod(): void
    {
        $this->connect('secret');
        $this->calls();

        self::assertTrue($this->kodi->add_url(new Stream_Url(['url' => 'http://example.com/3.mp3'])));
        self::assertTrue($this->kodi->next());
        self::assertTrue($this->kodi->prev());
        self::assertTrue($this->kodi->skip(4));
        self::assertTrue($this->kodi->random(true));
        self::assertTrue($this->kodi->repeat(false));
        self::assertTrue($this->kodi->volume(30));
        self::assertTrue($this->kodi->volume_up());
        self::assertTrue($this->kodi->volume_down());
        self::assertTrue($this->kodi->delete_track(1));
        self::assertTrue($this->kodi->stop());

        self::assertSame([
            ['Playlist.Add', ['playlistid' => 0, 'item' => ['file' => 'http://example.com/3.mp3']]],
            ['Player.GoTo', ['playerid' => 0, 'to' => 'next']],
            ['Player.GoTo', ['playerid' => 0, 'to' => 'previous']],
            ['Player.GoTo', ['playerid' => 0, 'to' => 4]],
            ['Player.SetShuffle', ['playerid' => 0, 'shuffle' => true]],
            ['Player.SetRepeat', ['playerid' => 0, 'repeat' => 'off']],
            ['Application.SetVolume', ['volume' => 30]],
            ['Application.SetVolume', ['volume' => 'increment']],
            ['Application.SetVolume', ['volume' => 'decrement']],
            ['Playlist.Remove', ['playlistid' => 0, 'position' => 1]],
            ['Player.Stop', ['playerid' => 0]],
        ], $this->calls());
    }

    public function testGetListsThePlaylist(): void
    {
        $this->connect('secret');

        $items = $this->kodi->get();

        self::assertSame(['http://example.com/1.mp3', 'http://example.com/2.mp3'], array_column($items, 'link'));
        self::assertSame(['One', 'Two'], array_column($items, 'name'));
        self::assertSame([1, 2], array_column($items, 'track'));
    }

    public function testPlayResumesAPausedPlayer(): void
    {
        $this->connect('secret');
        $this->calls();

        self::assertTrue($this->kodi->play());

        self::assertSame(['Player.PlayPause', ['playerid' => 0, 'play' => true]], array_slice($this->calls(), -1)[0]);
    }

    public function testStatusReadsVolumeStateAndPosition(): void
    {
        $this->connect('secret');

        $status = $this->kodi->status();

        self::assertSame(42, $status['volume']);
        self::assertSame('pause', $status['state']);
        self::assertTrue($status['repeat']);
        self::assertTrue($status['random']);
        self::assertSame(2, $status['track']);
    }

    protected function setUp(): void
    {
        file_put_contents(self::$log, '');
        file_put_contents(self::$fail, '');
        self::$pdo->exec('TRUNCATE `localplay_xbmc`');
        $this->kodi = new AmpacheXbmc();
    }

    /**
     * the calls Kodi received since the last read
     * @return list<array{0: string, 1: array<mixed>}>
     */
    private function calls(): array
    {
        $calls = array_map(
            static fn(string $line): array => json_decode($line, true),
            file(self::$log, FILE_IGNORE_NEW_LINES) ?: []
        );
        file_put_contents(self::$log, '');

        return $calls;
    }

    private function connect(string $password): bool
    {
        $this->kodi->add_instance(['name' => 'kodi', 'host' => '127.0.0.1', 'port' => (string) self::$port, 'user' => 'kodi', 'pass' => $password]);
        AmpConfig::set('xbmc_active', (int) self::$pdo->query('SELECT MAX(`id`) FROM `localplay_xbmc`')->fetchColumn(), true);

        return $this->kodi->connect();
    }
}
