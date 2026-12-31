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

namespace Ampache\Module\Playback;

interface StreamProxyInterface
{
    /**
     * The client headers a proxied request carries, so seeking and resuming still work through the proxy.
     *
     * @return list<string>
     */
    public function getRequestHeaders(): array;

    /**
     * Streams a remote url back to the client through this server.
     *
     * Set $hasCredentials for a catalog server url carrying its login: it is always proxied, may be on the LAN and must never be redirected to.
     *
     * @param list<string> $authHeaders sent to the url's own server, never on to one it redirects to
     * @return bool false when the stream could not be started
     */
    public function proxy(string $url, bool $hasCredentials = false, array $authHeaders = []): bool;

    /**
     * Streams a url this server built itself to the client; it is neither validated nor pinned.
     *
     * @param list<string>|null $requestHeaders null forwards the client's own headers and allows any origin
     */
    public function relay(string $url, ?array $requestHeaders = null): void;
}
