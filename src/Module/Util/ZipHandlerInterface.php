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

namespace Ampache\Module\Util;

use Ampache\Repository\Model\LibraryItemEnum;
use Psr\Http\Message\ResponseInterface;

interface ZipHandlerInterface
{
    /**
     * Clean up the generated zip file
     */
    public static function destroyZip(?string $zipFile): void;

    /**
     * The files to zip by parent name, without what is gone, out of reach, or disabled for a non-manager
     *
     * @param iterable<array{object_type: LibraryItemEnum|string, object_id: int}> $medias
     * @return array{
     *     files: array<string, list<string>>,
     *     total_size: int
     * }
     */
    public function getMediaFiles(iterable $medias, int $userId): array;

    /**
     * Check that an object type is allowed to be zipped.
     */
    public function isZipable(string $object_type): bool;

    /**
     * takes array of full paths to medias
     * zips them, adds art and m3u, and sends them
     *
     * Answers 404 when nothing could be added, which is what a withdrawn release or a missing file leaves behind.
     *
     * @param string $name name of the zip file to be created
     * @param array{total_size: int, files: iterable<iterable<string>>} $files array of full paths to medias to zip, built by getMediaFiles()
     * @param bool $flat_path put the files into a single folder
     */
    public function zip(
        ResponseInterface $response,
        string $name,
        array $files,
        bool $flat_path,
    ): ResponseInterface;
}
