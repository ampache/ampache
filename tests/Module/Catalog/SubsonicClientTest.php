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

namespace Ampache\Module\Catalog;

use Ampache\Repository\UpdateInfoRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SubsonicClientTest extends TestCase
{
    private const string OK = '{"subsonic-response":{"status":"ok"}}';

    /**
     * @return iterable<string, array{string, int, string|null, bool}>
     */
    public static function loginProvider(): iterable
    {
        yield 'token' => ['name', 0, 't', false];
        yield 'key in the header' => ['name', 1, null, true];
        yield 'key as a parameter' => ['name', 2, 'apiKey', false];
        yield 'password' => ['name', 3, 'p', false];
        yield 'all refused' => ['name', 9, 't', false];
        yield 'no user name' => ['', 0, null, true];
        yield 'no user name, no header support' => ['', 1, 'apiKey', false];
    }

    public function testAnUnreachableServerNeverGetsThePassword(): void
    {
        $client = $this->client(false);

        self::assertStringNotContainsString('secret', $client->parameterize('http://host/rest/stream.view?'));
    }

    public function testARefusedRememberedLoginIsDetectedAgain(): void
    {
        $updateInfo = $this->createMock(UpdateInfoRepositoryInterface::class);
        $updateInfo->method('getCountByKey')->willReturn(SubsonicAuthEnum::PASSWORD->value);
        $updateInfo->expects($this->once())->method('removeByKey')->with('subsonic_auth_1');

        // the first request is refused, the ping for a new login and the retry are accepted
        $client = $this->client(self::OK, 1, 'name', '{"subsonic-response":{"status":"failed","error":{"code":40}}}');
        $client->remember($updateInfo, 'subsonic_auth_1');

        $client->querySubsonic('ping');

        self::assertSame(3, $client->requests);
    }

    public function testARememberedLoginIsUsedWithoutAPing(): void
    {
        $updateInfo = $this->createMock(UpdateInfoRepositoryInterface::class);
        $updateInfo->method('getCountByKey')->willReturn(SubsonicAuthEnum::PASSWORD->value);
        $updateInfo->expects($this->never())->method('setCountByKey');

        $client = $this->client(self::OK);
        $client->remember($updateInfo, 'subsonic_auth_1');

        self::assertStringContainsString('p=secret', $client->parameterize('http://host/rest/stream.view?'));
        self::assertSame(0, $client->requests);
    }

    public function testASaltedTokenIsSentInsteadOfThePassword(): void
    {
        $client = $this->client(self::OK);

        parse_str((string) parse_url($client->parameterize('http://host/rest/stream.view?'), PHP_URL_QUERY), $first);
        parse_str((string) parse_url($client->parameterize('http://host/rest/stream.view?'), PHP_URL_QUERY), $second);

        self::assertArrayNotHasKey('p', $first);
        self::assertSame(hash('md5', 'secret' . $first['s']), $first['t']);
        self::assertNotSame($first['s'], $second['s']);
        self::assertSame(1, $client->requests);
    }

    #[DataProvider('loginProvider')]
    public function testTheFirstAcceptedLoginIsUsed(string $username, int $refused, ?string $expected, bool $header): void
    {
        $client = $this->client(self::OK, $refused, $username);

        parse_str((string) parse_url($client->parameterize('http://host/rest/stream.view?'), PHP_URL_QUERY), $query);

        foreach (['t', 'apiKey', 'p'] as $key) {
            self::assertSame($key === $expected, isset($query[$key]), $key);
        }

        self::assertSame($header ? ['Authorization: Bearer secret'] : [], $client->getHeaders());
    }

    private function client(bool|string $answer, int $refused = 0, string $username = 'name', string $refusal = '{"subsonic-response":{"status":"failed"}}'): SubsonicClient
    {
        return new class ($answer, $refused, $username, $refusal) extends SubsonicClient {
            public int $requests = 0;

            public function __construct(private readonly bool|string $answer, private readonly int $refused, string $username, private readonly string $refusal)
            {
                parent::__construct($username, 'secret', 'http://host');
            }

            protected function send(string $url, array $headers = []): bool|string
            {
                return (++$this->requests > $this->refused)
                    ? $this->answer
                    : $this->refusal;
            }
        };
    }
}
