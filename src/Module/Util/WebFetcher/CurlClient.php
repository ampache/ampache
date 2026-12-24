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

namespace Ampache\Module\Util\WebFetcher;

final class CurlClient implements CurlClientInterface
{
    /**
     * @param array<int, mixed> $options
     */
    public function execute(array $options): CurlResult
    {
        $curl = curl_init();
        curl_setopt_array($curl, $options);

        $body   = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error  = curl_errno($curl) !== 0 ? curl_error($curl) : '';

        if ($error === '' && $status >= 400) {
            $error = sprintf('HTTP status %d', $status);
        }

        return new CurlResult(
            is_string($body) ? $body : '',
            $status,
            (string) curl_getinfo($curl, CURLINFO_REDIRECT_URL),
            $error
        );
    }
}
