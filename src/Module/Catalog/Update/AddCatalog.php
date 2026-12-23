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

namespace Ampache\Module\Catalog\Update;

use Ahc\Cli\IO\Interactor;
use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Catalog\Catalog;
use Ampache\Repository\CatalogFilterRepositoryInterface;

final class AddCatalog extends AbstractCatalogUpdater implements AddCatalogInterface
{
    public function __construct(
        private readonly ConfigContainerInterface $configContainer,
        private readonly CatalogFilterRepositoryInterface $catalogFilterRepository,
    ) {}

    public function add(
        Interactor $interactor,
        string $catalogName,
        string $catalogPath,
        string $catalogType,
        string $mediaType,
        string $filePattern,
        string $folderPattern,
    ): bool {
        if ($this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::DEMO_MODE)) {
            return false;
        }

        ob_end_flush();
        $data = [
            'name' => $catalogName,
            'path' => $catalogPath,
            'type' => $catalogType,
            'gather_media' => $mediaType,
            'rename_pattern' => $filePattern,
            'sort_pattern' => $folderPattern,
        ];
        $catalog_id = Catalog::create($data);

        if ($catalog_id === 0) {
            $buffer = ob_get_contents();

            ob_end_clean();

            $interactor->info(
                $this->cleanBuffer((string) $buffer),
                true
            );
            $interactor->error(
                T_('Failed to create the catalog, check the debug logs'),
                true
            );

            return false;
        }

        // Add catalog to filter table
        $this->catalogFilterRepository->addCatalogToGroups($catalog_id);

        $buffer = ob_get_contents();

        ob_end_clean();

        $interactor->info(
            $this->cleanBuffer((string) $buffer),
            true
        );
        $interactor->info(
            T_('Catalog created'),
            true
        );

        return true;
    }
}
