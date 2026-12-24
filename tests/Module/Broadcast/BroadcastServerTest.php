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

namespace Ampache\Module\Broadcast;

use PHPUnit\Framework\TestCase;
use Ratchet\AbstractConnectionDecorator;
use Ratchet\ConnectionInterface;
use ReflectionMethod;
use ReflectionProperty;
use stdClass;

class BroadcastServerTest extends TestCase
{
    /**
     * A routed connection arrives wrapped, so its resourceId is only reachable through the decorator's magic methods.
     */
    public function testAWrappedConnectionIsTrackedByItsResourceId(): void
    {
        $socket = new class extends stdClass implements ConnectionInterface {
            public int $resourceId = 42;

            public function send($data): ConnectionInterface
            {
                return $this;
            }

            public function close(): void {}
        };

        $wrapped = new class ($socket) extends AbstractConnectionDecorator {
            public function send($data): ConnectionInterface
            {
                return $this;
            }

            public function close(): void {}
        };

        $server = new Broadcast_Server();
        $server->onOpen($wrapped);

        static::assertSame(42, new ReflectionMethod($server, 'getResourceId')->invoke($server, $wrapped));
        static::assertSame([42 => $wrapped], new ReflectionProperty($server, 'clients')->getValue($server));
    }
}
