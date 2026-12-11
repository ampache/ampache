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
use Ampache\Gui\Edit\EditFormContext;
use Ampache\Gui\Edit\EditFormRendererInterface;
use Ampache\Gui\Edit\EditFormRendererLocatorInterface;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Metadata\MetadataManagerInterface;
use Ampache\Module\Util\ZipHandlerInterface;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\ShareRepositoryInterface;
use Ampache\Repository\UserRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Log\NullLogger;

class ShowEditObjectActionTest extends TestCase
{
    private ConfigContainerInterface&MockObject $configContainer;
    private EditFormRendererLocatorInterface&MockObject $locator;
    private Song&MockObject $song;
    private StreamFactoryInterface&MockObject $streamFactory;
    private ShowEditObjectAction $subject;

    public function testADialogIsNotRenderedForTheOwnerOfAnUploadWhenUploadAllowEditIsOff(): void
    {
        $this->configContainer->method('isFeatureEnabled')->willReturn(false);
        $this->locator->expects(self::never())->method('find');

        self::assertNull($this->subject->run($this->createRequest('song_row'), $this->createGatekeeper(AccessLevelEnum::USER)));
    }

    public function testADialogIsNotRenderedInDemoMode(): void
    {
        $this->configContainer->method('isFeatureEnabled')
            ->willReturnCallback(static fn(string $key): bool => $key === ConfigurationKeyEnum::DEMO_MODE);
        $this->locator->expects(self::never())->method('find');

        self::assertNull($this->subject->run($this->createRequest('song_row'), $this->createGatekeeper(AccessLevelEnum::ADMIN)));
    }

    public function testATypeWithNoRendererAnswersWithAnEmptyDialog(): void
    {
        $this->configContainer->method('isFeatureEnabled')->willReturn(false);
        $this->locator->method('find')->willReturn(null);

        $this->streamFactory->expects(self::once())
            ->method('createStream')
            ->with('')
            ->willReturn($this->createStub(StreamInterface::class));

        self::assertInstanceOf(
            ResponseInterface::class,
            $this->subject->run($this->createRequest('song_row'), $this->createGatekeeper(AccessLevelEnum::ADMIN))
        );
    }

    public function testTheOwnerOfAnUploadGetsItsFormWithTheUsersAndTheRowType(): void
    {
        $this->configContainer->method('isFeatureEnabled')
            ->willReturnCallback(static fn(string $key): bool => $key === ConfigurationKeyEnum::UPLOAD_ALLOW_EDIT);

        $renderer = $this->createMock(EditFormRendererInterface::class);
        // the renderer is found by the suffixed type, which also names the row the dialog refreshes afterwards
        $this->locator->expects(self::once())
            ->method('find')
            ->with('song_row')
            ->willReturn($renderer);

        $renderer->expects(self::once())
            ->method('renderForm')
            ->with(self::callback(fn(EditFormContext $context): bool => $context->item === $this->song
                && $context->objectType === 'song_row'
                && $context->users[5] === 'someone'
                && array_key_exists(-1, $context->users)))
            ->willReturn('<form>');

        $this->streamFactory->expects(self::once())
            ->method('createStream')
            ->with('<form>')
            ->willReturn($this->createStub(StreamInterface::class));

        $this->subject->run($this->createRequest('song_row'), $this->createGatekeeper(AccessLevelEnum::USER, true));
    }

    protected function setUp(): void
    {
        $this->configContainer = $this->createMock(ConfigContainerInterface::class);
        $this->locator         = $this->createMock(EditFormRendererLocatorInterface::class);
        $this->streamFactory   = $this->createMock(StreamFactoryInterface::class);

        $this->song = $this->createMock(Song::class);
        $this->song->method('get_user_owner')->willReturn(42);

        $loader = $this->createStub(LibraryItemLoaderInterface::class);
        $loader->method('load')->willReturn($this->song);

        $response = $this->createStub(ResponseInterface::class);
        $response->method('withBody')->willReturnSelf();
        $responseFactory = $this->createStub(ResponseFactoryInterface::class);
        $responseFactory->method('createResponse')->willReturn($response);

        $userRepository = $this->createStub(UserRepositoryInterface::class);
        $userRepository->method('getValidArray')->willReturn([5 => 'someone']);

        $this->subject = new ShowEditObjectAction(
            $responseFactory,
            $this->streamFactory,
            $this->configContainer,
            $loader,
            new NullLogger(),
            $this->createStub(ShareRepositoryInterface::class),
            $this->createStub(BrowseFactoryInterface::class),
            $userRepository,
            $this->createStub(MetadataManagerInterface::class),
            $this->createStub(ZipHandlerInterface::class),
            $this->locator
        );
    }

    private function createGatekeeper(AccessLevelEnum $role, bool $uploadAllowEdit = false): GuiGatekeeperInterface
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(42);

        $gatekeeper = $this->createStub(GuiGatekeeperInterface::class);
        $gatekeeper->method('getUser')->willReturn($user);
        $gatekeeper->method('mayAccess')->willReturnCallback(
            static fn(AccessTypeEnum $type, AccessLevelEnum $level): bool => $role->value >= $level->value
        );
        // a content manager edits any upload, its owner only while upload_allow_edit is on
        $gatekeeper->method('mayEditUpload')->willReturnCallback(
            static fn(?int $ownerId): bool => $role->value >= AccessLevelEnum::CONTENT_MANAGER->value || ($ownerId === 42 && $uploadAllowEdit)
        );

        return $gatekeeper;
    }

    private function createRequest(string $type): ServerRequestInterface
    {
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['action' => 'show_edit_object', 'type' => $type, 'id' => '666']);
        $request->method('getParsedBody')->willReturn([]);

        return $request;
    }
}
