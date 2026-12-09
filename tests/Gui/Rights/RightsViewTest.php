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

namespace Ampache\Gui\Rights;

use Ampache\Config\ConfigContainer;
use Ampache\Gui\Preferences\PreferenceHelpCatalog;
use Ampache\Module\Authorization\Rights\Right;
use Ampache\Module\Authorization\Rights\RightCategoryEnum;
use Ampache\Module\Authorization\Rights\RightRoleEnum;
use Ampache\Module\Authorization\Rights\RightsEvaluator;
use Ampache\Module\Authorization\Rights\RightsMatrix;
use Ampache\Repository\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RightsViewTest extends TestCase
{
    private const array API_OFF = ['api_enable_3' => '0', 'api_enable_4' => '0', 'api_enable_5' => '0', 'api_enable_6' => '0', 'api_enable_8' => '0', 'subsonic_backend' => '1'];

    /**
     * @return iterable<string, array{array<string, string>, bool, string, bool}>
     */
    public static function switchProvider(): iterable
    {
        yield 'every API version off' => [self::API_OFF, true, Right::API, true];
        yield 'one API version left on' => [['api_enable_8' => '1'] + self::API_OFF, true, Right::API, false];
        yield 'Subsonic off' => [['subsonic_backend' => '0'] + self::API_OFF, true, Right::SUBSONIC, true];
        yield 'the web has no switch' => [self::API_OFF, true, Right::WEB, false];
        yield 'the documentation shows no server' => [self::API_OFF, false, Right::API, false];
    }

    public function testACellShowsTheKeyAndTheTooltipItsName(): void
    {
        $cell = $this->createView(['allow_upload' => '1', 'upload_access_level' => '25'] + self::API_OFF, true)->describeCell($this->findRight('upload.send', Right::WEB), RightRoleEnum::USER);

        self::assertSame('Needs all of: `allow_upload` = On, `upload_access_level` ≤ User', $cell['text']);
        self::assertSame(['key' => 'allow_upload', 'title' => 'Allow user uploads', 'test' => '= On', 'holds' => true], $cell['conditions'][0]);
    }

    public function testALevelOpenToEverybodyAtZeroSaysSo(): void
    {
        $view = $this->createView(['config:webplayer_level' => '0', 'localplay_level' => '0'] + self::API_OFF, true);

        self::assertSame('≤ Guest (everybody at 0)', $view->describeCell($this->findRight('playback.stream', Right::WEB), RightRoleEnum::GUEST)['conditions'][1]['test']);

        $values = array_column($view->getSettings(), 'value', 'name');
        self::assertSame('Everybody', $values['config:webplayer_level']);
        self::assertSame('Nobody', $values['localplay_level']);
    }

    public function testALevelReadsAsItsName(): void
    {
        $view = $this->createView(['upload_access_level' => '25', 'config:webplayer_level' => 'guest', 'allow_upload' => '1'] + self::API_OFF, true);

        self::assertSame('≤ User', $view->describeCell($this->findRight('upload.send', Right::WEB), RightRoleEnum::USER)['conditions'][1]['test']);

        $values = array_column($view->getSettings(), 'value', 'name');
        self::assertSame('User (25)', $values['upload_access_level']);
        self::assertSame('Guest (5)', $values['config:webplayer_level']);
        self::assertSame('On', $values['allow_upload']);
        self::assertSame('Off', $values['api_enable_3']);
    }

    public function testAnAccountIsToldItsEntryPointIsSwitchedOff(): void
    {
        $admin         = new User();
        $admin->access = 100;

        $view = $this->createView(['allow_upload' => '1', 'upload_access_level' => '25'] + self::API_OFF, true, $admin);

        self::assertSame(['allowed' => false, 'text' => 'Disabled: API'], $view->verdict($this->findRight('upload.send', Right::API)));
        self::assertTrue($view->verdict($this->findRight('upload.send', Right::WEB))['allowed']);
    }

    public function testAnInactiveEntryPointIsNotMergedWithAnActiveOne(): void
    {
        $inactive = 0;
        foreach ($this->createView(self::API_OFF, true)->getRows(RightCategoryEnum::LIBRARY) as $row) {
            if ($row['inactive']) {
                self::assertSame('API', $row['entries']);
                $inactive++;
            }
        }

        self::assertGreaterThan(0, $inactive);
    }

    #[DataProvider('switchProvider')]
    public function testARowIsGreyedWhileItsEntryPointIsSwitchedOff(array $values, bool $localValues, string $entry, bool $inactive): void
    {
        $view = $this->createView($values, $localValues);

        self::assertSame($inactive, $view->isEntryOff($entry));

        foreach ($view->getRows(RightCategoryEnum::PLAYBACK) as $row) {
            if ($row['right']->entry === $entry) {
                self::assertSame($inactive, $row['inactive']);
            }
        }
    }

    public function testARowNamesTheViewsOfItsInterface(): void
    {
        $matrix = new RightsMatrix();
        $shared = null;
        foreach ($matrix->byCategory(RightCategoryEnum::SHARE) as $right) {
            if ($right->interface !== [] && $right->entry === Right::WEB) {
                $shared = $right;
                break;
            }
        }

        self::assertInstanceOf(Right::class, $shared);
        $named = false;
        foreach ($this->createView([], false)->getRows(RightCategoryEnum::SHARE) as $row) {
            if ($row['right']->key() === $shared->key()) {
                $named = in_array(substr($shared->interface[0], strlen('Ampache\\')), $row['interface'], true);
            }
        }

        self::assertTrue($named);
    }

    public function testOnlyTheDocumentationShowsGuardsAndMissingTests(): void
    {
        self::assertTrue($this->createView([], false)->isDocumentation());
        self::assertFalse($this->createView([], true)->isDocumentation());
    }

    public function testTheAccountPageSaysWhoItIsAbout(): void
    {
        $intended = ' These are the intended rights: until every one is enforced, the server may still allow or refuse some of them differently.';

        $user           = $this->createStub(User::class);
        $user->username = 'alice';
        $user->access   = 75;
        $user->method('getId')->willReturn(3);

        $own    = $this->createView([], true, $user);
        $viewAs = $this->createView([], true, $user, 'alice');

        self::assertSame('You are alice, with the rights of: Catalog Manager (access level 75).' . $intended, $own->getSummary());
        self::assertSame('alice has the rights of: Catalog Manager (access level 75).' . $intended, $viewAs->getSummary());
        self::assertSame(ltrim($intended), $this->createView([], true)->getSummary());
        self::assertNull($this->createView([], false)->getSummary());

        $visitor           = $this->createStub(User::class);
        $visitor->id       = -1;
        $visitor->username = '-1';
        $visitor->access   = 5;
        $visitor->method('getId')->willReturn(-1);

        self::assertSame(
            'You are not signed in, with the rights of: Guest (access level 5).' . $intended,
            $this->createView([], true, $visitor)->getSummary()
        );
    }

    /**
     * @param array<string, string> $values
     */
    private function createView(array $values, bool $localValues, ?User $user = null, ?string $viewAs = null): RightsView
    {
        $matrix = new RightsMatrix();

        return new RightsView(
            $matrix,
            new RightsEvaluator(new ConfigContainer([]), $matrix),
            new PreferenceHelpCatalog(),
            $values,
            $localValues,
            $user,
            $viewAs
        );
    }

    private function findRight(string $id, string $entry): Right
    {
        foreach (new RightsMatrix()->all() as $right) {
            if ($right->id === $id && $right->entry === $entry) {
                return $right;
            }
        }

        self::fail('no row ' . $id . '@' . $entry);
    }
}
