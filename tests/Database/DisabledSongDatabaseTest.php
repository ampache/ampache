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
use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\Api8\Download8Method;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Application\Playback\PlayAction;
use Ampache\Module\Application\Stream\DownloadAction;
use Ampache\Module\Authentication\AuthenticationManagerInterface;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\FunctionCheckerInterface;
use Ampache\Module\Authorization\Check\NetworkCheckerInterface;
use Ampache\Module\Authorization\Check\PrivilegeChecker;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Module\Playback\PlaylistUrlResolverInterface;
use Ampache\Module\Playback\Stream;
use Ampache\Module\Playback\Stream_Playlist;
use Ampache\Module\Playback\StreamProxyInterface;
use Ampache\Module\Pow\PowServiceInterface;
use Ampache\Module\Statistics\Stats;
use Ampache\Module\Util\Horde_Browser;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\ZipHandlerInterface;
use Ampache\Repository\CatalogRepositoryInterface;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\PreferenceRepositoryInterface;
use Ampache\Repository\UserRepository;
use Ampache\Repository\UserRepositoryInterface;
use Closure;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionProperty;

/**
 * A disabled song: its download link sends everyone on to its play url, which lets a manager download it once they
 * proved who they are, and nobody play it.
 */
class DisabledSongDatabaseTest extends SongLibraryDatabaseTestCase
{
    private const string TOKEN = 'manager-stream-token';

    private ?string $file = null;

    /** @var array<string, mixed> */
    private array $previousConfig = [];

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function authenticationProvider(): iterable
    {
        yield 'use_auth and require_session' => [true, true];
        yield 'use_auth alone' => [true, false];
        yield 'require_session alone' => [false, true];
        yield 'neither' => [false, false];
    }

    /**
     * @return iterable<string, array{bool, bool, bool}>
     */
    public static function sessionsRequiredProvider(): iterable
    {
        yield 'use_auth and require_session' => [true, true, false];
        yield 'use_auth alone' => [true, false, true];
        yield 'neither' => [false, false, true];
    }

    // with sessions required, any live stream session is no reason to stream as whichever user a uid names
    #[DataProvider('sessionsRequiredProvider')]
    public function testABareUidOnlyActsAsThatUserWhenSessionsAreNotRequired(bool $useAuth, bool $requireSession, bool $actsAsThem): void
    {
        AmpConfig::set('use_auth', $useAuth, true);
        AmpConfig::set('require_session', $requireSession, true);
        self::insert('session', ['id' => 'anonymous-stream', 'username' => '', 'expire' => time() + 3600, 'value' => '', 'type' => 'stream']);

        // the public user has no stored preferences in this setup, so the action reads a missing key before it refuses
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            $this->openPlayUrl('action/download/ssid/anonymous-stream');
        } catch (AccessDeniedException) {
            // the public user may not stream here, which is the point
        } finally {
            restore_error_handler();
        }

