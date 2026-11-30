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

namespace Ampache\Module\System\Update\Migration\V8;

use Ampache\Module\Art\Art;
use Ampache\Module\System\Core;
use Ampache\Module\System\Dba;
use Ampache\Module\System\Update\Migration\AbstractMigration;

/**
 * Art inserted before 8.0 kept the mime its source claimed, such as the bare 'PNG' of a file tag, which
 * getID3 refuses when embedding the art in a file and browsers get as a broken Content-Type
 */
final class Migration850006 extends AbstractMigration
{
    protected array $changelog = ['Fix art stored with a bare mime such as `PNG` from the image itself'];

    public function migrate(): void
    {
        $db_results = Dba::read("SELECT `id`, `image`, `mime`, `size`, `object_type`, `object_id`, `kind` FROM `image` WHERE `mime` IS NULL OR `mime` NOT LIKE 'image/%';");
        while ($row = Dba::fetch_assoc($db_results)) {
            $mime = (string) ($row['mime'] ?? '');
            // art on disk is named after its mime, so the file follows the row
            $dir  = Art::get_dir_on_disk((string) $row['object_type'], (int) $row['object_id'], (string) $row['size'], (string) $row['kind']);
            $file = $dir . 'art-' . $row['size'] . '.';
            $raw  = (string) ($row['image'] ?? '');
            if ($raw === '' && $dir && Core::is_readable($file . Art::extension($mime))) {
                $raw = (string) file_get_contents($file . Art::extension($mime));
            }

            $realMime = Core::image_mime($raw);
            if ($realMime === null) {
                continue;
            }

            if ($dir && Core::is_readable($file . Art::extension($mime))) {
                rename($file . Art::extension($mime), $file . Art::extension($realMime));
            }

            $this->updateDatabase("UPDATE `image` SET `mime` = ? WHERE `id` = ?;", [$realMime, $row['id']]);
        }
    }
}
