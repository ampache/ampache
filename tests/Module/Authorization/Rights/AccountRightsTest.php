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

namespace Ampache\Module\Authorization\Rights;

use Ampache\Gui\Preferences\PreferenceExporterInterface;
use Ampache\Module\Application\Preferences\ExportPreferencesAction;
use Ampache\Module\Application\Preferences\GrantAction;
use Ampache\Module\Application\Preferences\ShowAction;
use Ampache\Module\Application\Preferences\UpdatePreferencesAction;
use Ampache\Module\Application\Preferences\UpdateUserAction;
use Ampache\Module\Statistics\Stats;
use Ampache\Module\Util\RequestParserInterface;
use Override;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The account rows of the rights matrix against the guards that decide them
 */
class AccountRightsTest extends AbstractRightsProbeTestCase
{
    #[Override]
    protected static function category(): RightCategoryEnum
    {
        return RightCategoryEnum::ACCOUNT;
    }

    #[Override]
    protected static function unprobed(): array
    {
        return [
            'account.quick_connect@web',
            'account.quick_connect@jellyfin',
            'account.lost_password@web',
            'account.lost_password@api',
        ];
    }

    #[Override]
    protected function probes(): array
    {
        return [
            'account.preferences@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->opensThePage(ShowAction::class),
                fn(): bool => $this->reachesTheFormToken(
                    fn(RequestParserInterface $requestParser): mixed => $this->build(UpdatePreferencesAction::class, ['requestParser' => $requestParser])
                        ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
                ),
                fn(): bool => $this->reachesTheFormToken(
                    fn(RequestParserInterface $requestParser): mixed => $this->build(UpdateUserAction::class, ['requestParser' => $requestParser, 'stats' => $this->build(Stats::class)])
                        ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
                ),
                fn(): bool => $this->reachesTheService(
                    PreferenceExporterInterface::class,
                    'export',
                    fn(Stub $exporter): mixed => $this->build(ExportPreferencesAction::class, ['exporter' => $exporter])
                        ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
                )
            ),
            'account.grant@web' => $this->grant(...),
        ];
    }

    /**
     * Whether the callback of the service had its token checked, the last thing asked of an account let through
     */
    private function grant(): bool
    {
        $asked         = false;
        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('verifyFormFromQuery')->willReturnCallback(static function () use (&$asked): bool {
            $asked = true;

            return false;
        });

        return !$this->isLetThrough(
            fn(): ?ResponseInterface => $this->build(GrantAction::class, ['requestParser' => $requestParser])
                ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
        ) && $asked;
    }
}
