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

use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Application\Stream\DownloadAction;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\NetworkCheckerInterface;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Pow\PowServiceInterface;
use Ampache\Repository\Model\User;
use Mockery;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\MockObject\Rule\InvocationOrder;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;

/**
 * The download link of a song: a disabled one tells why it is not coming, except to a manager, who still gets it.
 *
 * Each request runs in a process of its own, as the status line it sends sticks to the process.
 */
#[RunTestsInSeparateProcesses]
class DisabledSongDownloadDatabaseTest extends SongLibraryDatabaseTestCase
{
    public function testAManagerIsSentTheDisabledSongWithoutAMessage(): void
    {
        $song = $this->disabledSong(true);

        // the manager is sent on to the song's own link, built once, where the stream playlist would have skipped it
        self::assertSame('', $this->download($song, AccessLevelEnum::MANAGER, self::once()));
    }

    public function testAnEnabledSongStillGoesThroughTheStreamPlaylist(): void
    {
        $song = $this->disabledSong(false);

        self::assertSame('', $this->download($song, AccessLevelEnum::CONTENT_MANAGER, self::once()));
    }

    public function testSomeoneBelowManagerIsToldTheSongIsDisabled(): void
    {
        $song = $this->disabledSong(true);

        // the song's own link is never built for them
        self::assertSame('This file is disabled', $this->download($song, AccessLevelEnum::CONTENT_MANAGER, self::never()));
    }

    protected function tearDown(): void
    {
        unset($_REQUEST['song_id'], $_SESSION, $GLOBALS['user']);

        parent::tearDown();
    }

    private function disabledSong(bool $disabled): int
    {
        $artist = self::insert('artist', ['name' => 'Band']);
        $album  = $this->album('Withdrawn', $artist);
        $disk   = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => 1]);
        $song   = $this->song($artist, $album, $disk);
        self::$pdo->exec('UPDATE `song` SET `enabled` = ' . (int) !$disabled . ' WHERE `id` = ' . $song);

        return $song;
    }

    /**
     * Follows the download link of a song as a user of that access level and returns what the page prints
     */
    private function download(int $song, AccessLevelEnum $level, InvocationOrder $linkBuilt): string
    {
        $user              = $this->createStub(User::class);
        $user->id          = 5;
        $user->username    = 'someone';
        $user->streamtoken = null;
        $user->method('getId')->willReturn(5);
        $GLOBALS['user'] = $user;

        // building the song's play url asks whether the user is on the local network
        $network = $this->createMock(NetworkCheckerInterface::class);
        $network->expects($linkBuilt)->method('check')->willReturn(true);
        $services = $GLOBALS['dic'];
        $dic      = Mockery::mock(ContainerInterface::class);
        $dic->shouldReceive('get')->andReturnUsing(static fn(string $id): mixed => ($id === NetworkCheckerInterface::class) ? $network : $services->get($id));
        // no stream control plugin is installed
        $dic->shouldReceive('make')->andReturnNull();
        $GLOBALS['dic'] = $dic;

        $gatekeeper = $this->createStub(GuiGatekeeperInterface::class);
        $gatekeeper->method('getUser')->willReturn($user);
        $gatekeeper->method('mayAccess')->willReturnCallback(
            static fn(AccessTypeEnum $type, AccessLevelEnum $asked): bool => $asked->value <= $level->value
        );

        $pow = $this->createStub(PowServiceInterface::class);
        $pow->method('isRequired')->willReturn(false);

        $_REQUEST['song_id'] = (string) $song;
        // what a browser session would hold
        $_SESSION = [];

        ob_start();
        try {
            new DownloadAction(new NullLogger(), $this->createStub(ConfigContainerInterface::class), $pow)
                ->run($this->createStub(ServerRequestInterface::class), $gatekeeper);
        } finally {
            $output = (string) ob_get_clean();
        }

        return $output;
    }
}
