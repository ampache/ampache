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

namespace Ampache\Module\Util\MusicBrainz;

use MusicBrainz\Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WpOrg\Requests\Exception as RequestsException;

class ThrottledHttpAdapterOutageTest extends TestCase
{
    private const array OPTIONS = ['user-agent' => 'Ampache/8.6.0 (https://example.com)'];

    private MusicBrainzStatus $status;

    /**
     * Errors a retry does not help.
     *
     * @return array<string, array{int, string}>
     */
    public static function brokenAnswerProvider(): array
    {
        return [
            'unauthorized with json' => [401, '{"error":"Unauthorized"}'],
            'forbidden with json' => [403, '{"error":"Forbidden"}'],
            'a server error with json' => [500, '{"error":"Internal server error"}'],
            'a page instead of json' => [200, '<html>login</html>'],
            'an empty body' => [200, ''],
            'a json string' => [200, '"text"'],
            'forbidden' => [403, 'Forbidden'],
        ];
    }

    /**
     * Errors that callers read.
     *
     * @return array<string, array{int}>
     */
    public static function requestErrorProvider(): array
    {
        return ['400' => [400], '404' => [404]];
    }

    /**
     * The header and the seconds to wait.
     *
     * @return array<string, array{string, float}>
     */
    public static function retryAfterProvider(): array
    {
        return [
            'longer than our own wait' => ['30', 30.0],
            'shorter than our own wait' => ['1', 2.0],
            'capped' => ['3600', 60.0],
            'not a number' => ['soon', 2.0],
            'negative' => ['-5', 2.0],
            'a relative date' => ['tomorrow', 2.0],
            'a date in the past' => ['Wed, 21 Oct 2015 07:28:00 GMT', 2.0],
        ];
    }

    /**
     * Errors worth a retry.
     *
     * @return array<string, array{int}>
     */
    public static function temporaryStatusProvider(): array
    {
        return ['429' => [429], '502' => [502], '503' => [503], '504' => [504]];
    }

    public function testA429WithJsonFails(): void
    {
        $subject          = $this->adapter();
        $subject->answers = [$subject::answer(429, '{"error":"slow down"}')];

        $this->expectException(Exception::class);
        $this->expectExceptionCode(429);

        $subject->call('artist/', [], self::OPTIONS);
    }

    #[DataProvider('brokenAnswerProvider')]
    public function testABrokenAnswerFailsWithoutARetry(int $status, string $body): void
    {
        $subject          = $this->adapter(retries: 3);
        $subject->answers = [$subject::answer($status, $body)];

        try {
            $subject->call('artist/', [], self::OPTIONS);
            self::fail('no exception');
        } catch (Exception $error) {
            self::assertSame($status, $error->getCode());
        }

        self::assertCount(1, $subject->requested);
        self::assertSame(1, $this->status->getFailures());
    }

    public function testAConnectionFailureIsACatchableException(): void
    {
        $previous         = new RequestsException('timed out', 'curlerror');
        $subject          = $this->adapter();
        $subject->answers = [$previous];

        try {
            $subject->call('artist/', [], self::OPTIONS);
            self::fail('no exception');
        } catch (Exception $error) {
            self::assertSame($previous, $error->getPrevious());
        }

        self::assertCount(1, $subject->requested);
        self::assertSame(1, $this->status->getFailures());
    }

    #[DataProvider('requestErrorProvider')]
    public function testAJsonErrorAboutTheRequestIsStillReturned(int $status): void
    {
        $subject          = $this->adapter();
        $subject->answers = [$subject::answer($status, '{"error":"Not Found"}')];

        $result = $subject->call('artist/', [], self::OPTIONS);

        self::assertSame('Not Found', $result->error ?? null);
        self::assertSame(0, $this->status->getFailures());
    }

    public function testAnArrayIsReturnedWhenAskedFor(): void
    {
        $subject          = $this->adapter();
        $subject->answers = [$subject::answer(200, '{"id":"1"}')];

        self::assertSame(['id' => '1'], $subject->call('artist/', [], self::OPTIONS, false, true));
    }

