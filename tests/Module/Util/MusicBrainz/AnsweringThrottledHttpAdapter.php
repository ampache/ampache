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

use Override;
use WpOrg\Requests\Exception;
use WpOrg\Requests\Response;

/**
 * Answers from a list instead of the network, and records the waits instead of taking them.
 */
final class AnsweringThrottledHttpAdapter extends ThrottledHttpAdapter
{
    /**
     * The last one is repeated.
     *
     * @var list<Response|Exception>
     */
    public array $answers = [];

    /**
     * The urls.
     *
     * @var list<string>
     */
    public array $requested = [];

    /**
     * The headers.
     *
     * @var list<array<string, string>>
     */
    public array $sentHeaders = [];

    /**
     * The request options.
     *
     * @var list<array<string, mixed>>
     */
    public array $sentOptions = [];

    /**
     * Seconds.
     *
     * @var list<float>
     */
    public array $waits = [];

    public static function answer(int $status, string $body = '{}', ?string $retryAfter = null): Response
    {
        $response              = new Response();
        $response->status_code = $status;
        $response->body        = $body;
        if ($retryAfter !== null) {
            $response->headers['retry-after'] = $retryAfter;
        }

        return $response;
    }

    #[Override]
    protected function request(string $url, array $headers, array $options): Response
    {
        $this->requested[]   = $url;
        $this->sentHeaders[] = $headers;
        $this->sentOptions[] = $options;

        $answer = (count($this->answers) > 1)
            ? array_shift($this->answers)
            : $this->answers[0] ?? self::answer(200);
        if ($answer instanceof Exception) {
            throw $answer;
        }

        return $answer;
    }

    #[Override]
    protected function wait(float $seconds): void
    {
        $this->waits[] = $seconds;
    }
}
