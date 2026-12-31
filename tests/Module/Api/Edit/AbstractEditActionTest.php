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

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\Query\Browse;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Database\Query\Search;
use Ampache\Module\Song\UploaderRefilingResolverInterface;
use Ampache\Repository\LabelRepositoryInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\AlbumDisk;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\Broadcast;
use Ampache\Repository\Model\Label;
use Ampache\Repository\Model\library_item;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\Live_Stream;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\Podcast;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\Share;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\Tag;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Video;
use Ampache\Repository\ShareRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Log\NullLogger;

/**
 * Who gets past the gate every edit action shares, for each kind of item the dialog edits.
 *
 * A request that is let through answers with a response, a refused one with null.
 */
class AbstractEditActionTest extends TestCase
{
    private const int SOMEONE_ELSE = 7;
    private const int VIEWER       = 42;

    /** @var list<array{LibraryItemEnum, int}> */
    private array $loaded = [];

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideEditableTypes(): iterable
    {
        // a type the loader knows, with and without the row suffix its template carries
        yield 'song row' => ['song_row', true];
        yield 'album disk row' => ['album_disk_row', true];
        yield 'podcast episode row' => ['podcast_episode_row', true];
        yield 'bare song' => ['song', true];
        yield 'upper case' => ['SONG_ROW', true];
        yield 'markup around the name' => ['<b>song</b>_row', false];

        // rows of the interface that are no library item
        yield 'catalog row' => ['catalog_row', false];
        yield 'user row' => ['user_row', false];
        yield 'no type at all' => ['', false];
        yield 'a suffix alone' => ['_row', false];
    }

    /**
     * @return iterable<string, array{string, bool, ?AccessLevelEnum, bool, bool, bool}>
     */
    public static function provideRolesAndItems(): iterable
    {
        $roles = [
            'nobody' => [null, false],
            'guest' => [AccessLevelEnum::GUEST, false],
            'user' => [AccessLevelEnum::USER, false],
            'content manager' => [AccessLevelEnum::CONTENT_MANAGER, true],
            'manager' => [AccessLevelEnum::MANAGER, true],
            'admin' => [AccessLevelEnum::ADMIN, true],
        ];

        // an upload is let through for whom mayEditUpload() allows, the rule itself is GuiGatekeeperTest's
        yield 'song, user owning it, may edit uploads' => ['song', true, AccessLevelEnum::USER, true, true, true];
        yield 'song, user owning it, may not edit uploads' => ['song', true, AccessLevelEnum::USER, true, false, false];
        yield 'song, user not owning it, may not edit uploads' => ['song', true, AccessLevelEnum::USER, false, false, false];
        yield 'song, content manager not owning it, may edit uploads' => ['song', true, AccessLevelEnum::CONTENT_MANAGER, false, true, true];
        yield 'song, nobody, may not edit uploads' => ['song', true, null, false, false, false];
        yield 'album, user owning it, may edit uploads' => ['album', true, AccessLevelEnum::USER, true, true, true];
        yield 'album, user owning it, may not edit uploads' => ['album', true, AccessLevelEnum::USER, true, false, false];
        yield 'album disk, user owning it, may not edit uploads' => ['album_disk', true, AccessLevelEnum::USER, true, false, false];
        yield 'artist, user owning it, may not edit uploads' => ['artist', true, AccessLevelEnum::USER, true, false, false];
        yield 'artist, manager not owning it, may edit uploads' => ['artist', true, AccessLevelEnum::MANAGER, false, true, true];

        // owned, but not an upload: mayEditUpload() does not reach it
        foreach (['label', 'broadcast', 'share', 'playlist', 'search'] as $type) {
            foreach ($roles as $role => [$level, $manages]) {
                $isUser = $level === AccessLevelEnum::USER;
                yield "$type, $role owning it" => [$type, true, $level, true, false, $manages || $isUser];
                yield "$type, $role not owning it" => [$type, true, $level, false, false, $manages];
            }
        }

        // nobody owns these, so they are for content managers
        foreach (['podcast', 'podcast_episode', 'video', 'tag', 'live_stream'] as $type) {
            foreach ($roles as $role => [$level, $manages]) {
                yield "$type, $role" => [$type, true, $level, false, false, $manages];
            }
        }

        // a public list is filed into a folder of one's own by any user, whoever owns it
        foreach (['playlist', 'search'] as $type) {
            foreach ($roles as $role => [$level, $manages]) {
                $isUser = $level === AccessLevelEnum::USER;
                yield "public $type, $role not owning it" => [$type, false, $level, false, false, $manages || $isUser];
            }
        }
    }

