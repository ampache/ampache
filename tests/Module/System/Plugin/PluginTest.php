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

namespace Ampache\Module\System\Plugin;

use Ampache\Plugin\PluginEnum;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryTestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use ReflectionProperty;
use RuntimeException;

class PluginTest extends MockeryTestCase
{
    private mixed $previousDic;

    // the list used to be cached before it was built, so one failure left it empty for the rest of the process
    public function testAPluginThatThrowsDoesNotLeaveAnEmptyListCached(): void
    {
        $dic = Mockery::mock(ContainerInterface::class);
        $dic->shouldReceive('get')->andReturn(new NullLogger());
        $dic->shouldReceive('make')->once()->andThrow(new RuntimeException('plugin failed to load'));
        $GLOBALS['dic'] = $dic;

        try {
            Plugin::get_plugins(PluginTypeEnum::AVATAR_PROVIDER);
            self::fail('the plugin failure was swallowed');
        } catch (RuntimeException) {
            // the first build fails, which is the point
        }

        // the next call builds the list again, so it reaches the plugins once more
        $dic->shouldReceive('make')->times(count(PluginEnum::LIST))->andReturnNull();

        self::assertSame([], Plugin::get_plugins(PluginTypeEnum::AVATAR_PROVIDER));
    }

    protected function setUp(): void
    {
        $this->previousDic = $GLOBALS['dic'] ?? null;
        new ReflectionProperty(Plugin::class, '_plugins_cache')->setValue(null, []);
    }

    protected function tearDown(): void
    {
        $GLOBALS['dic'] = $this->previousDic;
        new ReflectionProperty(Plugin::class, '_plugins_cache')->setValue(null, []);
        parent::tearDown();
    }
}
