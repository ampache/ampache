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

namespace Ampache\Module\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

/**
 * Every version and format reports an error code and message in its own shape, built without a database or a server.
 */
class ApiErrorOutputTest extends TestCase
{
    private const int CODE = 4710;

    private const string MESSAGE = 'Bad Request: filter';

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function versionFormatProvider(): array
    {
        $cases = [];
        foreach ([3, 4, 5, 6, 8] as $version) {
            foreach (['json', 'xml'] as $format) {
                // API3 never had a JSON formatter
                if ($version !== 3 || $format !== 'json') {
                    $cases[sprintf('api%d %s', $version, $format)] = [$version, $format];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('versionFormatProvider')]
    public function testActionAndTypeAreReportedFromApi5(int $version, string $format): void
    {
        $body = $this->build($version, $format);

        self::assertSame($version >= 5, str_contains($body, 'filter-action'));
        self::assertSame($version >= 5, str_contains($body, 'filter-type'));
    }

    #[DataProvider('versionFormatProvider')]
    public function testErrorCarriesCodeAndMessage(int $version, string $format): void
    {
        $body = $this->build($version, $format);

        if ($format === 'json') {
            $decoded = json_decode($body, true);
            self::assertIsArray($decoded);
            self::assertSame(['error'], array_keys($decoded));
            $error = $decoded['error'];
            self::assertSame((string) self::CODE, (string) ($error['code'] ?? $error['errorCode']));
            self::assertSame(self::MESSAGE, $error['message'] ?? $error['errorMessage']);

            return;
        }

        $xml = simplexml_load_string($body);
        self::assertInstanceOf(SimpleXMLElement::class, $xml);
        $error = $xml->error;
        self::assertSame((string) self::CODE, (string) ($error['code'] ?? $error['errorCode']));
        self::assertSame(self::MESSAGE, trim((string) ($error->errorMessage ?? $error)));
    }

    private function build(int $version, string $format): string
    {
        $class = ($format === 'json' ? 'Json' : 'Xml') . $version . '_Data';
        $class = __NAMESPACE__ . '\\' . $class;

        // the v8 builders set a status code and headers, which PHPUnit's own output has already sent
        return match ($version) {
            3, 4 => @$class::error($version === 3 ? self::CODE : (string) self::CODE, self::MESSAGE),
            default => @$class::error(self::CODE, self::MESSAGE, 'filter-action', 'filter-type'),
        };
    }
}
