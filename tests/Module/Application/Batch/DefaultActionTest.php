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

namespace Ampache\Module\Application\Batch;

use Ampache\MockeryTestCase;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Authorization\AccessFunctionEnum;
use Ampache\Module\Authorization\Check\FunctionCheckerInterface;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\Query\Browse;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Pow\PowServiceInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\ZipHandlerInterface;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\UserRepositoryInterface;
use Mockery\MockInterface;
use Override;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

class DefaultActionTest extends MockeryTestCase
{
    private MockInterface|BrowseFactoryInterface $browseFactory;
    private MockInterface|FunctionCheckerInterface $functionChecker;
    private MockInterface|LibraryItemLoaderInterface $libraryItemLoader;
    private MockInterface|LoggerInterface $logger;
    private MockInterface|PowServiceInterface $powService;
    private MockInterface|RequestParserInterface $requestParser;
    private MockInterface|ResponseFactoryInterface $responseFactory;
    private DefaultAction $subject;
    private MockInterface|UserRepositoryInterface $userRepository;
    private MockInterface|ZipHandlerInterface $zipHandler;

    // an artist search sends no ids: its browse unrolls it, and nothing is loaded before stream control
    public function testABrowseIsUnrolledByItsOwnMedias(): void
    {
        $request    = $this->mock(ServerRequestInterface::class);
        $gatekeeper = $this->mock(GuiGatekeeperInterface::class);
        $browse     = $this->mock(Browse::class);

        $gatekeeper->shouldReceive('getUserId')
            ->once()
            ->andReturn(5);

        $this->userRepository->shouldReceive('findById')
            ->with(5)
            ->once()
            ->andReturnNull();

        $this->functionChecker->shouldReceive('check')
            ->with(AccessFunctionEnum::FUNCTION_BATCH_DOWNLOAD, null)
            ->once()
            ->andReturnTrue();

        $this->requestParser->shouldReceive('getFromRequest')
            ->with('action')
            ->once()
            ->andReturn('browse');
        $this->requestParser->shouldReceive('getFromRequest')
            ->with('id')
            ->once()
            ->andReturn('');
        $this->requestParser->shouldReceive('getFromRequest')
            ->with('browse_id')
            ->once()
            ->andReturn('9');

        $this->zipHandler->shouldReceive('isZipable')
            ->with('artist')
            ->once()
            ->andReturnTrue();

        $this->powService->shouldReceive('isRequired')
            ->andReturnFalse();

        $this->logger->shouldReceive('debug', 'notice');

        $this->browseFactory->shouldReceive('create')
            ->with(9)
            ->once()
            ->andReturn($browse);

        $browse->shouldReceive('get_type')
            ->withNoArgs()
            ->once()
            ->andReturn('artist');
        $browse->shouldReceive('get_medias')
            ->withNoArgs()
            ->once()
            ->andReturn([['object_type' => LibraryItemEnum::SONG, 'object_id' => 12]]);

        $this->libraryItemLoader->shouldNotReceive('load');

        // stream control has no user to check plugins for, which ends the run before any file is read
        $this->expectException(AccessDeniedException::class);

        $this->subject->run($request, $gatekeeper);
    }

    // allow_zip_types judges what the browse holds, whatever type the link claims
    public function testABrowseOfATypeThatMayNotBeZippedIsRefused(): void
    {
        $browse = $this->browseOfType('artist');

        $this->zipHandler->shouldReceive('isZipable')
            ->with('artist')
            ->once()
            ->andReturnFalse();

        $this->logger->shouldReceive('notice')->once();
        $browse->shouldNotReceive('get_medias');

        $this->expectException(AccessDeniedException::class);

        $this->subject->run($this->mock(ServerRequestInterface::class), $this->batchGatekeeper());
    }

    // a smartlist's page browses its rows as playlist_media, and a smartlist only holds songs
    public function testASmartlistBrowseIsJudgedAsSongs(): void
    {
        $this->browseOfType('playlist_media');

        $this->zipHandler->shouldReceive('isZipable')
            ->with('song')
            ->once()
            ->andReturnFalse();

        $this->logger->shouldReceive('notice');

        $this->expectException(AccessDeniedException::class);

        $this->subject->run($this->mock(ServerRequestInterface::class), $this->batchGatekeeper());
    }