    public function testABrowseIsOnlyCreatedForAPositiveBrowseId(): void
    {
        $browseFactory = $this->createMock(BrowseFactoryInterface::class);
        $browseFactory->expects(self::once())
            ->method('create')
            ->with(12)
            ->willReturn($this->createStub(Browse::class));

        $subject = $this->createSubject($this->createItem('song', true, true), false, $browseFactory);

        $subject->run($this->createRequest(['type' => 'song_row', 'id' => '666', 'browse_id' => '12'], ['id' => '666']), $this->createGatekeeper(AccessLevelEnum::ADMIN));
        $subject->run($this->createRequest(['type' => 'song_row', 'id' => '666', 'browse_id' => '0'], ['id' => '666']), $this->createGatekeeper(AccessLevelEnum::ADMIN));
        $subject->run($this->createRequest(['type' => 'song_row', 'id' => '666', 'browse_id' => '-3'], ['id' => '666']), $this->createGatekeeper(AccessLevelEnum::ADMIN));
    }

    public function testAnArrayValuedTypeOrIdIsReadAsMissing(): void
    {
        $subject = $this->createSubject($this->createItem('song', true, true), false);

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['type' => ['song_row'], 'id' => ['666']]);
        $request->method('getParsedBody')->willReturn(['id' => '666']);

