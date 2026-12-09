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

namespace Ampache\Module\Slskd;

/**
 * The slskd REST calls the plugin needs; a failed call raises a SlskdException
 *
 * @phpstan-import-type SearchFile from SlskdFolderSelector
 * @phpstan-import-type SearchResponse from SlskdFolderSelector
 * @phpstan-type Transfer array{id: string, filename: string, state: string}
 */
interface SlskdClientInterface
{
    /**
     * Every download slskd holds for the peer
     *
     * @return list<Transfer>
     * @throws SlskdException
     */
    public function downloads(string $peer): array;

    /**
     * Queues the files with slskd and returns the id slskd gave each transfer; a file it refused is left out
     *
     * @param list<SearchFile> $files
     * @return list<array{filename: string, size: int, id: string}>
     * @throws SlskdException
     */
    public function enqueue(string $peer, array $files): array;

    /**
     * Runs a search and waits for it to finish
     *
     * @return list<SearchResponse>
     * @throws SlskdException
     */
    public function search(string $text): array;
}
