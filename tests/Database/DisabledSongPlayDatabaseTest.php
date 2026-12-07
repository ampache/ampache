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
use Ampache\Module\Application\Playback\PlayAction;
use Ampache\Module\Authentication\AuthenticationManagerInterface;
use Ampache\Module\Authorization\Check\NetworkCheckerInterface;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Module\Playback\PlaylistUrlResolverInterface;
use Ampache\Module\Playback\StreamProxyInterface;
use Ampache\Module\Statistics\Stats;
use Ampache\Module\Util\Horde_Browser;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Repository\UserRepository;
use Ampache\Repository\UserRepositoryInterface;
use Mockery;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;
use ReflectionClass;

/**
 * The play url of a disabled song: a manager may still download it, but only once they proved who they are, and
 * nobody plays it.
 *
 * Each request runs in a process of its own, as the status line it sends sticks to the process.
 */
#[RunTestsInSeparateProcesses]
class DisabledSongPlayDatabaseTest extends SongLibraryDatabaseTestCase
{
    private const string TOKEN = 'manager-stream-token';

    /** @var array<string, mixed> */
    private array $previousConfig = [];

    public function testAManagerSendingTheirStreamTokenMayDownloadADisabledSong(): void
    {
        // past the gate, the catalog check ends the request quietly, as this manager was given no catalog
        self::assertStringNotContainsString('This file is disabled', $this->openPlayUrl('action/download/ssid/' . self::TOKEN));
    }

    // anyone may write a manager's uid into a url, which proves nothing
    public function testAManagerUidAloneInTheUrlDoesNotUnlockADisabledSong(): void
    {
        self::assertSame('This file is disabled', $this->openPlayUrl('action/download'));
    }

    public function testNobodyPlaysADisabledSongEvenAManager(): void
    {
        self::assertSame('This file is disabled', $this->openPlayUrl('action/stream/ssid/' . self::TOKEN));
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['use_auth' => true, 'require_session' => false, 'allow_stream_playback' => true, 'share' => false, 'access_control' => false, 'demo_mode' => false] as $key => $value) {
            $this->previousConfig[$key] = AmpConfig::get($key);
            AmpConfig::set($key, $value, true);
        }

        self::$pdo->exec('DELETE FROM `user`; DELETE FROM `session`;');
    }

    protected function tearDown(): void
    {
        foreach ($this->previousConfig as $key => $value) {
            AmpConfig::set($key, $value, true);
        }

        unset($_SESSION, $GLOBALS['user'], $_SERVER['QUERY_STRING']);

        parent::tearDown();
    }

    /**
     * Opens the play url of a disabled song carrying a manager's uid, plus the given path parameters, and returns
     * what the page prints
     */
    private function openPlayUrl(string $parameters): string
    {
        $manager = self::insert('user', ['username' => 'manager', 'access' => 75, 'disabled' => 0, 'streamtoken' => self::TOKEN]);
        $artist  = self::insert('artist', ['name' => 'Band']);
        $album   = $this->album('Withdrawn', $artist);
        $disk    = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => 1]);
        $song    = $this->song($artist, $album, $disk);
        self::$pdo->exec('UPDATE `song` SET `enabled` = 0 WHERE `id` = ' . $song);
        $users    = new UserRepository(new DbaDatabaseConnection(), new NullLogger());
        $services = $GLOBALS['dic'];
        $dic      = Mockery::mock(ContainerInterface::class);
        $dic->shouldReceive('get')->andReturnUsing(static fn(string $id): mixed => ($id === UserRepositoryInterface::class) ? $users : $services->get($id));
        // no stream control plugin is installed
        $dic->shouldReceive('make')->andReturnNull();
        $GLOBALS['dic'] = $dic;

        // the rewritten form of the url, which the action reads off the query string
        $_SERVER['QUERY_STRING'] = sprintf('type/song/oid/%d/uid/%d/%s/name/song.mp3', $song, $manager, $parameters);
        $_SESSION                = ['userdata' => ['uid' => $manager, 'preferences' => ['allow_stream_playback' => 1]]];

        $action = new PlayAction(
            $this->createStub(RequestParserInterface::class),
            $this->createStub(Horde_Browser::class),
            $this->createStub(AuthenticationManagerInterface::class),
            $this->createStub(NetworkCheckerInterface::class),
            $users,
            new NullLogger(),
            new ReflectionClass(Stats::class)->newInstanceWithoutConstructor(),
            $this->createStub(StreamProxyInterface::class),
            $this->createStub(PlaylistUrlResolverInterface::class),
        );

        ob_start();
        // the action drops the buffer it was started in
        ob_start();
        try {
            $action->run($this->createStub(ServerRequestInterface::class), $this->createStub(GuiGatekeeperInterface::class));
        } finally {
            $output = (string) ob_get_clean();
        }

        return $output;
    }
}
