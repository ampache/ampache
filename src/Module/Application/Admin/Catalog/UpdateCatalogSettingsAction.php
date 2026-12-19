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

namespace Ampache\Module\Application\Admin\Catalog;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Catalog\Catalog_remote;
use Ampache\Module\Catalog\CatalogTypeEnum;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\CatalogRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class UpdateCatalogSettingsAction extends AbstractCatalogAction
{
    public const string REQUEST_KEY = 'update_catalog_settings';

    private readonly UiInterface $ui;

    public function __construct(
        UiInterface $ui,
        private readonly ConfigContainerInterface $configContainer,
        private readonly CatalogRepositoryInterface $catalogRepository,
    ) {
        parent::__construct($ui);
        $this->ui = $ui;
    }

    /**
     * @param int[] $catalogIds
     */
    protected function handle(
        ServerRequestInterface $request,
        array $catalogIds,
    ): ?ResponseInterface {
        if ($this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::DEMO_MODE)) {
            return null;
        }

        $data = (array) $request->getParsedBody();
        if (
            $data === []
            || (!isset($data['catalog_id']) || !isset($data['name']) || !isset($data['rename_pattern']) || !isset($data['sort_pattern']))
        ) {
            return null;
        }

        Catalog::update_settings([
            'name' => (string) $data['name'],
            'rename_pattern' => (string) $data['rename_pattern'],
            'sort_pattern' => (string) $data['sort_pattern'],
            'catalog_id' => (int) $data['catalog_id'],
        ]);

        // a remote catalog also takes the account it logs in with; a blank password keeps the stored one
        $catalog = Catalog::create_from_id((int) $data['catalog_id']);
        if ($catalog instanceof Catalog_remote) {
            $username = trim((string) ($data['username'] ?? ''));
            if ($username !== '') {
                $this->catalogRepository->updateSubTypeValue(CatalogTypeEnum::REMOTE, $catalog->getId(), 'username', $username);
            }

            $password = (string) ($data['password'] ?? '');
            if ($password !== '') {
                $this->catalogRepository->updateSubTypeValue(CatalogTypeEnum::REMOTE, $catalog->getId(), 'password', hash('sha256', $password));
            }
        }

        $url   = sprintf('%s/catalog.php', $this->configContainer->getWebPath('/admin'));
        $title = T_('No Problem');
        $body  = T_('The Catalog has been updated');

        $this->ui->showConfirmation($title, $body, $url);

        return null;
    }
}
