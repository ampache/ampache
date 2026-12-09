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

namespace Ampache\Module\Authorization\Rights;

use Ampache\Gui\NowPlaying\NowPlayingSongRowView;
use Ampache\Module\Api\Jellyfin\JellyfinItemMapper;
use Ampache\Module\Api\Jellyfin\Method\JellyfinMethodInterface;
use Ampache\Module\Api\Jellyfin\Method\UserData\FavoriteMethod;
use Ampache\Module\Api\Jellyfin\Method\UserData\RatingMethod;
use Ampache\Module\Api\Method\Api3\Rate3Method;
use Ampache\Module\Api\Method\Api3\ToggleFollow3Method;
use Ampache\Module\Api\Method\Api4\Flag4Method;
use Ampache\Module\Api\Method\Api4\Rate4Method;
use Ampache\Module\Api\Method\Api4\RecordPlay4Method;
use Ampache\Module\Api\Method\Api4\ToggleFollow4Method;
use Ampache\Module\Api\Method\Api5\Flag5Method;
use Ampache\Module\Api\Method\Api5\Rate5Method;
use Ampache\Module\Api\Method\Api5\RecordPlay5Method;
use Ampache\Module\Api\Method\Api5\ToggleFollow5Method;
use Ampache\Module\Api\Method\Api8\Flag8Method;
use Ampache\Module\Api\Method\Api8\Rate8Method;
use Ampache\Module\Api\Method\Api8\RecordPlay8Method;
use Ampache\Module\Api\Method\Api8\ToggleFollow8Method;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\OpenSubsonic\Handler\ChatHandler as OpenSubsonicChatHandler;
use Ampache\Module\Api\OpenSubsonic\OpenSubsonicResponseHandlerInterface;
use Ampache\Module\Api\OpenSubsonic_Json_Data;
use Ampache\Module\Api\OpenSubsonic_Xml_Data;
use Ampache\Module\Api\Subsonic\Handler\ChatHandler;
use Ampache\Module\Api\Subsonic\SubsonicResponseHandlerInterface;
use Ampache\Module\Api\Subsonic_Api;
use Ampache\Module\Api\Subsonic_Json_Data;
use Ampache\Module\Api\Subsonic_Xml_Data;
use Ampache\Module\Application\Admin\Shout\DeleteAction;
use Ampache\Module\Application\Admin\Shout\EditShoutAction;
use Ampache\Module\Application\Admin\Shout\ShowAction as ShoutShowAction;
use Ampache\Module\Application\Admin\Shout\ShowDeleteAction;
use Ampache\Module\Application\Admin\Shout\ShowEditAction;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Application\Exception\ObjectNotFoundException;
use Ampache\Module\Application\PrivateMessage\AddMessageAction;
use Ampache\Module\Application\PrivateMessage\ConfirmDeleteAction as MessageConfirmDeleteAction;
use Ampache\Module\Application\PrivateMessage\DeleteAction as MessageDeleteAction;
use Ampache\Module\Application\PrivateMessage\SetIsReadAction;
use Ampache\Module\Application\PrivateMessage\ShowAction as MessageShowAction;
use Ampache\Module\Application\PrivateMessage\ShowAddMessageAction;
use Ampache\Module\Application\Shout\AddShoutAction;
use Ampache\Module\Application\Shout\ShowAddShoutAction;
use Ampache\Module\Application\Stats\AbstractGraphRendererAction;
use Ampache\Module\Application\Stats\GraphAction;
use Ampache\Module\Application\Stats\ShowAction as StatsShowAction;
use Ampache\Module\Application\Stats\ShowUserAction;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\database_object;
use Ampache\Module\Shout\ShoutCreatorInterface;
use Ampache\Module\Shout\ShoutObjectLoaderInterface;
use Ampache\Module\Shout\ShoutRenderer;
use Ampache\Module\User\Following\UserFollowTogglerInterface;
use Ampache\Module\User\PrivateMessage\PrivateMessageCreatorInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\Ui;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\PrivateMessageInterface;
use Ampache\Repository\Model\Shoutbox;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\PrivateMessageRepositoryInterface;
use Ampache\Repository\RatingRepositoryInterface;
use Ampache\Repository\ShoutRepositoryInterface;
use Ampache\Repository\SongRepositoryInterface;
use Ampache\Repository\UserflagRepositoryInterface;
use Ampache\Repository\UserRepositoryInterface;
use Closure;
use DateTime;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionMethod;

/**
 * The social rows of the rights matrix against the guards that decide them
 */
