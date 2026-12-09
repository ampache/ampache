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
use Ampache\Repository\ShoutRepositoryInterface;
use Ampache\Repository\UserRepositoryInterface;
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

        // a type that cannot be rated, or an empty name to follow, is only told to an account past the check
        return [
            'social.rate@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->callApi(new Rate8Method($this->config), ['filter' => '1', 'type' => 'bogus', 'rating' => '1']),
                fn(): bool => $this->callApi(new Rate5Method($this->config, $factory), [])
            ),
            'social.rate@jellyfin' => fn(): bool => $this->callJellyfin(new RatingMethod(new JellyfinItemMapper())),
            'social.flag@api' => fn(): bool => $this->callApi(new Flag8Method($this->config), ['filter' => '1', 'type' => 'bogus', 'flag' => '1']),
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
                fn(): bool => $this->callApi(new ToggleFollow8Method($this->config, $this->createStub(UserFollowTogglerInterface::class)), ['username' => '']),
                fn(): bool => $this->callApi(new ToggleFollow5Method($this->config, $factory, $this->createStub(UserFollowTogglerInterface::class)), [])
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

    private function chatThroughSubsonic(): bool
    {
        $sent       = false;
        $repository = $this->createStub(PrivateMessageRepositoryInterface::class);
        $repository->method('create')->willReturnCallback(static function () use (&$sent): int {
            $sent = true;

            return 1;
        });

        $this->callSubsonic(fn(SubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => new ChatHandler(
            $repository,
            $responseHandler,
            $this->createStub(Subsonic_Json_Data::class),
            $this->createStub(Subsonic_Xml_Data::class)
        )->addchatmessage([], $viewer));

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
