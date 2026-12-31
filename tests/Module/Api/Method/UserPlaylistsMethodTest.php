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

namespace Ampache\Module\Api\Method;

use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Api\PlaylistTrackBudget;
use Ampache\Module\Database\Query\Browse;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\PlaylistRepositoryInterface;
use Ampache\Repository\SearchRepositoryInterface;
use Mockery\MockInterface;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class UserPlaylistsMethodTest extends MockeryTestCase
{
    private BrowseFactoryInterface|MockInterface|null $browseFactory;
    private ?UserPlaylistsMethod $subject;

    /**
     * The owner filter goes on after the conditions, or `cond=playlist_user,<other>` would swap it.
     */
    public function testTheOwnerFilterIsSetAfterTheConditions(): void
    {
        $user     = $this->mock(User::class);
        $browse   = $this->mock(Browse::class);
        $response = $this->mock(ResponseInterface::class);
        $output   = $this->mock(ApiOutputInterface::class);
        $stream   = $this->mock(StreamInterface::class);

        $user->shouldReceive('getId')->andReturn(5);
        $this->browseFactory->shouldReceive('create')->with(null, false)->once()->andReturn($browse);

        $browse->shouldReceive('set_user_id')->with($user);
        $browse->shouldReceive('set_type')->with('playlist');
        $browse->shouldReceive('set_sort_order');
        $browse->shouldReceive('set_api_filter');
        $browse->shouldReceive('set_conditions')->with('playlist_user,9')->once()->ordered();
        $browse->shouldReceive('set_filter')->with('playlist_user', 5)->once()->ordered();
        $browse->shouldReceive('get_objects')->andReturn([]);

        $output->shouldReceive('writeEmpty')->with(8, 'playlist')->andReturn('empty');
        $response->shouldReceive('getBody')->andReturn($stream);
        $stream->shouldReceive('write')->with('empty');

        $this->subject->handle(
            $this->mock(GatekeeperInterface::class),
            $response,
            $output,
            ['cond' => 'playlist_user,9', 'api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            8
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $this->browseFactory = $this->mock(BrowseFactoryInterface::class);

        $this->subject = new UserPlaylistsMethod($this->browseFactory, new PlaylistTrackBudget($this->mock(PlaylistRepositoryInterface::class), $this->mock(SearchRepositoryInterface::class)));
    }
}
