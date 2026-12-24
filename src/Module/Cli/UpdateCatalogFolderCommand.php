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

use Ahc\Cli\Input\Command;
use Ampache\Module\Catalog\Update\UpdateSingleCatalogFolderInterface;
use Override;

final class UpdateCatalogFolderCommand extends Command
{
    public function __construct(
        private readonly UpdateSingleCatalogFolderInterface $updateSingleCatalogFolder,
    ) {
        parent::__construct('run:updateCatalogFolder', T_('Perform catalog actions for a single folder'));

        $this
            ->option('-c|--cleanup', T_('Removes missing files from the database'), 'boolval', false)
            ->option('-e|--verify', T_('Reads your files and updates the database to match changes'), 'boolval', false)
            ->option('-a|--add', T_('Adds new media files to the database'), 'boolval', false)
            ->option('-g|--art', T_('Gathers media Art'), 'boolval', false)
            ->option('-m|--move', T_('Move file in the database to a new location'), 'strval')
            ->option('-k|--skip-garbage', T_('Skip the garbage collection that follows an update'), 'boolval', false)
            ->option('-s|--scan', T_('Scan Local Catalog folders for folder browsing'), 'boolval', false)
            ->argument('<catalogName>', T_('Catalog Name'))
            ->argument('<folderPath>', T_('Path'))
            /* HINT: filename (/tmp/some-file.mp3) OR folder path (/tmp/Artist/Album) */
            ->usage('<bold>  run:updateCatalogFolder some-catalog /tmp/Artist/Album -e</end> <comment> ## ' . sprintf(T_('Update %s in the catalog `some-catalog`'), '/tmp/Artist/Album') . '<eol/>');
    }

    public function execute(
        string $catalogName,
        string $folderPath,
    ): int {
        $values = $this->values();

        $interactor = $this->io();

        if (
            ($values['move'] != null)
            && (
                $values['verify']
                || $values['add']
                || $values['cleanup']
                || $values['art']
                || $values['scan']
            )
        ) {
            $interactor->error(
                "\n" . T_('Move (-m|--move) cannot be used with other options enabled'),
                true
            );

            return 1;
        }

        $this->updateSingleCatalogFolder->update(
            $this->io(),
            $catalogName,
            $folderPath,
            $values['verify'],
            $values['add'],
            $values['cleanup'],
            $values['art'],
            $values['scan'],
            $values['move'],
            !empty($values['skipGarbage'])
        );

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
