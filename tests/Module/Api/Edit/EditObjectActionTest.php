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

namespace Ampache\Module\Api\Edit;

use Ampache\Config\AmpConfig;
use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Song\UploaderRefilingResolverInterface;
use Ampache\Repository\LabelRepositoryInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\AlbumDisk;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\Label;
use Ampache\Repository\Model\library_item;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\playlist_object;
use Ampache\Repository\Model\Podcast;
use Ampache\Repository\Model\Share;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\ShareRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerInterface;

class EditObjectActionTest extends TestCase
{
    private BrowseFactoryInterface&MockObject $browseFactory;
    private ConfigContainerInterface&MockObject $configContainer;
    private LabelRepositoryInterface&MockObject $labelRepository;
    private LibraryItemLoaderInterface&MockObject $libraryItemLoader;
    private LoggerInterface&MockObject $logger;
    private ResponseFactoryInterface&MockObject $responseFactory;
    private ShareRepositoryInterface&MockObject $shareRepository;
    private StreamFactoryInterface&MockObject $streamFactory;
    private EditObjectAction $subject;
    private UploaderRefilingResolverInterface&MockObject $uploaderRefilingResolver;

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideKeysAnUploaderMayNotPost(): iterable
    {
        yield 'owner of an artist' => ['user'];
        yield 'owner of a song' => ['user_upload'];
        yield 'artist id' => ['artist'];
        yield 'artist name' => ['artist_name'];
        yield 'album artist name' => ['album_artist_name'];
        yield 'album id' => ['album'];
        yield 'album name' => ['album_name'];
        yield 'catalog' => ['catalog'];
    }

    /**
     * @return iterable<string, array{class-string<library_item>}>
     */
    public static function provideUploadTypes(): iterable
    {
        yield 'song' => [Song::class];
        yield 'album' => [Album::class];
        yield 'album disk' => [AlbumDisk::class];
        yield 'artist' => [Artist::class];
    }

    public function testRunAnswersInJsonOnlyWhenAsked(): void
    {
        $libitem = $this->createMock(library_item::class);
        $this->libraryItemLoader->method('load')->willReturn($libitem);

        $headers  = [];
        $response = $this->createMock(ResponseInterface::class);
        $response->method('withBody')->willReturnSelf();
        $response->method('withHeader')->willReturnCallback(function (string $name, string $value) use (&$headers, $response): ResponseInterface {
            $headers[$name] = $value;

            return $response;
        });
        $responseFactory = $this->createMock(ResponseFactoryInterface::class);
        $responseFactory->method('createResponse')->willReturn($response);

        // the dialog reads the saved id back out of the body
        $this->streamFactory->expects(static::exactly(2))
            ->method('createStream')
            ->with(self::stringContains('666'));

        $subject = new EditObjectAction(
            $this->configContainer,
            $this->labelRepository,
            $this->libraryItemLoader,
            $this->logger,
            $responseFactory,
            $this->shareRepository,
            $this->browseFactory,
            $this->streamFactory,
            $this->uploaderRefilingResolver
        );

        $subject->run($this->createRequest(['type' => 'song_row', 'id' => '666'], ['id' => '666']), $this->createGatekeeper());
        self::assertStringStartsWith('text/xml', $headers['Content-Type']);
        self::assertSame('no-store, no-cache, must-revalidate', $headers['Cache-Control']);

        $subject->run($this->createRequest(['type' => 'song_row', 'id' => '666', 'xoutput' => 'json'], ['id' => '666']), $this->createGatekeeper());
        self::assertStringStartsWith('application/json', $headers['Content-Type']);
    }

    public function testRunDropsALabelThatDoesNotExistWhenAnUploaderEditsTheirOwnArtist(): void
    {

        $libitem = $this->createMock(Artist::class);
        $libitem->method('get_user_owner')->willReturn(42);

        $this->arrangeUploaderEdit($libitem);

        // an uploader tags with the labels that are there, they do not create one
        $this->labelRepository->method('lookup')
            ->willReturnCallback(static fn(string $name): int => ($name === 'Known') ? 3 : 0);

        $libitem->expects(static::once())
            ->method('update')
            ->with(self::callback(static fn(array $data): bool => $data['edit_labels'] === 'Known'))
            ->willReturn(666);

        $this->subject->run(
            $this->createRequest(['type' => 'artist_row', 'id' => '666'], ['id' => '666', 'edit_labels' => 'Known, Made Up ,, ']),
            $this->createUploaderGatekeeper()
        );
    }