    /**
     * A stream session (ssid) only proves playback of one item, not batch-download entitlement or
     * catalog membership; both the id-loading loop and getMediaFiles() must ask the caller's catalog
     * filter for every object before it can end up in the zip
     */
    public function testRunAsksTheCatalogFilterForEveryLoadedObject(): void
    {
        $source     = (string) file_get_contents(__DIR__ . '/../../../../src/Module/Application/Batch/DefaultAction.php');
        $zipHandler = (string) file_get_contents(__DIR__ . '/../../../../src/Module/Util/ZipHandler.php');

        self::assertSame(
            [1, 1],
            [substr_count($source, 'Catalog::has_access('), substr_count($zipHandler, 'Catalog::has_access(')],
            'catalog access must be checked both where objects are loaded by id and in getMediaFiles()'
        );
    }

    /**
     * Every id fans out to a full item load plus its own medias, so an unbounded request-supplied
     * list is a resource-exhaustion vector; it must be refused before any of that work starts
     */
    public function testRunRefusesAnIdListOverTheLimit(): void
    {
        $request    = $this->mock(ServerRequestInterface::class);
        $gatekeeper = $this->mock(GuiGatekeeperInterface::class);

        $gatekeeper->shouldReceive('getUserId')
            ->once()
            ->andReturn(5);

        $this->userRepository->shouldReceive('findById')
            ->with(5)
            ->once()
            ->andReturnNull();

        $this->functionChecker->shouldReceive('check')
            ->with(AccessFunctionEnum::FUNCTION_BATCH_DOWNLOAD, null)
            ->once()
            ->andReturnTrue();

        $this->requestParser->shouldReceive('getFromRequest')
            ->with('action')
            ->once()
            ->andReturn('song');

        $this->zipHandler->shouldReceive('isZipable')
            ->with('song')
            ->once()
            ->andReturnTrue();

        $this->requestParser->shouldReceive('getFromRequest')
            ->with('id')
            ->once()
            ->andReturn(implode(',', range(1, 501)));

        $this->libraryItemLoader->shouldNotReceive('load');

        $this->expectException(AccessDeniedException::class);

        $this->subject->run($request, $gatekeeper);
    }

    #[Override]
    protected function setUp(): void
    {
        $this->requestParser     = $this->mock(RequestParserInterface::class);
        $this->browseFactory     = $this->mock(BrowseFactoryInterface::class);
        $this->logger            = $this->mock(LoggerInterface::class);
        $this->zipHandler        = $this->mock(ZipHandlerInterface::class);
        $this->functionChecker   = $this->mock(FunctionCheckerInterface::class);
        $this->responseFactory   = $this->mock(ResponseFactoryInterface::class);
        $this->libraryItemLoader = $this->mock(LibraryItemLoaderInterface::class);
        $this->powService        = $this->mock(PowServiceInterface::class);
        $this->userRepository    = $this->mock(UserRepositoryInterface::class);

        $this->logger->shouldReceive('warning');

        $this->subject = new DefaultAction(
            $this->requestParser,
            $this->browseFactory,
            $this->logger,
            $this->zipHandler,
            $this->functionChecker,
            $this->responseFactory,
            $this->libraryItemLoader,
            $this->powService,
            $this->userRepository,
        );
    }

    private function batchGatekeeper(): GuiGatekeeperInterface
    {
        $gatekeeper = $this->mock(GuiGatekeeperInterface::class);
        $gatekeeper->shouldReceive('getUserId')
            ->once()
            ->andReturn(5);

        $this->userRepository->shouldReceive('findById')
            ->with(5)
            ->once()
            ->andReturnNull();

        $this->functionChecker->shouldReceive('check')
            ->with(AccessFunctionEnum::FUNCTION_BATCH_DOWNLOAD, null)
            ->once()
            ->andReturnTrue();

        return $gatekeeper;
    }

    private function browseOfType(string $type): Browse|MockInterface
    {
        $browse = $this->mock(Browse::class);
        $browse->shouldReceive('get_type')
            ->withNoArgs()
            ->once()
            ->andReturn($type);

        $this->requestParser->shouldReceive('getFromRequest')
            ->with('action')
            ->once()
            ->andReturn('browse');
        $this->requestParser->shouldReceive('getFromRequest')
            ->with('browse_id')
            ->once()
            ->andReturn('9');

        $this->browseFactory->shouldReceive('create')
            ->with(9)
            ->once()
            ->andReturn($browse);

        return $browse;
    }
}
