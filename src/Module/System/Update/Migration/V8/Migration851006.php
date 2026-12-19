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

use Ampache\Module\System\Update\Migration\AbstractMigration;

/**
 * Trims the spaces old forms left around user fields, and drops the websites that are no address.
 */
final class Migration851006 extends AbstractMigration
{
    protected array $changelog = ['Trim the spaces around user names, emails, websites, states and cities, and drop the websites that are no address'];

    public function migrate(): void
    {
        foreach (['fullname', 'email', 'website', 'state', 'city'] as $column) {
            $this->updateDatabase(sprintf("UPDATE `user` SET `%1\$s` = TRIM(`%1\$s`) WHERE `%1\$s` LIKE ' %%' OR `%1\$s` LIKE '%% ';", $column));
        }

        // a name that would collide with another account once trimmed is left for an admin to rename
        $this->updateDatabase("UPDATE `user` SET `username` = TRIM(`username`) WHERE (`username` LIKE ' %' OR `username` LIKE '% ') AND NOT EXISTS (SELECT 1 FROM (SELECT `id`, `username` FROM `user`) AS `taken` WHERE `taken`.`id` <> `user`.`id` AND `taken`.`username` = TRIM(`user`.`username`));");
        foreach (['playlist', 'search', 'collection'] as $table) {
            $this->updateDatabase(sprintf('UPDATE `%1$s` INNER JOIN `user` ON `user`.`id` = `%1$s`.`user` SET `%1$s`.`username` = `user`.`username` WHERE BINARY `%1$s`.`username` <> BINARY `user`.`username`;', $table));
        }

        foreach (['session', 'session_remember'] as $table) {
            $this->updateDatabase(sprintf("UPDATE `%1\$s` SET `username` = TRIM(`username`) WHERE `username` LIKE ' %%' OR `username` LIKE '%% ';", $table));
        }

        // a bare domain gets its scheme; anything else that is no address goes, as saving the account already does
        $this->updateDatabase("UPDATE `user` SET `website` = CONCAT('http://', `website`) WHERE `website` REGEXP '^[[:alnum:]][[:alnum:].-]*[.][[:alpha:]]{2,}(/[^[:space:]]*)?$';");
        $this->updateDatabase("UPDATE `user` SET `website` = NULL WHERE `website` = '' OR `website` NOT REGEXP '^[[:alpha:]][[:alnum:]+.-]*://[^[:space:]]+$';");
    }
}