    public function testRunDropsAPostedSongOwnerAndKeepsTheStateForAManager(): void
    {
        $libitem = $this->createMock(Song::class);
        $libitem->method('get_user_owner')->willReturn(42);

        $this->arrangeUploaderEdit($libitem);

        $libitem->expects(static::once())
            ->method('update')
            ->with(self::callback(static fn(array $data): bool => $data['enabled'] === '1' && !array_key_exists('song_owner', $data)))
            ->willReturn(666);

        $this->subject->run(
            $this->createRequest(['type' => 'song_row', 'id' => '666'], ['id' => '666', 'enabled' => '1', 'song_owner' => '7']),
            $this->createGatekeeper($this->createMock(User::class))
        );
    }

    /**
     * What the uploader's own form never offers must not get through when it is posted by hand
     */
    #[DataProvider('provideKeysAnUploaderMayNotPost')]
    public function testRunDropsEveryOwnershipAndParentKeyWhenAnUploaderEditsTheirOwnItem(string $key): void
    {

        $libitem               = $this->createMock(AlbumDisk::class);
        $libitem->album_artist = 7;
        $libitem->mbid         = null;
        $libitem->mbid_group   = null;
        $libitem->method('get_user_owner')->willReturn(42);

        $this->arrangeUploaderEdit($libitem);

        $libitem->expects(static::once())
            ->method('update')
            ->with(self::callback(static fn(array $data): bool => !array_key_exists($key, $data) && $data['summary'] === 'kept'))
            ->willReturn(666);

        $this->subject->run(
            $this->createRequest(['type' => 'album_disk_row', 'id' => '666'], ['id' => '666', 'summary' => 'kept', $key => '9']),
            $this->createUploaderGatekeeper()
        );
    }

    public function testRunKeepsAnUploaderFromTheStateAndSizeAndNamesTheirSongs(): void
    {
        $libitem = $this->createMock(Song::class);
        $libitem->method('get_user_owner')->willReturn(42);

        $this->arrangeUploaderEdit($libitem);

        $libitem->expects(static::once())
            ->method('update')
            ->with(self::callback(static fn(array $data): bool => !array_key_exists('enabled', $data) && !array_key_exists('size', $data) && $data['song_owner'] === 42))
            ->willReturn(666);

        $this->subject->run(
            $this->createRequest(['type' => 'song_row', 'id' => '666'], ['id' => '666', 'enabled' => '1', 'size' => '9', 'song_owner' => '7']),
            $this->createUploaderGatekeeper()
        );
    }

    public function testRunKeepsBothMbidsWhenAnUploaderEditsTheirOwnAlbum(): void
    {

        $libitem               = $this->createMock(Album::class);
        $libitem->album_artist = 7;
        $libitem->mbid         = 'aaaaaaaa-1111-2222-3333-444444444444';
        $libitem->mbid_group   = null;
        $libitem->method('get_user_owner')->willReturn(42);

        $this->arrangeUploaderEdit($libitem);

        // the mbids are what Album::check() matches on first, so a forged one would merge the album into another
        $libitem->expects(static::once())
            ->method('update')
            ->with(self::callback(static fn(array $data): bool => $data['mbid'] === 'aaaaaaaa-1111-2222-3333-444444444444'
                && array_key_exists('mbid_group', $data)
                && $data['mbid_group'] === null))
            ->willReturn(666);

        $this->subject->run(
            $this->createRequest(
                ['type' => 'album_row', 'id' => '666'],
                ['id' => '666', 'mbid' => '99999999-8888-7777-6666-555555555555', 'mbid_group' => '99999999-8888-7777-6666-555555555555']
            ),
            $this->createUploaderGatekeeper()
        );
    }

    public function testRunKeepsTheAlbumArtistWhenAnUploaderEditsTheirOwnAlbum(): void
    {

        $libitem               = $this->createMock(Album::class);
        $libitem->album_artist = 7;
        $libitem->method('get_user_owner')->willReturn(42);

        $this->arrangeUploaderEdit($libitem);

        // a posted album artist would hand the album over, a missing one would leave it with no owner
        $libitem->expects(static::once())
            ->method('update')
            ->with(self::callback(static fn(array $data): bool => $data['album_artist'] === 7 && $data['name'] === 'x'))
            ->willReturn(666);

        $this->subject->run(
            $this->createRequest(['type' => 'album_row', 'id' => '666'], ['id' => '666', 'name' => 'x', 'album_artist' => '9']),
            $this->createUploaderGatekeeper()
        );
    }