        self::assertNull($subject->run($request, $this->createGatekeeper(AccessLevelEnum::ADMIN)));
        self::assertSame([], $this->loaded);
    }

    public function testDemoModeRefusesEvenAnAdmin(): void
    {
        $subject = $this->createSubject($this->createItem('song', true, true), true);

        self::assertNull(
            $subject->run($this->createRequest(['type' => 'song_row', 'id' => '666'], ['id' => '666']), $this->createGatekeeper(AccessLevelEnum::ADMIN))
        );
    }

    #[DataProvider('provideEditableTypes')]
    public function testOnlyALibraryItemTypeReachesTheLoader(string $type, bool $expected): void
    {
        $shareRepository = $this->createMock(ShareRepositoryInterface::class);
        $shareRepository->expects(self::never())->method('findById');

        $subject = $this->createSubject($this->createItem('song', true, true), false, null, $shareRepository);
        $subject->run($this->createRequest(['type' => $type, 'id' => '666'], ['id' => '666']), $this->createGatekeeper(AccessLevelEnum::ADMIN));

        self::assertSame($expected, $this->loaded !== []);
    }

    #[DataProvider('provideRolesAndItems')]
    public function testOnlyTheRightRoleGetsPastTheGate(
        string $type,
        bool $private,
        ?AccessLevelEnum $role,
        bool $owner,
        bool $mayEditUpload,
        bool $expected,
    ): void {
        $subject  = $this->createSubject($this->createItem($type, $owner, $private), false);
        $response = $subject->run(
            $this->createRequest(['type' => $type . '_row', 'id' => '666'], ['id' => '666']),
            $this->createGatekeeper($role, $mayEditUpload)
        );

        self::assertSame($expected, $response instanceof ResponseInterface);
    }

    public function testOnlyTheRowSuffixIsCutFromTheType(): void
    {
        $subject = $this->createSubject($this->createItem('album_disk', true, true), false);

        $subject->run($this->createRequest(['type' => 'album_disk', 'id' => '666'], ['id' => '666']), $this->createGatekeeper(AccessLevelEnum::ADMIN));
        $subject->run($this->createRequest(['type' => 'album_disk_row', 'id' => '666'], ['id' => '666']), $this->createGatekeeper(AccessLevelEnum::ADMIN));

        self::assertSame([[LibraryItemEnum::ALBUM_DISK, 666], [LibraryItemEnum::ALBUM_DISK, 666]], $this->loaded);
    }

    public function testTheIdComesFromTheQueryAndNeverFromTheBody(): void
    {
        $subject = $this->createSubject($this->createItem('song', true, true), false);

        $subject->run($this->createRequest(['type' => 'song_row', 'id' => '666'], ['id' => '5']), $this->createGatekeeper(AccessLevelEnum::ADMIN));
        $subject->run($this->createRequest(['type' => 'song_row'], ['id' => '5']), $this->createGatekeeper(AccessLevelEnum::ADMIN));

        self::assertSame([[LibraryItemEnum::SONG, 666], [LibraryItemEnum::SONG, 0]], $this->loaded);
    }

    public function testThePostedTypeWinsOverTheOneInTheQuery(): void
    {
        $subject = $this->createSubject($this->createItem('song', true, true), false);

        $subject->run(
            $this->createRequest(['type' => 'album_row', 'object_type' => 'artist', 'id' => '666'], ['id' => '666', 'type' => 'song_row']),
            $this->createGatekeeper(AccessLevelEnum::ADMIN)
        );
        $subject->run(
            $this->createRequest(['type' => 'album_row', 'object_type' => 'artist', 'id' => '666'], ['id' => '666']),
            $this->createGatekeeper(AccessLevelEnum::ADMIN)
        );
        // object_type is the last resort and carries no suffix to cut
        $subject->run(
            $this->createRequest(['object_type' => 'podcast_episode', 'id' => '666'], ['id' => '666']),
            $this->createGatekeeper(AccessLevelEnum::ADMIN)
        );

        self::assertSame(
            [[LibraryItemEnum::SONG, 666], [LibraryItemEnum::ALBUM, 666], [LibraryItemEnum::PODCAST_EPISODE, 666]],
            $this->loaded
        );
    }

    private function createGatekeeper(?AccessLevelEnum $role, bool $mayEditUpload = true): GuiGatekeeperInterface&Stub
    {
        $user = null;
        if ($role instanceof AccessLevelEnum) {
            $user = $this->createStub(User::class);
            $user->method('getId')->willReturn(self::VIEWER);
        }

        $gatekeeper = $this->createStub(GuiGatekeeperInterface::class);
        $gatekeeper->method('getUser')->willReturn($user);
        $gatekeeper->method('mayAccess')->willReturnCallback(
            static fn(AccessTypeEnum $type, AccessLevelEnum $level): bool => $role instanceof AccessLevelEnum && $role->value >= $level->value
        );
        $gatekeeper->method('mayEditUpload')->willReturn($mayEditUpload);

        return $gatekeeper;
    }

    private function createItem(string $type, bool $owner, bool $private): library_item|Share
    {
        $item = $this->createStub(match ($type) {
            'song' => Song::class,
            'album' => Album::class,
            'album_disk' => AlbumDisk::class,
            'artist' => Artist::class,
            'label' => Label::class,
            'broadcast' => Broadcast::class,
            'share' => Share::class,
            'playlist' => Playlist::class,
            'search' => Search::class,
            'podcast' => Podcast::class,
            'podcast_episode' => Podcast_Episode::class,
            'video' => Video::class,
            'tag' => Tag::class,
            default => Live_Stream::class,
        });
        // the kinds nobody owns answer null themselves, so only an owned kind gets an owner here
        $owned = !in_array($type, ['podcast', 'podcast_episode', 'video', 'tag', 'live_stream'], true);
        $item->method('get_user_owner')->willReturn(match (true) {
            !$owned => null,
            $owner => self::VIEWER,
            default => self::SOMEONE_ELSE,
        });
        if ($item instanceof Playlist || $item instanceof Search) {
            $item->method('isPrivate')->willReturn($private);
        }
        if ($item instanceof Album || $item instanceof AlbumDisk) {
            $item->album_artist = 3;
        }
        if ($item instanceof AlbumDisk) {
            $item->mbid       = null;
            $item->mbid_group = null;
        }

        return $item;
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     */
    private function createRequest(array $query, array $body): ServerRequestInterface&Stub
    {
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn($query);
        $request->method('getParsedBody')->willReturn($body);

        return $request;
    }

    private function createSubject(
        library_item|Share $item,
        bool $demoMode,
        ?BrowseFactoryInterface $browseFactory = null,
        ?ShareRepositoryInterface $shareRepository = null,
    ): EditObjectAction {
        $config = $this->createStub(ConfigContainerInterface::class);
        $config->method('isFeatureEnabled')->willReturnMap([
            [ConfigurationKeyEnum::DEMO_MODE, $demoMode],
        ]);

        $loader = $this->createStub(LibraryItemLoaderInterface::class);
        $loader->method('load')->willReturnCallback(function (LibraryItemEnum $itemType, int $itemId) use ($item): ?library_item {
            $this->loaded[] = [$itemType, $itemId];

            return ($item instanceof library_item) ? $item : null;
        });

        if (!$shareRepository instanceof ShareRepositoryInterface) {
            $shareRepository = $this->createStub(ShareRepositoryInterface::class);
            $shareRepository->method('findById')->willReturn(($item instanceof Share) ? $item : null);
        }

        $response = $this->createStub(ResponseInterface::class);
        $response->method('withHeader')->willReturnSelf();
        $response->method('withBody')->willReturnSelf();
        $responseFactory = $this->createStub(ResponseFactoryInterface::class);
        $responseFactory->method('createResponse')->willReturn($response);
        $streamFactory = $this->createStub(StreamFactoryInterface::class);
        $streamFactory->method('createStream')->willReturn($this->createStub(StreamInterface::class));

        return new EditObjectAction(
            $config,
            $this->createStub(LabelRepositoryInterface::class),
            $loader,
            new NullLogger(),
            $responseFactory,
            $shareRepository,
            $browseFactory ?? $this->createStub(BrowseFactoryInterface::class),
            $streamFactory,
            $this->createStub(UploaderRefilingResolverInterface::class)
        );
    }
}
