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

namespace Ampache\Plugin;

use Ahc\Cli\Input\Command;

interface PluginCliInterface extends AmpachePluginInterface
{
    /**
     * get_cli_commands
     * This lists the `bin/cli` commands of the plugin, which are named `plugin:<plugin name>:<action>` and only exist while it is installed
     * A command is either built right here, or named by class for the container to build with its own services
     *
     * @return list<Command|class-string<Command>>
     */
    public function get_cli_commands(): array;
}
