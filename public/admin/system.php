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

use Ampache\Module\Application\Admin\System\ClearCacheAction;
use Ampache\Module\Application\Admin\System\GenerateConfigAction;
use Ampache\Module\Application\Admin\System\ResetDbCharsetAction;
use Ampache\Module\Application\Admin\System\ShowClearCacheAction;
use Ampache\Module\Application\Admin\System\ShowDebugAction;
use Ampache\Module\Application\Admin\System\ShowResetDbCharsetAction;
use Ampache\Module\Application\Admin\System\ShowRightsAction;
use Ampache\Module\Application\Admin\System\WriteConfigAction;
use Ampache\Module\Application\ApplicationRunner;
use Nyholm\Psr7Server\ServerRequestCreatorInterface;
use Psr\Container\ContainerInterface;

/** @var ContainerInterface $dic */
$dic = require __DIR__ . '/../../src/Config/Init.php';

$dic->get(ApplicationRunner::class)->run(
    $dic->get(ServerRequestCreatorInterface::class)->fromGlobals(),
    [
        GenerateConfigAction::REQUEST_KEY => GenerateConfigAction::class,
        WriteConfigAction::REQUEST_KEY => WriteConfigAction::class,
        ResetDbCharsetAction::REQUEST_KEY => ResetDbCharsetAction::class,
        ShowResetDbCharsetAction::REQUEST_KEY => ShowResetDbCharsetAction::class,
        ShowDebugAction::REQUEST_KEY => ShowDebugAction::class,
        ClearCacheAction::REQUEST_KEY => ClearCacheAction::class,
        ShowClearCacheAction::REQUEST_KEY => ShowClearCacheAction::class,
        ShowRightsAction::REQUEST_KEY => ShowRightsAction::class,
    ],
    ShowDebugAction::REQUEST_KEY
);
