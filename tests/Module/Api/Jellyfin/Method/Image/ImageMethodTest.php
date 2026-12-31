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

namespace Ampache\Module\Api\Jellyfin\Method\Image;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\MockeryTestCase;
use Ampache\Module\Api\Jellyfin\JellyfinId;
use Ampache\Module\Database\Query\Smartlist;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\User;
use Override;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;

class ImageMethodTest extends MockeryTestCase
{
    public function testHandleRefusesAPrivateSmartlistToACallerWithoutAUser(): void
    {
        $modelFactory = $this->mock(ModelFactoryInterface::class);
        $request      = $this->mock(ServerRequestInterface::class);
        $smartlist    = $this->mock(Smartlist::class);

        $request->allows('getAttribute')->with('itemId')->andReturn(JellyfinId::encode('search', 7));
        $modelFactory->expects('createSmartlist')->with(7, null)->andReturn($smartlist);
        $smartlist->allows('isNew')->andReturnFalse();
        $smartlist->expects('isPrivate')->andReturnTrue();

        $result = new ImageMethod($modelFactory)->handle($request, null);

        $this->assertSame(0, $result->status);
    }

    public function testHandleRefusesTheArtOfAnotherUsersPrivatePlaylist(): void
    {
        $modelFactory = $this->mock(ModelFactoryInterface::class);
        $request      = $this->mock(ServerRequestInterface::class);
        $user         = $this->mock(User::class);
        $playlist     = $this->mock(Playlist::class);

        $request->allows('getAttribute')->with('itemId')->andReturn(JellyfinId::encode('playlist', 42));
        $modelFactory->expects('createPlaylist')->with(42)->andReturn($playlist);
        $playlist->allows('isNew')->andReturnFalse();
        $playlist->expects('isVisible')->with($user)->andReturnFalse();

        $result = new ImageMethod($modelFactory)->handle($request, $user);

        $this->assertSame(0, $result->status);
    }

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $config = $this->mock(ConfigContainerInterface::class);
        $dic    = $this->mock(ContainerInterface::class);

        // images are public, so a caller without a user gets as far as the item check
        $dic->allows('get')->with(ConfigContainerInterface::class)->andReturn($config);
        $config->allows('isFeatureEnabled')->with(ConfigurationKeyEnum::PUBLIC_IMAGES)->andReturnTrue();
        $GLOBALS['dic'] = $dic;
    }
}
