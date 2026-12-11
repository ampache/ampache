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
use Ampache\Gui\GuiFactoryInterface;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\Query\Browse;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Util\AjaxUriRetrieverInterface;
use Ampache\Module\Util\ZipHandlerInterface;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\ShareRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Log\NullLogger;

/**
 * The row an edit dialog reloads after a save sits behind the same gate as the save itself.
 */
class RefreshUpdatedActionTest extends TestCase
{
    private GuiFactoryInterface&MockObject $guiFactory;
    private StreamFactoryInterface&MockObject $streamFactory;
    private RefreshUpdatedAction $subject;

    public function testARowIsNotRenderedForAUserWhoMayNotEditTheItem(): void
    {
        $this->guiFactory->expects(self::never())->method('createSongRowView');
        $this->streamFactory->expects(self::never())->method('createStream');

        self::assertNull($this->subject->run($this->createRequest('song_row'), $this->createGatekeeper(AccessLevelEnum::USER)));
    }

    public function testATypeWithNoRowOfItsOwnAnswersWithAnEmptyBody(): void
    {
        $this->guiFactory->expects(self::never())->method('createSongRowView');
        $this->streamFactory->expects(self::once())
            ->method('createStream')
            ->with('')
            ->willReturn($this->createStub(StreamInterface::class));

        // the bare type loads the song, but only the suffixed one names a row template
        self::assertInstanceOf(
            ResponseInterface::class,
            $this->subject->run($this->createRequest('song'), $this->createGatekeeper(AccessLevelEnum::CONTENT_MANAGER))
        );
    }

    protected function setUp(): void
    {
        $this->guiFactory    = $this->createMock(GuiFactoryInterface::class);
        $this->streamFactory = $this->createMock(StreamFactoryInterface::class);

        $song = $this->createStub(Song::class);
        $song->method('get_user_owner')->willReturn(7);

        $loader = $this->createStub(LibraryItemLoaderInterface::class);
        $loader->method('load')->willReturn($song);

        $response = $this->createStub(ResponseInterface::class);
        $response->method('withBody')->willReturnSelf();
        $responseFactory = $this->createStub(ResponseFactoryInterface::class);
        $responseFactory->method('createResponse')->willReturn($response);

        $this->subject = new RefreshUpdatedAction(
            $responseFactory,
            $this->streamFactory,
            $this->createStub(ConfigContainerInterface::class),
            $loader,
            new NullLogger(),
            $this->createStub(ShareRepositoryInterface::class),
            $this->createStub(BrowseFactoryInterface::class),
            $this->guiFactory,
            $this->createStub(Browse::class),
            $this->createStub(AjaxUriRetrieverInterface::class),
            $this->createStub(ZipHandlerInterface::class)
        );
    }

    private function createGatekeeper(AccessLevelEnum $role): GuiGatekeeperInterface
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(42);

        $gatekeeper = $this->createStub(GuiGatekeeperInterface::class);
        $gatekeeper->method('getUser')->willReturn($user);
        $gatekeeper->method('mayAccess')->willReturnCallback(
            static fn(AccessTypeEnum $type, AccessLevelEnum $level): bool => $role->value >= $level->value
        );

        return $gatekeeper;
    }

    private function createRequest(string $type): ServerRequestInterface
    {
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['action' => 'refresh_updated', 'type' => $type, 'id' => '666']);
        $request->method('getParsedBody')->willReturn([]);

        return $request;
    }
}
