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

namespace Ampache\Module\Api\Method\Api4;

use Ampache\Config\AmpConfig;
use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\Model\User;
use Override;
use Psr\Http\Message\ResponseInterface;

class Rate4MethodTest extends MockeryTestCase
{
    private mixed $ratings = null;

    // `stream` is a rating type with no class behind it, so it answers like any other bad type
    public function testHandleRefusesATypeWithoutAClass(): void
    {
        $response = $this->mock(ResponseInterface::class);

        AmpConfig::set('ratings', true, true);

        // the method closes an output buffer of its own before it answers
        ob_start();

        $this->expectOutputRegex('/Wrong library item type/');

        $result = new Rate4Method()->handle(
            $this->mock(GatekeeperInterface::class),
            $response,
            $this->mock(ApiOutputInterface::class),
            ['type' => 'stream', 'id' => '1', 'rating' => 3, 'api_format' => 'json', 'auth' => 'some-auth'],
            $this->mock(User::class),
            4
        );

        $this->assertSame($response, $result);
    }

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->ratings = AmpConfig::get('ratings');
    }

    // AmpConfig outlives the test, and the searches of later tests offer rating rules when it is on
    #[Override]
    protected function tearDown(): void
    {
        AmpConfig::set('ratings', $this->ratings, true);

        parent::tearDown();
    }
}
