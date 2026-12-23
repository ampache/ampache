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

namespace Ampache\Module\Application\Image;

use Ampache\Config\ConfigContainerInterface;
use Ampache\MockeryTestCase;
use Ampache\Module\Art\Generated\GeneratedArtServiceInterface;
use Ampache\Module\Authentication\AuthenticationManagerInterface;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Util\Horde_Browser;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Playlist;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;

class ShowActionTest extends MockeryTestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function typeProvider(): array
    {
        return [
            'capital playlist' => ['Playlist', 'playlist'],
            'smartlist' => ['smartlist', 'search'],
            'capital smartlist' => ['SmartList', 'search'],
        ];
    }

    // the private list check and the art lookup both read this type, so a second spelling skipped the check
    #[DataProvider('typeProvider')]
    public function testGetFileNameNamesTheTypeOneWay(string $asked, string $expected): void
    {
        $request           = $this->mock(ServerRequestInterface::class);
        $libraryItemLoader = $this->mock(LibraryItemLoaderInterface::class);

        $request->allows('getQueryParams')->andReturn(['object_type' => $asked, 'object_id' => '42']);
        $libraryItemLoader->allows('load')->andReturnNull();

        $subject = new ShowAction(
            $this->mock(RequestParserInterface::class),
            $this->mock(AuthenticationManagerInterface::class),
            $this->mock(ConfigContainerInterface::class),
            $this->mock(Horde_Browser::class),
            $this->mock(ResponseFactoryInterface::class),
            $this->mock(StreamFactoryInterface::class),
            $libraryItemLoader,
            $this->mock(LoggerInterface::class),
            $this->mock(GeneratedArtServiceInterface::class),
            $this->mock(ModelFactoryInterface::class),
        );

        $fileName = Closure::bind(
            fn(): ?array => $this->getFileName($request),
            $subject,
            ShowAction::class
        )();

        $this->assertSame(['', 42, $expected], $fileName);
    }

    // public images answer anyone, but never with another user's private list
    public function testRunRefusesAPrivateListToAnAnonymousCallerWithPublicImages(): void
    {
        $configContainer       = $this->mock(ConfigContainerInterface::class);
        $requestParser         = $this->mock(RequestParserInterface::class);
        $authenticationManager = $this->mock(AuthenticationManagerInterface::class);
        $responseFactory       = $this->mock(ResponseFactoryInterface::class);
        $response              = $this->mock(ResponseInterface::class);
        $refused               = $this->mock(ResponseInterface::class);
        $request               = $this->mock(ServerRequestInterface::class);
        $libraryItemLoader     = $this->mock(LibraryItemLoaderInterface::class);
        $modelFactory          = $this->mock(ModelFactoryInterface::class);
        $playlist              = $this->mock(Playlist::class);

        $configContainer->allows('isFeatureEnabled')->andReturnTrue();
        $configContainer->allows('get')->andReturnNull();
        $requestParser->allows('getFromRequest')->andReturn('');
        $authenticationManager->allows('tokenLogin')->andReturn([]);
        $responseFactory->allows('createResponse')->andReturn($response);
        $request->allows('getQueryParams')->andReturn(['object_type' => 'playlist', 'object_id' => '42']);
        $libraryItemLoader->allows('load')->andReturnNull();
        $modelFactory->expects('createPlaylist')->with(42)->andReturn($playlist);
        $playlist->allows('isNew')->andReturnFalse();
        $playlist->allows('isPrivate')->andReturnTrue();
        $response->expects('withStatus')->with(403, 'Access denied')->andReturn($refused);

        $subject = new ShowAction(
            $requestParser,
            $authenticationManager,
            $configContainer,
            $this->mock(Horde_Browser::class),
            $responseFactory,
            $this->mock(StreamFactoryInterface::class),
            $libraryItemLoader,
            $this->mock(LoggerInterface::class),
            $this->mock(GeneratedArtServiceInterface::class),
            $modelFactory,
        );

        $this->assertSame($refused, $subject->run($request, $this->mock(GuiGatekeeperInterface::class)));
    }
}
