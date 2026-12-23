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

namespace Ampache\Gui\Stats;

use Ampache\Config\AmpConfig;
use Ampache\MockeryTestCase;
use Ampache\Module\Util\AjaxUriRetrieverInterface;
use Ampache\Repository\Model\User;
use DI\Container;
use Override;
use Psr\Log\LoggerInterface;

class RecentlyPlayedViewTest extends MockeryTestCase
{
    private mixed $previousDic  = null;
    private ?User $previousUser = null;

    // on another user's page, their token in the link would let the viewer read feeds as them
    public function testTheRssLinkCarriesTheViewersOwnToken(): void
    {
        $viewer = $this->mock(User::class);
        $viewer->shouldReceive('getRssToken')->andReturn('viewer-token');
        $GLOBALS['user'] = $viewer;
        AmpConfig::set('use_rss', true, true);
        AmpConfig::set('use_auth', true, true);

        $title = new RecentlyPlayedView(RecentlyPlayedMode::SONGS, [], 7, true, '/web')->getBoxTitle();

        $this->assertStringContainsString('viewer-token', $title);
    }

    #[Override]
    protected function setUp(): void
    {
        $this->previousUser = $GLOBALS['user'] ?? null;
        $this->previousDic  = $GLOBALS['dic'] ?? null;

        // the title's refresh button asks the container for the ajax url, and its icon may log
        $uri = $this->mock(AjaxUriRetrieverInterface::class);
        $uri->shouldReceive('getAjaxUri')->andReturn('/server/ajax.server.php');
        $dic = $this->mock(Container::class);
        $dic->shouldReceive('get')->with(AjaxUriRetrieverInterface::class)->andReturn($uri);
        $dic->shouldReceive('get')->with(LoggerInterface::class)->andReturn($this->mock(LoggerInterface::class)->shouldIgnoreMissing());
        $GLOBALS['dic'] = $dic;
    }

    #[Override]
    protected function tearDown(): void
    {
        $GLOBALS['user'] = $this->previousUser;
        $GLOBALS['dic']  = $this->previousDic;
        parent::tearDown();
    }
}