class SocialRightsTest extends AbstractRightsProbeTestCase
{
    #[Override]
    protected static function category(): RightCategoryEnum
    {
        return RightCategoryEnum::SOCIAL;
    }

    #[Override]
    protected static function interfaceUnprobed(): array
    {
        return [
            ShowUserAction::class . '::run' => 'renders the statistics page of a user, read from the database',
            Ui::class . '::showHeader' => 'renders the header of every page',
            NowPlayingSongRowView::class . '::showUserBlock' => 'shows the listener beside the ratings, which showRatings() decides on its own',
        ];
    }

    #[Override]
    protected static function unprobed(): array
    {
        return [
            'social.rate@web',
            'social.rate@subsonic',
            'social.flag@web',
            'social.flag@subsonic',
            'social.follow@web',
        ];
    }

    #[Override]
    protected function interfaceProbes(): array
    {
        return [
            ShowAddShoutAction::class . '::run' => $this->offersToShout(...),
            ShoutRenderer::class . '::render' => $this->rendersThePostLink(...),
        ];
    }

    #[Override]
    protected function probes(): array
    {
        $factory = new Psr17Factory();

        return [
            'social.rate@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->rateThroughApi(new Rate8Method($this->config), ['filter' => '1', 'type' => 'song', 'rating' => '3']),
                fn(): bool => $this->rateThroughApi(new Rate5Method($this->config, $factory), ['id' => '1', 'type' => 'song', 'rating' => '3']),
                fn(): bool => $this->rateThroughApi(new Rate4Method(), ['id' => '1', 'type' => 'song', 'rating' => '3', 'api_format' => 'json']),
                fn(): bool => $this->rateThroughApi(new Rate3Method(), ['id' => '1', 'type' => 'song', 'rating' => '3'])
            ),
            'social.rate@jellyfin' => fn(): bool => $this->callJellyfin(new RatingMethod(new JellyfinItemMapper())),
            'social.flag@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->flagThroughApi(new Flag8Method($this->config), ['filter' => '1', 'type' => 'song', 'flag' => '1']),
                fn(): bool => $this->flagThroughApi(new Flag5Method($this->config, $factory), ['id' => '1', 'type' => 'song', 'flag' => '1']),
                fn(): bool => $this->flagThroughApi(new Flag4Method(), ['id' => '1', 'type' => 'song', 'flag' => '1', 'api_format' => 'json'])
            ),
            'social.flag@jellyfin' => fn(): bool => $this->callJellyfin(new FavoriteMethod(new JellyfinItemMapper())),
            'social.shout@web' => fn(): bool => $this->reachesTheFormToken(
                fn(RequestParserInterface $requestParser): ResponseInterface => new AddShoutAction(
                    $factory,
                    $this->config,
                    $this->createStub(ShoutCreatorInterface::class),
                    $requestParser,
                    $this->createStub(ShoutObjectLoaderInterface::class)
                )->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
            ),
            'social.shout_delete@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->reachesTheFormToken(
                    fn(RequestParserInterface $requestParser): ?ResponseInterface => new DeleteAction(
                        $this->createStub(UiInterface::class),
                        $requestParser,
                        $this->config,
                        $this->createShoutRepository()
                    )->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
                ),
                fn(): bool => $this->opensThePage(ShoutShowAction::class),
                fn(): bool => $this->opensThePage(ShowDeleteAction::class, ['shoutRepository' => $this->createShoutRepository()])
            ),
            'social.shout_edit@web' => fn(): bool => $this->agreeing(
                $this->editShout(...),
                $this->showTheShoutEdit(...)
            ),
            'social.message@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->reachesTheFormToken(
                    fn(RequestParserInterface $requestParser): ?ResponseInterface => new AddMessageAction(
                        $this->config,
                        $this->createStub(UiInterface::class),
                        $this->createStub(PrivateMessageCreatorInterface::class),
                        $this->createStub(ModelFactoryInterface::class),
                        $requestParser
                    )->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
                ),
                fn(): bool => $this->opensThePage(ShowAddMessageAction::class)
            ),
            'social.message@subsonic' => fn(): bool => $this->agreeing(
                fn(): bool => $this->chatThroughSubsonic(
                    SubsonicResponseHandlerInterface::class,
                    fn(PrivateMessageRepositoryInterface $repository, SubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => new ChatHandler(
                        $repository,
                        $responseHandler,
                        $this->createStub(Subsonic_Json_Data::class),
                        $this->createStub(Subsonic_Xml_Data::class)
                    )->addchatmessage(['message' => 'hello'], $viewer)
                ),
                fn(): bool => $this->chatThroughSubsonic(
                    OpenSubsonicResponseHandlerInterface::class,
                    fn(PrivateMessageRepositoryInterface $repository, OpenSubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => new OpenSubsonicChatHandler(
                        $repository,
                        $responseHandler,
                        $this->createStub(OpenSubsonic_Json_Data::class),
                        $this->createStub(OpenSubsonic_Xml_Data::class)
                    )->addchatmessage(['message' => 'hello'], $viewer)
                )
            ),
            'social.follow@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->followThroughApi(fn(UserFollowTogglerInterface $toggler): MethodInterface => new ToggleFollow8Method($this->config, $toggler)),
                fn(): bool => $this->followThroughApi(fn(UserFollowTogglerInterface $toggler): MethodInterface => new ToggleFollow5Method($this->config, $factory, $toggler)),
                fn(): bool => $this->followThroughApi(fn(UserFollowTogglerInterface $toggler): MethodInterface => new ToggleFollow4Method($toggler)),
                fn(): bool => $this->followThroughApi(fn(UserFollowTogglerInterface $toggler): MethodInterface => new ToggleFollow3Method($toggler))
            ),
            'social.record_play@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->recordPlayOfSomeoneElse(
                    fn(ModelFactoryInterface $modelFactory, UserRepositoryInterface $userRepository): MethodInterface => new RecordPlay8Method($modelFactory, $this->privilegeChecker, $userRepository)
                ),
                fn(): bool => $this->recordPlayOfSomeoneElse(
                    fn(ModelFactoryInterface $modelFactory, UserRepositoryInterface $userRepository): MethodInterface => new RecordPlay5Method($modelFactory, $this->privilegeChecker, $factory, $userRepository)
                ),
                $this->recordPlayOfSomeoneElseThroughApi4(...)
            ),
            'social.message_read@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->opensThePage(MessageShowAction::class),
                fn(): bool => $this->changeOwnMessage(SetIsReadAction::class),
                fn(): bool => $this->changeOwnMessage(MessageConfirmDeleteAction::class),
                fn(): bool => $this->reachesTheFormToken(
                    fn(RequestParserInterface $requestParser): ?ResponseInterface => $this->build(MessageDeleteAction::class, ['requestParser' => $requestParser])
                        ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
                )
            ),
            'social.stats@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->opensThePage(StatsShowAction::class),
                $this->rendersTheGraphs(...)
            ),
        ];
    }

    /**
     * The empty item id is a 404 for an account past the checks, where a refused one gets a 401 or a 403
     */
    private function callJellyfin(JellyfinMethodInterface $method): bool
    {
        return $method->handle($this->createStub(ServerRequestInterface::class), $this->viewer)->status === 404;
    }

    /**
     * A message to the account signed in is only changed past the check, and the page follows
     *
     * @param class-string<MessageConfirmDeleteAction|SetIsReadAction> $action
     */
    private function changeOwnMessage(string $action): bool
    {
        $message = $this->createStub(PrivateMessageInterface::class);
        $message->method('getRecipientUserId')->willReturn($this->gatekeeper()->getUserId());

        $repository = $this->createStub(PrivateMessageRepositoryInterface::class);
        $repository->method('findById')->willReturn($message);

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['msgs' => '1', 'read' => '1']);

        return $this->reachesTheHeader(
            fn(UiInterface $ui): ?ResponseInterface => $this->build($action, ['pmRepository' => $repository, 'ui' => $ui])->run($request, $this->gatekeeper())
        );
    }

    /**
     * The message only reaches the repository past the check; a switched off `sociable` is answered with a generic
     * error of the handler's own, which is its refusal
     *
     * @param class-string<OpenSubsonicResponseHandlerInterface|SubsonicResponseHandlerInterface> $responseHandlerInterface
     * @param Closure(PrivateMessageRepositoryInterface, OpenSubsonicResponseHandlerInterface&SubsonicResponseHandlerInterface, User): mixed $run
     */
    private function chatThroughSubsonic(string $responseHandlerInterface, Closure $run): bool
    {
        $sent       = false;
        $repository = $this->createStub(PrivateMessageRepositoryInterface::class);
        $repository->method('create')->willReturnCallback(static function () use (&$sent): int {
            $sent = true;

            return 1;
        });

        return $this->callSubsonic(
            fn(OpenSubsonicResponseHandlerInterface|SubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => $run($repository, $responseHandler, $viewer),
            ['message' => 'hello'],
            [Subsonic_Api::SSERROR_GENERIC],
            responseHandlerInterface: $responseHandlerInterface
        ) && $sent;
    }

    /**
     * A repository holding one comment, posted by the item owner of the current role
     */
    private function createShoutRepository(): ShoutRepositoryInterface
    {
        $shout = $this->createStub(Shoutbox::class);
        $shout->method('getUserId')->willReturn($this->ownerId());

        $shoutRepository = $this->createStub(ShoutRepositoryInterface::class);
        $shoutRepository->method('findById')->willReturn($shout);

        return $shoutRepository;
    }

    /**
     * A repository holding the song the probes rate and flag
     */
    private function createSongRepository(): SongRepositoryInterface
    {
        $songRepository = $this->createStub(SongRepositoryInterface::class);
        $songRepository->method('getRow')->willReturn(['id' => 1, 'file' => 'song.mp3']);

        return $songRepository;
    }

    /**
     * Past the rule, the comment to edit is looked up, and the stubbed repository has none
     */
    private function editShout(): bool
    {
        try {
            new EditShoutAction($this->createStub(UiInterface::class), $this->createStub(ShoutRepositoryInterface::class), $this->config)
                ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper());
        } catch (AccessDeniedException) {
            return false;
        } catch (ObjectNotFoundException) {
            return true;
        }

        return true;
    }

    /**
     * An existing song is only flagged past the check
     */
    /**
     * @param array<string, string> $input
     */
    private function flagThroughApi(MethodInterface $method, array $input): bool
    {
        $flagged    = false;
        $repository = $this->createStub(UserflagRepositoryInterface::class);
        $repository->method('setFlag')->willReturnCallback(static function () use (&$flagged): void {
            $flagged = true;
        });
        $this->provide([UserflagRepositoryInterface::class => $repository]);
        $this->provide([SongRepositoryInterface::class => $this->createSongRepository()]);

        try {
            return $this->callPrintingApi($method, $input) && $flagged;
        } finally {
            // the flag is cached for the request, where it would make the next case a change of nothing
            database_object::remove_from_cache('userflag_song_user' . self::VIEWER);
        }
    }

    /**
     * An existing account is only followed past the check
     *
     * @param Closure(UserFollowTogglerInterface): MethodInterface $method
     */
    private function followThroughApi(Closure $method): bool
    {
        $leader     = new User();
        $leader->id = self::SOMEONE_ELSE;

        $userRepository = $this->createStub(UserRepositoryInterface::class);
        $userRepository->method('findByUsername')->willReturn($leader);
        $this->provide([UserRepositoryInterface::class => $userRepository]);

        $followed = false;
        $toggler  = $this->createStub(UserFollowTogglerInterface::class);
        $toggler->method('toggle')->willReturnCallback(static function () use (&$followed): void {
            $followed = true;
        });

        return $this->callPrintingApi($method($toggler), ['username' => 'leader']) && $followed;
    }

    /**
     * Whether the page listing the comments of a song offers to post one
     */
    private function offersToShout(): bool
    {
        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('getFromRequest')->willReturnCallback(
            static fn(string $name): string => match ($name) {
                'type' => 'song',
                'id' => '1',
                default => '',
            }
        );

        $song = $this->createStub(Song::class);
        $song->method('getId')->willReturn(1);

        $loader = $this->createStub(ShoutObjectLoaderInterface::class);
        $loader->method('loadByObjectType')->willReturn($song);

        return $this->offersIt(
            fn(GuiGatekeeperInterface $gatekeeper): ?ResponseInterface => $this->build(ShowAddShoutAction::class, ['requestParser' => $requestParser, 'shoutObjectLoader' => $loader])
                ->run($this->createStub(ServerRequestInterface::class), $gatekeeper)
        );
    }

    /**
     * An existing song is only rated past the check
     *
     * @param array<string, string> $input
     */
    private function rateThroughApi(MethodInterface $method, array $input): bool
    {
        $rated      = false;
        $repository = $this->createStub(RatingRepositoryInterface::class);
        $repository->method('setRating')->willReturnCallback(static function () use (&$rated): void {
            $rated = true;
        });
        $this->provide([RatingRepositoryInterface::class => $repository]);
        $this->provide([SongRepositoryInterface::class => $this->createSongRepository()]);

        try {
            return $this->callPrintingApi($method, $input) && $rated;
        } finally {
            // the rating is cached for the request, where it would make the next case a change of nothing
            database_object::remove_from_cache('rating_song_user' . self::VIEWER);
        }
    }

    /**
     * An allowed account goes on to load the song, which the stubbed factory hands out as new
     *
     * @param Closure(ModelFactoryInterface, UserRepositoryInterface): MethodInterface $method
     */
    private function recordPlayOfSomeoneElse(Closure $method): bool
    {
        $someoneElse     = new User();
        $someoneElse->id = self::SOMEONE_ELSE;

        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method('createUser')->willReturn($someoneElse);

        return $this->callApi($method($modelFactory, $this->validUsers()), ['id' => '1', 'user' => (string) self::SOMEONE_ELSE]);
    }

    /**
     * API 4 loads the account and the song with `new`; the song is only loaded past the check, and the probe stops
     * there, before the play is written
     */
    private function recordPlayOfSomeoneElseThroughApi4(): bool
    {
        if (!$this->viewer instanceof User) {
            return false;
        }

        $loaded         = false;
        $songRepository = $this->createStub(SongRepositoryInterface::class);
        $songRepository->method('getRow')->willReturnCallback(static function () use (&$loaded): array {
            $loaded = true;

            throw new LogicException('stopped once the song is loaded');
        });
        $this->provide([SongRepositoryInterface::class => $songRepository]);

        // a song an earlier probe loaded would be read from the cache instead
        database_object::remove_from_cache('song', 1);
        database_object::add_to_cache('user', self::SOMEONE_ELSE, [
            'id' => self::SOMEONE_ELSE,
            'username' => 'someone',
            'fullname' => 'Someone',
            'fullname_public' => 1,
            'email' => null,
            'website' => null,
            'access' => 25,
            'disabled' => 0,
            'catalog_filter_group' => 0,
            'apikey' => null,
            'rsstoken' => null,
            'streamtoken' => null,
            'subsonic_secret' => null,
            'last_seen' => null,
            'create_date' => null,
            'validation' => null,
            'state' => null,
            'city' => null,
        ]);
        try {
            $this->printed(fn(): bool => $this->callApi(
                new RecordPlay4Method($this->validUsers()),
                ['id' => '1', 'user' => (string) self::SOMEONE_ELSE, 'api_format' => 'json']
            ));
        } catch (LogicException) {
            // the song was loaded
        } finally {
            database_object::remove_from_cache('user', self::SOMEONE_ELSE);
        }

        return $loaded;
    }

    /**
     * Whether the statistical graphs, switched on, are drawn for the whole server, stopped at the check
     */
    private function rendersTheGraphs(): bool
    {
        $this->configure('statistical_graphs', '1');

        // renderGraph() is called alone: the actions around it define constants a second run cannot
        return $this->offersIt(
            fn(GuiGatekeeperInterface $gatekeeper): mixed => new ReflectionMethod(AbstractGraphRendererAction::class, 'renderGraph')
                ->invoke($this->build(GraphAction::class), $gatekeeper)
        );
    }

    /**
     * Whether the comment of a song shows the link to post another
     */
    private function rendersThePostLink(): bool
    {
        $shout = $this->createStub(Shoutbox::class);
        $shout->method('getObjectId')->willReturn(1);
        $shout->method('getObjectType')->willReturn(LibraryItemEnum::SONG);
        $shout->method('getDate')->willReturn(new DateTime());

        $loader = $this->createStub(ShoutObjectLoaderInterface::class);
        $loader->method('loadByShout')->willReturn($this->createStub(Song::class));

        return str_contains(
            new ShoutRenderer($this->privilegeChecker, $this->config, $loader)->render($shout),
            'action=show_add_shout'
        );
    }

    /**
     * Opens the edit form of a comment on a song
     */
    private function showTheShoutEdit(): bool
    {
        $shout = $this->createStub(Shoutbox::class);
        $shout->method('getUser')->willReturn(new User());

        $repository = $this->createStub(ShoutRepositoryInterface::class);
        $repository->method('findById')->willReturn($shout);

        $loader = $this->createStub(ShoutObjectLoaderInterface::class);
        $loader->method('loadByShout')->willReturn($this->createStub(Song::class));

        return $this->opensThePage(ShowEditAction::class, ['shoutRepository' => $repository, 'shoutObjectLoader' => $loader]);
    }

    /**
     * The repository of the accounts, the viewer and someone else among the valid ones
     */
    private function validUsers(): UserRepositoryInterface
    {
        $userRepository = $this->createStub(UserRepositoryInterface::class);
        $userRepository->method('getValid')->willReturn([self::SOMEONE_ELSE, self::VIEWER]);

        return $userRepository;
    }
}
