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

/**
 * NOTE: only covers parameter_exists(), a pure function of its arguments.
 * A parameter sent with an empty value (e.g. `filter=`) does not count as sent.
 */
class ApiTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function elementNameProvider(): array
    {
        return [
            'plain' => ['Media Center', 'Media_Center'],
            'tilde' => ['~length', '_length'],
            'brackets' => ['dynamic range (dr)', 'dynamic_range__dr_'],
            'digit first' => ['3d', '_3d'],
            'unicode letters stay' => ['année', 'année'],
            'colon' => ['itunes:cddb', 'itunes_cddb'],
        ];
    }

    /**
     * values that must be rejected as "not sent"
     *
     * @return array<string, array{0: mixed}>
     */
    public static function emptyValueProvider(): array
    {
        return [
            'null' => [null],
            'empty string' => [''],
            'empty array' => [[]],
        ];
    }

    /**
     * values that must be accepted as sent -- `0` and `'0'` are real values, not absence
     *
     * @return array<string, array{0: mixed}>
     */
    public static function presentValueProvider(): array
    {
        return [
            'non-empty string' => ['123'],
            'string zero' => ['0'],
            'int zero' => [0],
            'bool false' => [false],
            'non-empty array' => [['song']],
        ];
    }

    public function testGetVersionReportsTheVersionOfTheRequestedApi(): void
    {
        static::assertSame(Api5::$version_numeric, Api::getVersion(5));
        static::assertSame(Api6::$version_numeric, Api::getVersion(6));
        static::assertSame(Api::$version, Api::getVersion(8));
        static::assertSame(Api5::$version_numeric, Api::getVersion(5, true));
        static::assertSame(Api6::$version_numeric, Api::getVersion(6, true));
        static::assertSame(Api::$version_numeric, Api::getVersion(8, true));
        static::assertNotSame(Api::$version_numeric, Api::getVersion(6));
    }

    public function testParameterExistsReportsTheFirstMissingParameter(): void
    {
        self::assertSame(
            'type',
            Api::parameter_exists(['filter' => '123', 'type' => '', 'auth' => ''], ['filter', 'type', 'auth'])
        );
    }

    public function testParameterExistsReturnsTheNameOfAnAbsentParameter(): void
    {
        self::assertSame('filter', Api::parameter_exists([], ['filter']));
    }

    public function testParameterExistsReturnsTrueForAnEmptyParameterList(): void
    {
        self::assertTrue(Api::parameter_exists([], []));
    }

    public function testParameterExistsReturnsTrueWhenEveryParameterIsSet(): void
    {
        self::assertTrue(
            Api::parameter_exists(['filter' => '123', 'type' => 'song'], ['filter', 'type'])
        );
    }

    #[DataProvider(methodName: 'emptyValueProvider')]
    public function testParameterExistsTreatsEmptyValuesAsMissing(mixed $value): void
    {
        self::assertSame('filter', Api::parameter_exists(['filter' => $value], ['filter']));
    }

    #[DataProvider(methodName: 'presentValueProvider')]
    public function testParameterExistsTreatsPresentValuesAsSent(mixed $value): void
    {
        self::assertTrue(Api::parameter_exists(['filter' => $value], ['filter']));
    }

    #[DataProvider('elementNameProvider')]
    public function testXmlElementNameIsAlwaysAValidXmlName(string $name, string $expected): void
    {
        $result = Api::xml_element_name($name);

        $this->assertSame($expected, $result);
        $this->assertTrue((new \DOMDocument())->loadXML('<' . $result . '/>'));
    }
}
