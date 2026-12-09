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

namespace Ampache\Module\Cli;

use Ahc\Cli\Application;
use Ahc\Cli\Input\Command;
use Ampache\MockeryTestCase;
use Ampache\Plugin\PluginCliInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class PluginCommandCollectorTest extends MockeryTestCase
{
    public function testACommandBuiltInThePluginIsKeptAndRunsItsClosureWithTheOptions(): void
    {
        $ran  = [];
        $make = function () use (&$ran): Command {
            return new Command('plugin:some:sync', 'Sync')
                ->option('-l|--limit', 'Most items', 'intval', 20)
                ->action(function (int $limit) use (&$ran): void {
                    $ran[] = $limit;
                });
        };
        $command    = $make();
        $badlyNamed = new Command('some:sync');

        $logger = $this->mock(LoggerInterface::class);
        $logger->expects('warning')->once();

        $plugin = $this->mock(PluginCliInterface::class);
        $plugin->allows('get_cli_commands')->andReturn([$command, $badlyNamed]);

        static::assertSame([$command], new PluginCommandCollector($this->mock(ContainerInterface::class), $logger)->forPlugin('Some', $plugin));

        // the command line runs one command per process, so each run gets a fresh one
        ob_start();
        foreach ([['-l', '5'], []] as $arguments) {
            $application = new Application('test', '1', static fn(): null => null);
            $application->add($make());
            $application->handle(['test', 'plugin:some:sync', ...$arguments]);
        }
        ob_end_clean();

        static::assertSame([5, 20], $ran);
    }

    public function testACommandNamedForThePluginIsKeptAndOtherNamesAreSkipped(): void
    {
        $good = new Command('plugin:some:run');
        $bad  = new Command('wanted:run');

        $container = $this->mock(ContainerInterface::class);
        $container->allows('get')->with('GoodCommand')->andReturn($good);
        $container->allows('get')->with('BadCommand')->andReturn($bad);

        $logger = $this->mock(LoggerInterface::class);
        $logger->expects('warning')->once();

        $plugin = $this->mock(PluginCliInterface::class);
        $plugin->allows('get_cli_commands')->andReturn(['GoodCommand', 'BadCommand']);

        static::assertSame([$good], new PluginCommandCollector($container, $logger)->forPlugin('Some', $plugin));
    }
}