    public function testRunKeepsTheMbidWhenAnUploaderEditsTheirOwnArtist(): void
    {

        $libitem = $this->createMock(Artist::class);
        $libitem->method('get_user_owner')->willReturn(42);

        $this->arrangeUploaderEdit($libitem);

        // a forged mbid would find nothing, so the rename guard would let a name already taken through
        $libitem->expects(static::once())
            ->method('update')
            ->with(self::callback(static fn(array $data): bool => array_key_exists('mbid', $data) && $data['mbid'] === null))
            ->willReturn(666);

        $this->subject->run(
            $this->createRequest(['type' => 'artist_row', 'id' => '666'], ['id' => '666', 'mbid' => '99999999-8888-7777-6666-555555555555']),
            $this->createUploaderGatekeeper()
        );
    }

    public function testRunLeavesAContentManagerEveryKeyOfTheirOwnUpload(): void
    {

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(42);

        $libitem = $this->createMock(Song::class);
        $libitem->method('get_user_owner')->willReturn(42);

        $this->arrangeUploaderEdit($libitem);
        $this->uploaderRefilingResolver->expects(static::never())->method('resolve');

        // the uploader limits are for accounts that only pass as the owner
        $libitem->expects(static::once())
            ->method('update')
            ->with(self::callback(static fn(array $data): bool => $data['artist'] === '7'
                && $data['album_name'] === 'New'
                && $data['user_upload'] === '9'
                && $data['mbid'] === 'forged'))
            ->willReturn(666);

        $this->subject->run(
            $this->createRequest(
                ['type' => 'song_row', 'id' => '666'],
                ['id' => '666', 'artist' => '7', 'album_name' => 'New', 'user_upload' => '9', 'mbid' => 'forged']
            ),
            $this->createGatekeeper($user)
        );
    }

    public function testRunLeavesAPodcastAloneWhenItsFeedIsNotAUrl(): void
    {
        $libitem = $this->createMock(Podcast::class);
        $this->libraryItemLoader->method('load')->willReturn($libitem);

        $libitem->expects(static::never())->method('setTitle');
        $libitem->expects(static::never())->method('save');

        $this->subject->run(
            $this->createRequest(['type' => 'podcast_row', 'id' => '666'], ['id' => '666', 'feed' => 'not a url', 'title' => 'x', 'website' => '']),
            $this->createGatekeeper()
        );
    }

    public function testRunLetsAnUploaderRefileTheirSongOnlyToWhatTheResolverAllows(): void
    {

        $libitem = $this->createMock(Song::class);
        $libitem->method('get_user_owner')->willReturn(42);

        $this->arrangeUploaderEdit($libitem);

        // the posted artist and names never reach update(); only what the resolver returns does
        $this->uploaderRefilingResolver->expects(static::once())
            ->method('resolve')
            ->with($libitem, 42, self::callback(static fn(array $requested): bool => $requested['artist'] === '7' && $requested['album_name'] === 'New'))
            ->willReturn(['artist' => 9]);

        $libitem->expects(static::once())
            ->method('update')
            ->with(self::callback(static fn(array $data): bool => $data['artist'] === 9
                && !array_key_exists('album', $data)
                && !array_key_exists('album_name', $data)
                && !array_key_exists('artist_name', $data)))
            ->willReturn(666);

        $this->subject->run(
            $this->createRequest(
                ['type' => 'song_row', 'id' => '666'],
                ['id' => '666', 'artist' => '7', 'artist_name' => 'Mine', 'album_name' => 'New']
            ),
            $this->createUploaderGatekeeper()
        );
    }

