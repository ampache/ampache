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
use PHPUnit\Framework\Attributes\DataProvider;

class UserParameterTraitTest extends MockeryTestCase
{
    /**
     * @return array<string, array{0: array<string, string>, 1: int, 2: bool, 3: null|array{value: string, byName: bool}}>
     */
    public static function inputProvider(): array
    {
        return [
            'api8 filter is an id or a name' => [['filter' => '22'], 8, true, ['value' => '22', 'byName' => false]],
            'api8 username is always a name' => [['username' => '22'], 8, true, ['value' => '22', 'byName' => true]],
            'api8 the path id beats the alias' => [['filter' => '5', 'username' => 'other'], 8, true, ['value' => '5', 'byName' => false]],
            'api8 nothing given' => [[], 8, true, null],
            'api6 alias first when the method asks' => [['filter' => '5', 'username' => 'other'], 6, true, ['value' => 'other', 'byName' => false]],
            'api6 filter first otherwise' => [['filter' => '5', 'username' => 'other'], 6, false, ['value' => '5', 'byName' => false]],
            'api6 a numeric name is still an id' => [['username' => '22'], 6, true, ['value' => '22', 'byName' => false]],
        ];
    }

    /**
     * @param array<string, string> $input
     * @param null|array{value: string, byName: bool} $expected
     */
    #[DataProvider('inputProvider')]
    public function testUserParameterReadsTheUserTheCallerNamed(array $input, int $apiVersion, bool $aliasFirst, ?array $expected): void
    {
        $subject = new class {
            use UserParameterTrait;

            /**
             * @param array<string, string> $input
             * @return null|array{value: string, byName: bool}
             */
            public function read(array $input, int $apiVersion, bool $aliasFirst): ?array
            {
                return $this->userParameter($input, $apiVersion, $aliasFirst);
            }
        };

        static::assertSame($expected, $subject->read($input, $apiVersion, $aliasFirst));
    }
}
