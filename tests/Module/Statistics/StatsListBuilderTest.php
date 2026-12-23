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

namespace Ampache\Module\Statistics;

use Ampache\Config\AmpConfig;
use Ampache\MockeryTestCase;
use Ampache\Module\Database\Query\Browse;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Repository\Model\User;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;

class StatsListBuilderTest extends MockeryTestCase
{
    private Browse&MockInterface $browse;
    private StatsListBuilder $subject;

    /**
     * @return array<string, array{callable(StatsListBuilder, int, int): array<int>}>
     */
    public static function lists(): array
    {
        return [
            'newest' => [static fn(StatsListBuilder $s, int $count, int $offset): array => $s->newest('song', $count, $offset)],
            'recent' => [static fn(StatsListBuilder $s, int $count, int $offset): array => $s->recent('song', $count, $offset)],
            'top' => [static fn(StatsListBuilder $s, int $count, int $offset): array => $s->top('song', $count, 0, $offset)],
            'flagged' => [static fn(StatsListBuilder $s, int $count, int $offset): array => $s->flagged('song', null, $count, $offset)],
            'rated' => [static fn(StatsListBuilder $s, int $count, int $offset): array => $s->rated('song', null, $count, $offset)],
        ];
    }

    /**
     * @param callable(StatsListBuilder, int, int): array<int> $list
     */
    #[DataProvider('lists')]
    public function testAnUnlimitedListHasNeitherLimitNorStart(callable $list): void
    {
        $this->browse->shouldNotReceive('set_limit');
        $this->browse->shouldReceive('set_sort');
        $this->browse->shouldNotReceive('set_start');
        $this->browse->shouldReceive('get_objects')->once()->andReturn([]);

        $this->assertSame([], $list($this->subject, -1, 7));
    }

    // a list of everyone's plays read as the viewer keeps to their catalogs without narrowing to their own plays
    public function testEveryonesPlaysAreReadAsTheViewer(): void
    {
        $viewer = $this->mock(User::class);
        $this->browse->shouldReceive('set_limit', 'set_sort', 'set_start')->andReturnNull();
        $this->browse->shouldReceive('get_objects')->andReturn([]);

        $this->subject->recent('album', 5, 10, null, true, 0, $viewer);
        $this->subject->top('album', 5, 0, 10, null, false, 0, 0, false, 0, $viewer);

        $this->browse->shouldHaveReceived('set_user_id')->with($viewer)->twice();
        $this->browse->shouldNotHaveReceived('set_filter', ['played_by', Mockery::any()]);
    }

    /**
     * @param callable(StatsListBuilder, int, int): array<int> $list
     */
    #[DataProvider('lists')]
    public function testNoCountUsesThePopularThreshold(callable $list): void
    {
        AmpConfig::set('popular_threshold', 7, true);
        $this->browse->shouldReceive('set_limit')->once()->with(7);
        $this->browse->shouldReceive('set_sort');
        $this->browse->shouldReceive('get_objects')->once()->andReturn([]);

        $this->assertSame([], $list($this->subject, 0, 0));
    }

    /**
     * @param callable(StatsListBuilder, int, int): array<int> $list
     */
    #[DataProvider('lists')]
    public function testNoOffsetLeavesTheStartAlone(callable $list): void
    {
        $this->browse->shouldReceive('set_limit')->once()->with(5);
        $this->browse->shouldReceive('set_sort');
        $this->browse->shouldNotReceive('set_start');
        $this->browse->shouldReceive('get_objects')->once()->andReturn([]);

        $this->assertSame([], $list($this->subject, 5, 0));
    }

    // the listed user as the viewer would see their own private plays
    public function testPlaysOfOneListenerAreReadAsTheViewer(): void
    {
        $viewer = $this->mock(User::class);
        $viewer->shouldReceive('getId')->andReturn(1);
        $loader = $this->mock(PlayHistoryLoaderInterface::class);
        $loader->shouldReceive('load')->andReturn([]);
        $this->browse->shouldReceive('set_limit', 'set_sort')->andReturnNull();
        $this->browse->shouldReceive('get_objects')->andReturn([]);
        $factory = $this->mock(BrowseFactoryInterface::class);
        $factory->shouldReceive('create')->andReturn($this->browse);

        new StatsListBuilder($factory, $loader)->plays($viewer, 'skip', 'song', 7);

        $this->browse->shouldHaveReceived('set_user_id')->with($viewer)->once();
        $this->browse->shouldHaveReceived('set_filter')->with('user', 7)->once();
    }

    public function testShownToKeepsTheOrderAndOnlyWhatTheViewerSees(): void
    {
        $viewer = $this->mock(User::class);
        $this->browse->shouldReceive('get_objects')->once()->andReturn(['30', '10']);

        $this->assertSame([10, 30], $this->subject->shownTo('song', [10, 20, 30], $viewer));
        $this->browse->shouldHaveReceived('set_user_id')->with($viewer);
    }

    // another user's private playlist would reach the stats of every api version and their total_count
    public function testShownToKeepsThePlaylistsAndSmartlistsTheViewerMayOpen(): void
    {
        $viewer = $this->mock(User::class);
        $viewer->shouldReceive('getId')->andReturn(4);
        $this->browse->shouldReceive('get_objects')->once()->andReturn(['5', 'smart_3']);

        $this->assertSame(['smart_3', 5], $this->subject->shownTo('playlist', ['smart_3', 7, 5], $viewer));
        $this->browse->shouldHaveReceived('set_type')->with('playlist_search');
        $this->browse->shouldHaveReceived('set_filter')->with('id', ['smart_3', '7', '5']);
        $this->browse->shouldHaveReceived('set_filter')->with('playlist_open', 4);
    }

    /**
     * @param callable(StatsListBuilder, int, int): array<int> $list
     */
    #[DataProvider('lists')]
    public function testTheOffsetIsSetAfterTheFiltersAndSortBecauseTheyResetIt(callable $list): void
    {
        $this->browse->shouldReceive('set_limit')->once()->with(5)->globally()->ordered();
        $this->browse->shouldReceive('set_sort')->atLeast()->once()->globally()->ordered();
        $this->browse->shouldReceive('set_start')->once()->with(10)->globally()->ordered();
        $this->browse->shouldReceive('get_objects')->once()->andReturn(['3', '2'])->globally()->ordered();

        $this->assertSame([3, 2], $list($this->subject, 5, 10));
    }

    protected function setUp(): void
    {
        $this->browse = $this->mock(Browse::class);
        $this->browse->shouldReceive('set_type', 'set_user_id')->andReturnNull();
        $this->browse->shouldReceive('set_filter')->andReturn(true);

        $factory = $this->mock(BrowseFactoryInterface::class);
        $factory->shouldReceive('create')->andReturn($this->browse);

        $this->subject = new StatsListBuilder($factory, $this->mock(PlayHistoryLoaderInterface::class));
    }
}
