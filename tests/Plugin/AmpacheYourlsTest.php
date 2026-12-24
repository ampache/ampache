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

namespace Ampache\Plugin;

use Ampache\Module\Util\WebFetcher\WebFetcherInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class AmpacheYourlsTest extends TestCase
{
    /**
     * @return array<string, array{string, string}> what yourls answers, what is returned
     */
    public static function hostsLeftAlone(): array
    {
        return [
            'the host also in the path' => ['https://xn--bcher-kva.example/xn--bcher-kva.example', 'https://bücher.example/xn--bcher-kva.example'],
            'a host idn cannot read' => ['https://xn--a.example/abc', 'https://xn--a.example/abc'],
        ];
    }

    // the idn option used http_build_url(), which only exists with pecl_http, so it was a fatal error
    public function testAnIdnShortUrlIsReturnedWithItsUnicodeHost(): void
    {
        $webFetcher = $this->createMock(WebFetcherInterface::class);
        $webFetcher->method('fetch')
            ->willReturn('https://xn--bcher-kva.example/abc');

        $plugin = new AmpacheYourls($webFetcher);
        (new ReflectionProperty(AmpacheYourls::class, 'yourls_domain'))->setValue($plugin, 'yourls.example');
        (new ReflectionProperty(AmpacheYourls::class, 'yourls_api_key'))->setValue($plugin, 'key');
        (new ReflectionProperty(AmpacheYourls::class, 'yourls_use_idn'))->setValue($plugin, true);

        $this->assertSame('https://bücher.example/abc', $plugin->shortener('https://ampache.example/share'));
    }

    #[DataProvider('hostsLeftAlone')]
    public function testOnlyAReadableHostIsConverted(string $answer, string $expected): void
    {
        $webFetcher = $this->createMock(WebFetcherInterface::class);
        $webFetcher->method('fetch')
            ->willReturn($answer);

        $plugin = new AmpacheYourls($webFetcher);
        (new ReflectionProperty(AmpacheYourls::class, 'yourls_domain'))->setValue($plugin, 'yourls.example');
        (new ReflectionProperty(AmpacheYourls::class, 'yourls_api_key'))->setValue($plugin, 'key');
        (new ReflectionProperty(AmpacheYourls::class, 'yourls_use_idn'))->setValue($plugin, true);

        $this->assertSame($expected, $plugin->shortener('https://ampache.example/share'));
    }
}
