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
use Ampache\Module\Api\Method\Api5\Rate5Method;
use Ampache\Module\Api\Method\Api5\ToggleFollow5Method;
use Ampache\Module\Api\Method\Api8\Flag8Method;
use Ampache\Module\Api\Method\Api8\Rate8Method;
use Ampache\Module\Api\Method\Api8\RecordPlay8Method;
use Ampache\Module\Api\Method\Api8\ToggleFollow8Method;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\Subsonic\Handler\ChatHandler;
use Ampache\Module\Api\Subsonic\SubsonicResponseHandlerInterface;
use Ampache\Module\Api\Subsonic_Json_Data;
use Ampache\Module\Api\Subsonic_Xml_Data;
use Ampache\Module\Application\Admin\Shout\DeleteAction;
use Ampache\Module\Application\Admin\Shout\EditShoutAction;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Application\Exception\ObjectNotFoundException;
use Ampache\Module\Application\PrivateMessage\AddMessageAction;
use Ampache\Module\Application\PrivateMessage\ShowAction as MessageShowAction;
use Ampache\Module\Application\Shout\AddShoutAction;
use Ampache\Module\Application\Stats\ShowAction as StatsShowAction;
use Ampache\Module\Application\Stats\ShowUserAction;
use Ampache\Module\Database\database_object;
use Ampache\Module\Shout\ShoutCreatorInterface;
use Ampache\Module\Shout\ShoutObjectLoaderInterface;
use Ampache\Module\User\Following\UserFollowTogglerInterface;
use Ampache\Module\User\PrivateMessage\PrivateMessageCreatorInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\Ui;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Shoutbox;
use Ampache\Repository\Model\User;
use Ampache\Repository\PrivateMessageRepositoryInterface;
use Ampache\Repository\RatingRepositoryInterface;
use Ampache\Repository\ShoutRepositoryInterface;
use Ampache\Repository\SongRepositoryInterface;
use Ampache\Repository\UserflagRepositoryInterface;
use Ampache\Repository\UserRepositoryInterface;
use Closure;
use Nyholm\Psr7\Factory\Psr17Factory;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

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
    protected function probes(): array
    {
        $factory = new Psr17Factory();

        return [
            'social.rate@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->rateThroughApi(new Rate8Method($this->config), ['filter' => '1', 'type' => 'song', 'rating' => '3']),
                fn(): bool => $this->rateThroughApi(new Rate5Method($this->config, $factory), ['id' => '1', 'type' => 'song', 'rating' => '3'])
            ),
            'social.rate@jellyfin' => fn(): bool => $this->callJellyfin(new RatingMethod(new JellyfinItemMapper())),
            'social.flag@api' => $this->flagThroughApi(...),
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
            'social.shout_delete@web' => fn(): bool => $this->reachesTheFormToken(
                fn(RequestParserInterface $requestParser): ?ResponseInterface => new DeleteAction(
                    $this->createStub(UiInterface::class),
                    $requestParser,
                    $this->config,
                    $this->createShoutRepository()
                )->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
            ),
            'social.shout_edit@web' => $this->editShout(...),
            'social.message@web' => fn(): bool => $this->reachesTheFormToken(
                fn(RequestParserInterface $requestParser): ?ResponseInterface => new AddMessageAction(
                    $this->config,
                    $this->createStub(UiInterface::class),
                    $this->createStub(PrivateMessageCreatorInterface::class),
                    $this->createStub(ModelFactoryInterface::class),
                    $requestParser
                )->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
            ),
            'social.message@subsonic' => $this->chatThroughSubsonic(...),
            'social.follow@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->followThroughApi(fn(UserFollowTogglerInterface $toggler): MethodInterface => new ToggleFollow8Method($this->config, $toggler)),
                fn(): bool => $this->followThroughApi(fn(UserFollowTogglerInterface $toggler): MethodInterface => new ToggleFollow5Method($this->config, $factory, $toggler))
            ),
            'social.record_play@api' => $this->recordPlayOfSomeoneElse(...),
            'social.message_read@web' => fn(): bool => $this->opensThePage(MessageShowAction::class),
            'social.stats@web' => fn(): bool => $this->opensThePage(StatsShowAction::class),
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
     * The message only reaches the repository past the check; a switched off `sociable` is answered with a generic
     * error of the handler's own, so the handler is called without callSubsonic(), which would take it for no refusal
     */
    private function chatThroughSubsonic(): bool
    {
        // the Subsonic application turns away nobody signed in first
        if (!$this->viewer instanceof User) {
            return false;
        }

        $sent       = false;
        $repository = $this->createStub(PrivateMessageRepositoryInterface::class);
        $repository->method('create')->willReturnCallback(static function () use (&$sent): int {
            $sent = true;

            return 1;
        });

        $responseHandler = $this->createStub(SubsonicResponseHandlerInterface::class);
        $responseHandler->method('checkParameter')->willReturn('hello');

        new ChatHandler(
            $repository,
            $responseHandler,
            $this->createStub(Subsonic_Json_Data::class),
            $this->createStub(Subsonic_Xml_Data::class)
        )->addchatmessage(['message' => 'hello'], $this->viewer);

        return $sent;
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
    private function flagThroughApi(): bool
    {
        $flagged    = false;
        $repository = $this->createStub(UserflagRepositoryInterface::class);
        $repository->method('setFlag')->willReturnCallback(static function () use (&$flagged): void {
            $flagged = true;
        });
        $this->provide([UserflagRepositoryInterface::class => $repository]);
        $this->provide([SongRepositoryInterface::class => $this->createSongRepository()]);

        try {
            return $this->callApi(new Flag8Method($this->config), ['filter' => '1', 'type' => 'song', 'flag' => '1']) && $flagged;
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

        return $this->callApi($method($toggler), ['username' => 'leader']) && $followed;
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
            return $this->callApi($method, $input) && $rated;
        } finally {
            // the rating is cached for the request, where it would make the next case a change of nothing
            database_object::remove_from_cache('rating_song_user' . self::VIEWER);
        }
    }

    /**
     * An allowed account goes on to load the song, which the stubbed factory hands out as new
     */
    private function recordPlayOfSomeoneElse(): bool
    {
        $someoneElse     = new User();
        $someoneElse->id = self::SOMEONE_ELSE;

        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method('createUser')->willReturn($someoneElse);

        $userRepository = $this->createStub(UserRepositoryInterface::class);
        $userRepository->method('getValid')->willReturn([self::SOMEONE_ELSE, self::VIEWER]);

        return $this->callApi(
            new RecordPlay8Method($modelFactory, $this->privilegeChecker, $userRepository),
            ['id' => '1', 'user' => (string) self::SOMEONE_ELSE]
        );
    }
}
