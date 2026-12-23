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

use Ampache\Gui\Preferences\PreferenceChoiceProviderInterface;
use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class PreferenceEditMethodTest extends MockeryTestCase
{
    /**
     * @return array<string, array{string, string, array<array-key, string>, string}> preference, value, its list, the part refused
     */
    public static function refusedValues(): array
    {
        return [
            'one value' => ['theme_color', 'pink', ['dark' => 'Dark', 'light' => 'Light'], 'pink'],
            'one part of several' => ['personalfav_playlist', '3,9', [3 => 'Mine'], '9'],
        ];
    }

    /**
     * @param array<array-key, string> $choices
     */
    #[DataProvider('refusedValues')]
    public function testAValueOutsideTheListIsRefusedAsTheValue(string $name, string $value, array $choices, string $refused): void
    {
        $user = $this->mock(User::class);
        $user->shouldReceive('getId')->andReturn(42);
        $users = $this->mock(UserRepositoryInterface::class);
        $users->shouldReceive('getPreferenceRows')->with(42, null, true)->once()->andReturn([]);
        $choiceProvider = $this->mock(PreferenceChoiceProviderInterface::class);
        $choiceProvider->shouldReceive('find')->once()->andReturn($choices);
        $body = $this->mock(StreamInterface::class);
        $body->shouldReceive('write')->with('error')->once();
        $response = $this->mock(ResponseInterface::class);
        $response->shouldReceive('getBody')->andReturn($body);
        $output = $this->mock(ApiOutputInterface::class);
        $output->shouldReceive('error')
            ->with(8, ErrorCodeEnum::BAD_REQUEST, 'Bad Request: ' . $refused, 'preference_edit', 'value')
            ->once()
            ->andReturn('error');

        $subject = new PreferenceEditMethod($this->mock(PrivilegeCheckerInterface::class), $choiceProvider, $users);

        $this->assertSame(
            $response,
            $subject->handle($this->mock(GatekeeperInterface::class), $response, $output, ['filter' => $name, 'value' => $value, 'api_format' => 'json', 'auth' => 'some-auth'], $user, 8)
        );
    }
}