    // a label is no upload, so its owner still sets its MusicBrainz id like before
    public function testRunLetsTheOwnerOfALabelSetItsMbid(): void
    {

        $libitem       = $this->createMock(Label::class);
        $libitem->mbid = null;
        $libitem->method('get_user_owner')->willReturn(42);

        $this->arrangeUploaderEdit($libitem);

        $libitem->expects(static::once())
            ->method('update')
            ->with(self::callback(static fn(array $data): bool => $data['mbid'] === '99999999-8888-7777-6666-555555555555'))
            ->willReturn(666);

        $this->subject->run(
            $this->createRequest(['type' => 'label_row', 'id' => '666'], ['id' => '666', 'mbid' => '99999999-8888-7777-6666-555555555555']),
            $this->createUploaderGatekeeper()
        );
    }

    public function testRunLoadsATypeThatCarriesNoRowSuffix(): void
    {
        $libitem = $this->createMock(library_item::class);

        $this->libraryItemLoader->expects(static::once())
            ->method('load')
            ->with(LibraryItemEnum::SONG, 666)
            ->willReturn($libitem);

        $libitem->expects(static::once())
            ->method('update')
            ->willReturn(666);

        $this->subject->run(
            $this->createRequest(['type' => 'song', 'id' => '666'], ['id' => '666']),
            $this->createGatekeeper()
        );
    }

    public function testRunLoadsTheItemThroughTheLoaderAndSavesTheScrubbedPostData(): void
    {
        $libitem    = $this->createMock(library_item::class);
        $gatekeeper = $this->createGatekeeper();

        $this->libraryItemLoader->expects(static::once())
            ->method('load')
            ->with(LibraryItemEnum::SONG, 666)
            ->willReturn($libitem);

        // the whole point of the action: whatever the form posted has to reach the model's update() untouched
        $libitem->expects(static::once())
            ->method('update')
            ->with(self::callback(static fn(array $data): bool => $data['title'] === 'some-title'))
            ->willReturn(666);

        $response = $this->subject->run(
            $this->createRequest(['type' => 'song_row', 'id' => '666'], ['id' => '666', 'title' => 'some-title']),
            $gatekeeper
        );

        self::assertInstanceOf(ResponseInterface::class, $response);
    }

    public function testRunNeverAsksTheResolverAboutAnItemThatIsNotASong(): void
    {

        $libitem = $this->createMock(Artist::class);
        $libitem->method('get_user_owner')->willReturn(42);

        $this->arrangeUploaderEdit($libitem);

        $this->uploaderRefilingResolver->expects(static::never())->method('resolve');

        $libitem->expects(static::once())
            ->method('update')
            ->with(self::callback(static fn(array $data): bool => !array_key_exists('artist', $data)))
            ->willReturn(666);

        $this->subject->run(
            $this->createRequest(['type' => 'artist_row', 'id' => '666'], ['id' => '666', 'artist' => '7']),
            $this->createUploaderGatekeeper()
        );
    }

    public function testRunReachesUpdateForAPublicPlaylistWithoutContentManagerAccess(): void
    {
        // filing a public list into your own folder must not need content-manager rights or ownership
        $libitem = $this->createMock(playlist_object::class);
        $libitem->method('isPrivate')->willReturn(false);
        $libitem->method('get_user_owner')->willReturn(1);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(42);

        $gatekeeper = $this->createMock(GuiGatekeeperInterface::class);
        $gatekeeper->method('getUser')->willReturn($user);
        $gatekeeper->method('mayAccess')
            ->willReturnCallback(static fn(AccessTypeEnum $type, AccessLevelEnum $level): bool => $level === AccessLevelEnum::USER);
        $gatekeeper->method('mayEditUpload')->willReturn(true);

        $this->configContainer->method('isFeatureEnabled')
            ->with(ConfigurationKeyEnum::DEMO_MODE)
            ->willReturn(false);

        $this->libraryItemLoader->expects(static::once())
            ->method('load')
            ->with(LibraryItemEnum::PLAYLIST, 666)
            ->willReturn($libitem);

        $libitem->expects(static::once())
            ->method('update')
            ->willReturn(666);

        $this->subject->run(
            $this->createRequest(['type' => 'playlist_row', 'id' => '666'], ['id' => '666', 'folder' => '3']),
            $gatekeeper
        );
    }

