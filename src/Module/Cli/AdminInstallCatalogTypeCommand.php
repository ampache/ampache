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

namespace Ampache\Module\Cli;

use Ahc\Cli\Application;
use Ahc\Cli\Input\Command;
use Ampache\Module\System\Plugin\PluginManagerInterface;
use Override;

final class AdminInstallCatalogTypeCommand extends Command
{
    public function __construct(
        private readonly PluginManagerInterface $pluginManager,
    ) {
        parent::__construct('admin:installCatalogType', T_('Install a catalog type'));

        $this
            ->argument('<type>', T_('Catalog Type') . " ('local', 'remote', 'subsonic', 'beets', 'beetsremote', 'Seafile', 'dropbox')")
            ->usage('<bold>  admin:installCatalogType subsonic</end> <comment> ## ' . T_('Enable the subsonic catalog type') . '</end><eol/>');
    }

    public function execute(
        string $type,
    ): int {
        if (!$this->app() instanceof Application) {
            return 1;
        }

        $interactor = $this->io();

        if ($this->pluginManager->installCatalogType($type)) {
            $interactor->ok(sprintf(T_('%s has been enabled'), $type), true);
        } else {
            $interactor->error(sprintf('%s: %s', T_('Failed to enable the Catalog module'), $type), true);

            return 1;
        }

        return 0;
    }

    #[Override]
    protected function defaults(): self
    {
        $this->option('-h, --help', T_('Help'))->on($this->showHelp(...));

        $this->onExit(static fn($exitCode = 0) => exit($exitCode));

        return $this;
    }
}