        $lastSeen = (int) self::$pdo->query("SELECT `last_seen` FROM `user` WHERE `access` = " . AccessLevelEnum::MANAGER->value)->fetchColumn();
        self::assertSame($actsAsThem, $lastSeen > 0);
    }

    #[DataProvider('authenticationProvider')]
    public function testAContentManagerDownloadingADisabledSongThroughTheApiIsRefused(bool $useAuth, bool $requireSession): void
    {
        AmpConfig::set('use_auth', $useAuth, true);
        AmpConfig::set('require_session', $requireSession, true);

        self::assertSame('This file is disabled', $this->downloadThroughTheApi(AccessLevelEnum::CONTENT_MANAGER));
    }

    // a content manager sees no disabled song anywhere else, so their stream token does not unlock one either
    public function testAContentManagerSendingTheirStreamTokenMayNotDownloadADisabledSong(): void
    {
        self::assertSame('This file is disabled', $this->openPlayUrl('action/download/ssid/' . self::TOKEN, AccessLevelEnum::CONTENT_MANAGER));
    }

    // an api client follows the redirect with no cookie, so the play url has to prove who the manager is
    #[DataProvider('authenticationProvider')]
    public function testAManagerDownloadsADisabledSongThroughTheApi(bool $useAuth, bool $requireSession): void
    {
        AmpConfig::set('use_auth', $useAuth, true);
        AmpConfig::set('require_session', $requireSession, true);
        $this->reachTheCatalog();

        self::assertSame('the withdrawn song', $this->downloadThroughTheApi(AccessLevelEnum::MANAGER));
    }

    public function testAManagerSendingTheirStreamTokenMayDownloadADisabledSong(): void
    {
        $this->reachTheCatalog();

        self::assertSame('the withdrawn song', $this->openPlayUrl('action/download/ssid/' . self::TOKEN));
    }

    // anyone may write a manager's uid into a url, which proves nothing
    public function testAManagerUidAloneInTheUrlDoesNotUnlockADisabledSong(): void
    {
        self::assertSame('This file is disabled', $this->openPlayUrl('action/download'));
    }

    // a player or upnp session carries no username, so it proves nobody, whatever uid sits next to it
    public function testAnAnonymousStreamSessionWithAManagerUidDoesNotUnlockADisabledSong(): void
    {
        self::insert('session', ['id' => 'anonymous-stream', 'username' => '', 'expire' => time() + 3600, 'value' => '', 'type' => 'stream']);

        self::assertSame('This file is disabled', $this->openPlayUrl('action/download/ssid/anonymous-stream'));
    }

    // the link plays as the manager who shared it, so a visitor who signed in still gets no disabled song from it
    public function testAShareOfAManagerNeverServesADisabledSongEvenToASignedInVisitor(): void
    {
        AmpConfig::set('share', true, true);
        AmpConfig::set('download', true, true);
        $this->reachTheCatalog();
        self::insert('user', ['username' => 'visitor', 'access' => 25, 'disabled' => 0, 'streamtoken' => 'visitor-stream-token']);

        $output = $this->openPlayUrl(
            'action/download/ssid/visitor-stream-token',
            AccessLevelEnum::MANAGER,
            static fn(int $song, int $manager): string => sprintf(
                '/share_id/%d/share_secret/shared',
                self::insert('share', ['user' => $manager, 'object_type' => 'song', 'object_id' => $song, 'allow_stream' => 1, 'allow_download' => 1, 'secret' => 'shared', 'creation_date' => time()])
            )
        );

        self::assertSame('This file is disabled', $output);
    }

    public function testNobodyPlaysADisabledSongEvenAManager(): void
    {
        self::assertSame('This file is disabled', $this->openPlayUrl('action/stream/ssid/' . self::TOKEN));
    }

    // the play url alone judges a disabled song, so the download link neither refuses it nor drops the options asked
    public function testTheDownloadLinkSendsADisabledSongOnToItsPlayUrlLikeAnEnabledOne(): void
    {
        $artist   = self::insert('artist', ['name' => 'Band']);
        $album    = $this->album('Withdrawn', $artist);
        $disk     = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => 1]);
        $enabled  = $this->song($artist, $album, $disk);
        $disabled = $this->song($artist, $album, $disk);
        // a song with no track number is never written to the stream playlist, which is where the urls are read back
        self::$pdo->exec('UPDATE `song` SET `track` = 1; UPDATE `song` SET `enabled` = 0 WHERE `id` = ' . $disabled);

        self::assertSame('', $this->download($enabled));
        self::assertSame('', $this->download($disabled));

        self::assertSame(302, http_response_code());
        $urls = array_map(strval(...), self::$pdo->query('SELECT `url` FROM `stream_playlist` ORDER BY `id`')->fetchAll(PDO::FETCH_COLUMN));
        self::assertCount(2, $urls);
        self::assertStringContainsString('transcode_to=ogg', $urls[1]);
        self::assertSame(str_replace('oid=' . $enabled, 'oid=' . $disabled, $urls[0]), $urls[1]);
    }

    // only a media whose play url judges its disabled state is kept when asked, a video would be served as is
    public function testTheStreamPlaylistKeepsADisabledSongOnlyWhenAskedAndNeverADisabledVideo(): void
    {
        $artist = self::insert('artist', ['name' => 'Band']);
        $album  = $this->album('Withdrawn', $artist);
        $disk   = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => 1]);
        $song   = $this->song($artist, $album, $disk);
        $video  = self::insert('video', ['file' => '/tmp/withdrawn.mkv', 'catalog' => 1, 'title' => 'Withdrawn', 'enabled' => 0]);
        self::$pdo->exec('UPDATE `song` SET `enabled` = 0 WHERE `id` = ' . $song);
        $network = $this->createStub(NetworkCheckerInterface::class);
        $network->method('check')->willReturn(true);
        $this->provide(NetworkCheckerInterface::class, $network);
        $_SESSION = [];

        $disabledSong  = ['object_type' => LibraryItemEnum::SONG, 'object_id' => $song];
        $disabledVideo = ['object_type' => LibraryItemEnum::VIDEO, 'object_id' => $video];

        self::assertNull(Stream_Playlist::media_to_url($disabledSong));
        self::assertStringContainsString('oid=' . $song, (string) Stream_Playlist::media_to_url($disabledSong, withWithdrawn: true)?->url);
        self::assertNull(Stream_Playlist::media_to_url($disabledVideo, withWithdrawn: true));
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['use_auth' => true, 'require_session' => false, 'allow_stream_playback' => true, 'share' => false, 'download' => false, 'access_control' => false, 'demo_mode' => false] as $key => $value) {
            $this->previousConfig[$key] = AmpConfig::get($key);
            AmpConfig::set($key, $value, true);
        }

        self::$pdo->exec('DELETE FROM `user`; DELETE FROM `session`; DELETE FROM `stream_playlist`; DELETE FROM `share`;');
    }

    protected function tearDown(): void
    {
        if ($this->file !== null && is_file($this->file)) {
            unlink($this->file);
        }

        foreach ($this->previousConfig as $key => $value) {
            AmpConfig::set($key, $value, true);
        }

        unset($_SESSION, $_REQUEST['song_id'], $_REQUEST['format'], $_REQUEST['transcode_to'], $_REQUEST['client'], $_REQUEST['player'], $GLOBALS['user'], $_SERVER['QUERY_STRING']);
        // the stream session a download opened would otherwise be reused by every later test
        new ReflectionProperty(Stream::class, 'session')->setValue(null, '');
        // a 404 status line outlives the test and turns any later http_response_code() into a warning
        header('X-Status-Reset: 1', true, 200);
        header_remove('X-Status-Reset');

        parent::tearDown();
    }

    /**
     * Inserts a user of that level and a disabled song whose file holds a known text, and returns both ids
     *
     * @return array{int, int}
     */
    private function disabledSong(AccessLevelEnum $level, ?string $streamToken): array
    {
        $user   = self::insert('user', ['username' => 'manager', 'access' => $level->value, 'disabled' => 0, 'streamtoken' => $streamToken]);
        $artist = self::insert('artist', ['name' => 'Band']);
        $album  = $this->album('Withdrawn', $artist);
        $disk   = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => 1]);
        $song   = $this->song($artist, $album, $disk);
        self::$pdo->exec('UPDATE `song` SET `enabled` = 0 WHERE `id` = ' . $song);
        $this->file = (string) $this->value('SELECT `file` FROM `song` WHERE `id` = ' . $song);
        file_put_contents($this->file, 'the withdrawn song');

        return [$song, $user];
    }

    /**
     * Follows the download link of a song as a content manager, asking for options a player would, and returns what
     * the page prints
     */
    private function download(int $song): string
    {
        $user              = $this->createStub(User::class);
        $user->id          = 5;
        $user->username    = 'someone';
        $user->streamtoken = null;
        $user->method('getId')->willReturn(5);
        $GLOBALS['user'] = $user;

        // building the song's play url asks whether the user is on the local network
        $network = $this->createStub(NetworkCheckerInterface::class);
        $network->method('check')->willReturn(true);
        $this->provide(NetworkCheckerInterface::class, $network);
        // no stream control plugin is installed
        $GLOBALS['dic']->shouldReceive('make')->andReturnNull();

        $gatekeeper = $this->createStub(GuiGatekeeperInterface::class);
        $gatekeeper->method('getUser')->willReturn($user);
        $gatekeeper->method('mayAccess')->willReturnCallback(
            static fn(AccessTypeEnum $type, AccessLevelEnum $asked): bool => $asked->value <= AccessLevelEnum::CONTENT_MANAGER->value
        );

        $pow = $this->createStub(PowServiceInterface::class);
        $pow->method('isRequired')->willReturn(false);

        $_REQUEST = ['song_id' => (string) $song, 'format' => 'mp3', 'transcode_to' => 'ogg', 'client' => 'web', 'player' => 'webplayer'];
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

    /**
     * Downloads a disabled song through the api as a user of that level who has no stream token, following the
     * redirect the way a client with no cookie would, and returns what the play url prints
     */
    private function downloadThroughTheApi(AccessLevelEnum $level): string
    {
        [$song, $userId] = $this->disabledSong($level, null);
        // new User() reads its row through the repository the container hands out, so it is provided first
        $this->provide(UserRepositoryInterface::class, new UserRepository(new DbaDatabaseConnection(), new NullLogger()));
        $user            = new User($userId);
        $GLOBALS['user'] = $user;
        // building the play url asks whether the user is on the local network, which decides the transcode
        $network = $this->createStub(NetworkCheckerInterface::class);
        $network->method('check')->willReturn(true);
        $this->provide(NetworkCheckerInterface::class, $network);
        $models = $this->createStub(ModelFactoryInterface::class);
        $models->method('createSong')->willReturnCallback(static fn(int $songId): Song => new Song($songId));

        $response = new Download8Method($models, $this->createStub(LibraryItemLoaderInterface::class), $this->createStub(ZipHandlerInterface::class), $this->createStub(FunctionCheckerInterface::class))->handle(
            $this->createStub(GatekeeperInterface::class),
            new Psr17Factory()->createResponse(),
            $this->createStub(ApiOutputInterface::class),
            ['id' => (string) $song, 'type' => 'song', 'format' => 'raw', 'api_format' => 'json', 'auth' => ''],
            $user,
            8
        );
        self::assertSame(302, $response->getStatusCode());

        // the play url is a request of its own, with neither the api user nor its stream session in memory
        unset($GLOBALS['user']);
        new ReflectionProperty(Stream::class, 'session')->setValue(null, '');
        $query = (string) parse_url($response->getHeaderLine('Location'), PHP_URL_QUERY);
        // no web session names the user, so the user the play url serves reads preferences from the database
        $_SESSION    = [];
        $preferences = $this->createStub(PreferenceRepositoryInterface::class);
        $preferences->method('getInitRows')->willReturn([['name' => 'allow_stream_playback', 'type' => 'boolean', 'value' => '1', 'system_value' => null]]);
        $this->provide(PreferenceRepositoryInterface::class, $preferences);

        return $this->runPlayAction(str_replace(['&', '='], '/', trim($query, '&')));
    }

    /**
     * Opens the play url of a disabled song carrying the uid of a user of that level, plus the given path parameters
     * and those the arrange step adds once the song exists, and returns what the page prints
     *
     * @param null|Closure(int, int): string $arrange
     */
    private function openPlayUrl(string $parameters, AccessLevelEnum $level = AccessLevelEnum::MANAGER, ?Closure $arrange = null): string
    {
        [$song, $manager] = $this->disabledSong($level, self::TOKEN);
        if ($arrange instanceof Closure) {
            $parameters .= $arrange($song, $manager);
        }
        $_SESSION = ['userdata' => ['uid' => $manager, 'preferences' => ['allow_stream_playback' => 1]]];

        // the rewritten form of the url, which the action reads off the query string
        return $this->runPlayAction(sprintf('type/song/oid/%d/uid/%d/%s/name/song.mp3', $song, $manager, $parameters));
    }

    /**
     * Lets the user reach the catalog the song lies in, so what ends the request is the file being sent
     */
    private function reachTheCatalog(): void
    {
        $catalogs = $this->createStub(CatalogRepositoryInterface::class);
        $catalogs->method('getIds')->willReturn([1]);
        $catalogs->method('findType')->willReturn('local');
        $catalogs->method('findEnabled')->willReturn(true);
        $this->provide(CatalogRepositoryInterface::class, $catalogs);
    }

    /**
     * Runs the play action on the rewritten form of a play url and returns what the page prints
     */
    private function runPlayAction(string $queryString): string
    {
        $users = new UserRepository(new DbaDatabaseConnection(), new NullLogger());
        $this->provide(UserRepositoryInterface::class, $users);
        // the level of the user is read from the database, as the play url is the one place that judges it
        $models = $this->createStub(ModelFactoryInterface::class);
        $models->method('createUser')->willReturnCallback(static fn(?int $userId): User => new User((int) $userId));
        $this->provide(PrivilegeCheckerInterface::class, new PrivilegeChecker($this->createStub(ConfigContainerInterface::class), $models));
        // no stream control plugin is installed
        $GLOBALS['dic']->shouldReceive('make')->andReturnNull();

        $_SERVER['QUERY_STRING'] = $queryString;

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

        $level = ob_get_level();
        ob_start();
        // the action drops the buffer it was started in, when it gets that far
        ob_start();
        try {
            $action->run($this->createStub(ServerRequestInterface::class), $this->createStub(GuiGatekeeperInterface::class));
        } finally {
            $output = '';
            while (ob_get_level() > $level) {
                $output = ob_get_clean() . $output;
            }
        }

        return $output;
    }
}