    public function testRunRefusesAPostFromAnotherSite(): void
    {
        $referer = $_SERVER['HTTP_REFERER'] ?? null;
        $webPath = AmpConfig::get('web_path');
        AmpConfig::set('web_path', 'https://music.example', true);
        $_SERVER['HTTP_REFERER'] = 'https://evil.example/page';

        $libitem = $this->createMock(library_item::class);
        $libitem->expects(static::never())->method('update');
        $this->libraryItemLoader->method('load')->willReturn($libitem);

        try {
            $this->expectException(AccessDeniedException::class);
            $this->subject->run($this->createRequest(['type' => 'song_row', 'id' => '666'], ['id' => '666']), $this->createGatekeeper());
        } finally {
            AmpConfig::set('web_path', $webPath, true);
            if ($referer === null) {
                unset($_SERVER['HTTP_REFERER']);
            } else {
                $_SERVER['HTTP_REFERER'] = $referer;
            }
        }
    }

    public function testRunRefusesAPrivatePlaylistWithoutContentManagerAccess(): void
    {
        $libitem = $this->createMock(playlist_object::class);
        $libitem->method('isPrivate')->willReturn(true);
        $libitem->method('get_user_owner')->willReturn(1);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(42);

        $gatekeeper = $this->createMock(GuiGatekeeperInterface::class);
        $gatekeeper->method('getUser')->willReturn($user);
        $gatekeeper->method('mayAccess')
            ->willReturnCallback(static fn(AccessTypeEnum $type, AccessLevelEnum $level): bool => $level === AccessLevelEnum::USER);

        $this->libraryItemLoader->method('load')->willReturn($libitem);
        $libitem->expects(static::never())->method('update');

        self::assertNull(
            $this->subject->run(
                $this->createRequest(['type' => 'playlist_row', 'id' => '666'], ['id' => '666', 'folder' => '3']),
                $gatekeeper
            )
        );
    }

    /**
     * @param class-string<library_item> $className
     */
    #[DataProvider('provideUploadTypes')]
    public function testRunRefusesTheOwnerOfAnUploadWhenUploadAllowEditIsOff(string $className): void
    {

        $libitem = $this->createMock($className);
        $libitem->method('get_user_owner')->willReturn(42);

        $this->arrangeUploaderEdit($libitem);

        // the edit button is hidden then, and a posted form must not re-file the upload either
        $libitem->expects(static::never())->method('update');

        self::assertNull(
            $this->subject->run(
                $this->createRequest(['type' => 'song_row', 'id' => '666'], ['id' => '666', 'artist' => '7']),
                $this->createUploaderGatekeeper(false)
            )
        );
    }

    public function testRunResolvesShareThroughItsOwnRepository(): void
    {
        // `share` is editable but is not a library_item, so the loader can never serve it and must not be asked
        $share = $this->createMock(Share::class);
        $user  = $this->createMock(User::class);

        $this->libraryItemLoader->expects(static::never())->method('load');
        $this->shareRepository->expects(static::once())
            ->method('findById')
            ->with(666)
            ->willReturn($share);

        $share->expects(static::once())
            ->method('update')
            ->with(self::isType('array'), $user)
            ->willReturn(true);

        $this->subject->run(
            $this->createRequest(['type' => 'share_row', 'id' => '666'], ['id' => '666']),
            $this->createGatekeeper($user)
        );
    }

    public function testRunReturnsNullInDemoMode(): void
    {
        $libitem = $this->createMock(library_item::class);

        $this->libraryItemLoader->method('load')->willReturn($libitem);
        $libitem->expects(static::never())->method('update');

        $this->configContainer->method('isFeatureEnabled')
            ->with(ConfigurationKeyEnum::DEMO_MODE)
            ->willReturn(true);

        self::assertNull(
            $this->subject->run(
                $this->createRequest(['type' => 'song_row', 'id' => '666'], ['id' => '666']),
                $this->createGatekeeper()
            )
        );
    }

    public function testRunReturnsNullWhenNoIdWasPosted(): void
    {
        $libitem = $this->createMock(library_item::class);

        $this->libraryItemLoader->method('load')->willReturn($libitem);
        $libitem->expects(static::never())->method('update');

        self::assertNull(
            $this->subject->run(
                $this->createRequest(['type' => 'song_row', 'id' => '666'], ['title' => 'some-title']),
                $this->createGatekeeper()
            )
        );
    }

    public function testRunReturnsNullWhenTheItemDoesNotExist(): void
    {
        $this->libraryItemLoader->method('load')->willReturn(null);

        self::assertNull(
            $this->subject->run(
                $this->createRequest(['type' => 'song_row', 'id' => '666'], ['id' => '666']),
                $this->createGatekeeper()
            )
        );
    }

