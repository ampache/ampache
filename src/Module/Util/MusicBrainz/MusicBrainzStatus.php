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

use Closure;

/**
 * Counts failed MusicBrainz lookups, so a long job can tell that a lookup failed and stop when the server is down.
 */
final class MusicBrainzStatus
{
    /** The server is down after this many failed lookups in a row. */
    public const int MAX_FAILURES = 5;

    /** Seconds until a server that is down is tried again. */
    public const int RETRY_SECONDS = 60;

    private int $failures       = 0;
    private int $failuresInARow = 0;
    private int $lastFailure    = 0;
    private int $skippedFiles   = 0;

    /**
     * The clock is only set by tests.
     *
     * @param null|Closure(): int $clock
     */
    public function __construct(
        private readonly ?Closure $clock = null,
    ) {}

    /**
     * All failed and skipped lookups since the start.
     */
    public function getFailures(): int
    {
        return $this->failures;
    }

    public function getSkippedFiles(): int
    {
        return $this->skippedFiles;
    }

    public function isDown(): bool
    {
        return $this->failuresInARow >= self::MAX_FAILURES
            && $this->now() - $this->lastFailure < self::RETRY_SECONDS;
    }

    public function recordFailure(): void
    {
        $this->failures++;
        $this->failuresInARow++;
        $this->lastFailure = $this->now();
    }

    /**
     * A file that was not updated because a lookup failed.
     */
    public function recordSkippedFile(): void
    {
        $this->skippedFiles++;
    }

    /**
     * A lookup that was not sent because the server is down.
     */
    public function recordSkippedLookup(): void
    {
        $this->failures++;
    }

    public function recordSuccess(): void
    {
        $this->failuresInARow = 0;
    }

    private function now(): int
    {
        return ($this->clock instanceof Closure)
            ? ($this->clock)()
            : time();
    }
}
