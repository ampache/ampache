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

namespace Ampache\Module\Api\Method\Exception;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RequestParamMissingExceptionTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function messageProvider(): array
    {
        return [
            'a parameter' => ['Bad Request: filter', 'filter'],
            'a translated prefix' => ['Mauvaise requête: name', 'name'],
            'no parameter named' => ['Bad Request', 'system'],
        ];
    }

    #[DataProvider('messageProvider')]
    public function testGetParameterNamesWhatIsMissing(string $message, string $expected): void
    {
        $subject = new RequestParamMissingException($message);

        static::assertSame($expected, $subject->getParameter());
        // every version but 8 still reports the generic type
        static::assertSame('system', $subject->getType());
    }
}