    public function testRunReturnsNullWhenTheUserMayNotEdit(): void
    {
        $libitem = $this->createMock(library_item::class);

        $this->libraryItemLoader->method('load')->willReturn($libitem);
        $libitem->expects(static::never())->method('update');

        $gatekeeper = $this->createMock(GuiGatekeeperInterface::class);
        $gatekeeper->method('getUser')->willReturn(null);
        $gatekeeper->method('mayAccess')->willReturn(false);

        self::assertNull(
            $this->subject->run(
                $this->createRequest(['type' => 'song_row', 'id' => '666'], ['id' => '666']),
                $gatekeeper
            )
        );
    }

    public function testRunReturnsNullWithoutLoadingWhenTheTypeIsNotEditable(): void
    {
        $this->libraryItemLoader->expects(static::never())->method('load');
        $this->shareRepository->expects(static::never())->method('findById');

        self::assertNull(
            $this->subject->run(
                $this->createRequest(['type' => 'catalog_row', 'id' => '666'], ['id' => '666']),
                $this->createGatekeeper()
            )
        );
    }

    public function testRunSavesAPodcastPostedWithoutAWebsite(): void
    {
        $libitem = $this->createMock(Podcast::class);
        $this->libraryItemLoader->method('load')->willReturn($libitem);

        $libitem->method('setTitle')->willReturnSelf();
        $libitem->method('setFeedUrl')->willReturnSelf();
        $libitem->method('getWebsite')->willReturn('https://example.org');
        $libitem->expects(static::once())->method('setWebsite')->with('https://example.org')->willReturnSelf();
        $libitem->method('setDescription')->willReturnSelf();
        $libitem->method('setLanguage')->willReturnSelf();
        $libitem->method('setGenerator')->willReturnSelf();
        $libitem->method('setCopyright')->willReturnSelf();
        $libitem->expects(static::once())->method('save');

        $this->subject->run(
            $this->createRequest(['type' => 'podcast_row', 'id' => '666'], ['id' => '666', 'feed' => 'https://example.org/feed.xml']),
            $this->createGatekeeper()
        );
    }

    public function testRunSavesAPodcastWithTheFeedAndTitleThatWerePosted(): void
    {
        $libitem = $this->createMock(Podcast::class);
        $this->libraryItemLoader->method('load')->willReturn($libitem);

        $libitem->expects(static::once())->method('setTitle')->with('New Title')->willReturnSelf();
        $libitem->expects(static::once())->method('setFeedUrl')->with('https://example.org/feed.xml')->willReturnSelf();
        // a website that is no url keeps the stored one
        $libitem->method('getWebsite')->willReturn('https://example.org');
        $libitem->expects(static::once())->method('setWebsite')->with('https://example.org')->willReturnSelf();
        $libitem->method('setDescription')->willReturnSelf();
        $libitem->method('setLanguage')->willReturnSelf();
        $libitem->method('setGenerator')->willReturnSelf();
        $libitem->method('setCopyright')->willReturnSelf();
        $libitem->expects(static::once())->method('save');

        $this->subject->run(
            $this->createRequest(
                ['type' => 'podcast_row', 'id' => '666'],
                ['id' => '666', 'feed' => 'https://example.org/feed.xml', 'title' => 'New Title', 'website' => 'nonsense']
            ),
            $this->createGatekeeper()
        );
    }

    public function testRunStripsMarkupFromThePostedValues(): void
    {
        $libitem = $this->createMock(library_item::class);

        $this->libraryItemLoader->method('load')->willReturn($libitem);

        $captured = null;
        $libitem->expects(static::once())
            ->method('update')
            ->with(self::callback(static function (array $data) use (&$captured): bool {
                $captured = $data;

                return true;
            }))
            ->willReturn(666);

        $this->subject->run(
            $this->createRequest(
                ['type' => 'song_row', 'id' => '666'],
                ['id' => '666', 'title' => '<script>alert(1)</script>']
            ),
            $this->createGatekeeper()
        );

        self::assertIsArray($captured);
        self::assertStringNotContainsString('<script>', (string) $captured['title']);
    }