    public function testARetryWaitsAtLeastAsLongAsTheThrottle(): void
    {
        $subject          = $this->adapter(throttle: 500, retries: 3);
        $subject->answers = [$subject::answer(503)];
        try {
            $subject->call('artist/', [], self::OPTIONS);
            self::fail('no exception');
        } catch (Exception) {
            // the last wait is the one before the next lookup.
            self::assertSame([5.0, 5.0, 8.0, 5.0], $subject->waits);
        }
    }

    public function testASuccessStartsTheRowOfFailuresAgain(): void
    {
        $subject          = $this->adapter();
        $failure          = $subject::answer(503);
        $subject->answers = [$failure, $failure, $failure, $failure, $subject::answer(200), $failure];
        for ($count = 0; $count < 6; $count++) {
            try {
                $subject->call('artist/', [], self::OPTIONS);
            } catch (Exception) {
                // only the fifth call works.
            }
        }

        self::assertSame(5, $this->status->getFailures());
        self::assertFalse($this->status->isDown());
    }

    #[DataProvider('temporaryStatusProvider')]
    public function testATemporaryErrorIsTriedAgain(int $status): void
    {
        $subject          = $this->adapter(retries: 3);
        $subject->answers = [
            $subject::answer($status, '<html>'),
            new RequestsException('timed out', 'curlerror'),
            $subject::answer(200, '{"id":"1"}'),
        ];

        $result = $subject->call('artist/', [], self::OPTIONS);

        self::assertSame('1', $result->id ?? null);
        self::assertSame([2.0, 4.0], $subject->waits);
        self::assertSame(0, $this->status->getFailures());
    }

    public function testItGivesUpAfterTheLastRetry(): void
    {
        $subject          = $this->adapter(retries: 3);
        $subject->answers = [$subject::answer(503, '<html>')];

        try {
            $subject->call('artist/', [], self::OPTIONS);
            self::fail('no exception');
        } catch (Exception $error) {
            self::assertSame(503, $error->getCode());
        }

        self::assertCount(4, $subject->requested);
        self::assertSame([2.0, 4.0, 8.0], $subject->waits);
        self::assertSame(1, $this->status->getFailures());
    }

    public function testNothingIsSentOnceTheServerIsDown(): void
    {
        $subject          = $this->adapter();
        $subject->answers = [$subject::answer(503)];
        for ($count = 0; $count < 7; $count++) {
            try {
                $subject->call('artist/', [], self::OPTIONS);
                self::fail('no exception');
            } catch (Exception) {
                // every call fails.
            }
        }

        self::assertCount(5, $subject->requested);
        self::assertSame(7, $this->status->getFailures());
    }

    public function testRetryAfterCanBeADate(): void
    {
        $subject          = $this->adapter(retries: 1);
        $subject->answers = [
            $subject::answer(503, '', gmdate('D, d M Y H:i:s', time() + 30) . ' GMT'),
            $subject::answer(200),
        ];

        $subject->call('artist/', [], self::OPTIONS);

        self::assertEqualsWithDelta(30.0, $subject->waits[0], 2.0);
    }

    #[DataProvider('retryAfterProvider')]
    public function testRetryAfterIsFollowed(string $header, float $expected): void
    {
        $subject          = $this->adapter(retries: 1);
        $subject->answers = [$subject::answer(503, '', $header), $subject::answer(200)];

        $subject->call('artist/', [], self::OPTIONS);

        self::assertSame([$expected], $subject->waits);
    }

    public function testTheLongestRetryAfterCanBeSet(): void
    {
        $subject          = new AnsweringThrottledHttpAdapter('https://mb.example.com/ws/2', 0, $this->status, 1, 15);
        $subject->answers = [$subject::answer(503, '', '30'), $subject::answer(200)];

        $subject->call('artist/', [], self::OPTIONS);

        self::assertSame([15.0], $subject->waits);
    }

    protected function setUp(): void
    {
        $this->status = new MusicBrainzStatus();
    }

    private function adapter(
        int $throttle = 0,
        int $retries = 0,
    ): AnsweringThrottledHttpAdapter {
        return new AnsweringThrottledHttpAdapter('https://mb.example.com/ws/2', $throttle, $this->status, $retries);
    }
}
