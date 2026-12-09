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

// composer rights:docs -- needs neither a config file nor a database, so a release or CI run can call it

use Ampache\Config\ConfigContainer;
use Ampache\Gui\Preferences\PreferenceHelpCatalog;
use Ampache\Module\Authorization\Rights\RightsDocumentation;
use Ampache\Module\Authorization\Rights\RightsEvaluator;
use Ampache\Module\Authorization\Rights\RightsMatrix;
use Gettext\Translator;
use Gettext\TranslatorFunctions;

require __DIR__ . '/../../../vendor/autoload.php';
require_once __DIR__ . '/../../../src/Config/functions.php';

// the documentation ships in English, whatever the machine running this speaks
TranslatorFunctions::register(new Translator());

$matrix  = new RightsMatrix();
$written = new RightsDocumentation($matrix, new RightsEvaluator(new ConfigContainer([]), $matrix), new PreferenceHelpCatalog())->write();

$message = "docs/RIGHTS.md and docs/rights.html are up to date\n";
if ($written !== []) {
    $message = 'Wrote docs/' . implode(', docs/', $written) . "\n";
}

echo $message;