    public function testRunStripsUserUploadWhenAnUploaderEditsTheirOwnSong(): void
    {
        // an uploader may not re-file their own upload onto another account, so user_upload never reaches update()
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(42);

        $libitem = $this->createMock(Song::class);
        $libitem->method('get_user_owner')->willReturn(42);

        $gatekeeper = $this->createMock(GuiGatekeeperInterface::class);
        $gatekeeper->method('getUser')->willReturn($user);
        // the owner passes the edit gate at USER level, but is below content manager, which triggers the stripping
        $gatekeeper->method('mayAccess')
            ->willReturnCallback(static fn(AccessTypeEnum $type, AccessLevelEnum $level): bool => $level === AccessLevelEnum::USER);
        $gatekeeper->method('mayEditUpload')->willReturn(true);

        $this->configContainer->method('isFeatureEnabled')
            ->with(ConfigurationKeyEnum::DEMO_MODE)
            ->willReturn(false);

        $this->libraryItemLoader->expects(static::once())
            ->method('load')
            ->with(LibraryItemEnum::SONG, 666)
            ->willReturn($libitem);

        $libitem->expects(static::once())
            ->method('update')
            ->with(self::callback(static fn(array $data): bool => !array_key_exists('user_upload', $data) && $data['title'] === 'x'))
            ->willReturn(666);

        $this->subject->run(
            $this->createRequest(
                ['type' => 'song_row', 'id' => '666'],
                ['id' => '666', 'title' => 'x', 'user_upload' => '99']
            ),
            $gatekeeper
        );
    }

    protected function setUp(): void
    {
        $this->configContainer   = $this->createMock(ConfigContainerInterface::class);
        $this->browseFactory     = $this->createMock(BrowseFactoryInterface::class);
        $this->labelRepository   = $this->createMock(LabelRepositoryInterface::class);
        $this->libraryItemLoader = $this->createMock(LibraryItemLoaderInterface::class);
        $this->logger            = $this->createMock(LoggerInterface::class);
        $this->responseFactory   = $this->createMock(ResponseFactoryInterface::class);
        $this->shareRepository   = $this->createMock(ShareRepositoryInterface::class);
        $this->streamFactory     = $this->createMock(StreamFactoryInterface::class);

        $this->uploaderRefilingResolver = $this->createMock(UploaderRefilingResolverInterface::class);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('withHeader')->willReturnSelf();
        $response->method('withBody')->willReturnSelf();
        $this->responseFactory->method('createResponse')->willReturn($response);
        $this->streamFactory->method('createStream')->willReturn($this->createMock(StreamInterface::class));

        $this->subject = new EditObjectAction(
            $this->configContainer,
            $this->labelRepository,
            $this->libraryItemLoader,
            $this->logger,
            $this->responseFactory,
            $this->shareRepository,
            $this->browseFactory,
            $this->streamFactory,
            $this->uploaderRefilingResolver
        );
    }

    private function arrangeUploaderEdit(library_item $libitem): void
    {
        $this->configContainer->method('isFeatureEnabled')->willReturn(false);
        $this->libraryItemLoader->method('load')->willReturn($libitem);
    }

    private function createGatekeeper(?User $user = null): GuiGatekeeperInterface&MockObject
    {
        $gatekeeper = $this->createMock(GuiGatekeeperInterface::class);
        $gatekeeper->method('getUser')->willReturn($user);
        $gatekeeper->method('mayAccess')
            ->with(AccessTypeEnum::INTERFACE, self::isInstanceOf(AccessLevelEnum::class))
            ->willReturn(true);
        $gatekeeper->method('mayEditUpload')->willReturn(true);

        return $gatekeeper;
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $body
     */
    private function createRequest(array $query, array $body): ServerRequestInterface&MockObject
    {
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn($query);
        $request->method('getParsedBody')->willReturn($body);

        return $request;
    }

    private function createUploaderGatekeeper(bool $mayEditUpload = true): GuiGatekeeperInterface&MockObject
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(42);

        $gatekeeper = $this->createMock(GuiGatekeeperInterface::class);
        $gatekeeper->method('getUser')->willReturn($user);
        $gatekeeper->method('mayAccess')
            ->willReturnCallback(static fn(AccessTypeEnum $type, AccessLevelEnum $level): bool => $level === AccessLevelEnum::USER);
        $gatekeeper->method('mayEditUpload')->willReturn($mayEditUpload);

        return $gatekeeper;
    }
}
