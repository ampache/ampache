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

use Ampache\Gui\Preferences\PreferenceHelpCatalog;
use Ampache\Gui\View\AbstractView;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\Rights\Right;
use Ampache\Module\Authorization\Rights\RightCategoryEnum;
use Ampache\Module\Authorization\Rights\RightRoleEnum;
use Ampache\Module\Authorization\Rights\RightsEvaluator;
use Ampache\Module\Authorization\Rights\RightsMatrix;
use Ampache\Repository\Model\User;
use Override;

/**
 * The rights matrix, one tab per category: every column, or the one of a given account with what it lacks
 *
 * The generated documentation, the admin page and the account page all go through it, so they cannot disagree.
 */
final class RightsView extends AbstractView
{
    /**
     * @param array<string, string> $values the settings the conditions are read against
     * @param bool $localValues whether those are this server's values rather than the shipped ones
     * @param ?User $user the account whose rights are shown in its own column, null for every column
     * @param ?string $viewAs the account an admin views the page as, empty for none; null off the admin page
     */
    public function __construct(
        private readonly RightsMatrix $rightsMatrix,
        private readonly RightsEvaluator $rightsEvaluator,
        private readonly PreferenceHelpCatalog $preferenceHelpCatalog,
        private readonly array $values,
        private readonly bool $localValues,
        private readonly ?User $user = null,
        private readonly ?string $viewAs = null,
    ) {}

    /**
     * A cell as the settings it needs, one per line with whether it holds, and whether the cell holds as a whole
     *
     * @return array{text: string, holds: bool, needs: string, conditions: list<array{key: string, title: string, test: string, holds: bool}>}
     */
    public function describeCell(Right $right, RightRoleEnum $role): array
    {
        $cell = $right->cell($role);
        if (is_bool($cell)) {
            $text = '✗';
            if ($cell) {
                $text = '✓';
            }

            return ['text' => $text, 'holds' => $cell, 'needs' => '', 'conditions' => []];
        }

        $conditions = [];
        $lines      = [];
        foreach ($cell as $condition) {
            $described    = $this->describeCondition($condition);
            $conditions[] = $described;
            $lines[]      = '`' . $described['key'] . '` ' . $described['test'];
        }

        // every setting listed is needed, which a bare list does not say
        $needs = T_('Needs');
        if (count($conditions) > 1) {
            $needs = T_('Needs all of');
        }

        return [
            'text' => $needs . ': ' . implode(', ', $lines),
            'holds' => $this->rightsEvaluator->refusal($right, $role, $this->values) === null,
            'needs' => $needs,
            'conditions' => $conditions,
        ];
    }

    /**
     * @return list<RightCategoryEnum>
     */
    public function getCategories(): array
    {
        return $this->rightsMatrix->categories();
    }

    /**
     * The rows of a tab: the entry points of one action share a row while they behave the same
     *
     * @return list<array{right: Right, entries: string, inactive: bool, guards: list<string>, interface: list<string>}>
     */
    public function getRows(RightCategoryEnum $category): array
    {
        /** @var array<string, array{right: Right, entries: list<string>, guards: list<string>, interface: list<string>, inactive: bool}> $merged */
        $merged = [];
        foreach ($this->rightsMatrix->byCategory($category) as $right) {
            // the help, the switch and the missing test go into the key since a row shows each of them once
            $inactive = $this->isEntryOff($right->entry);
            $key      = $right->id . '|' . serialize($right->cells) . '|' . $right->help . '|' . $right->untested . '|' . (int) $inactive;
            if (!array_key_exists($key, $merged)) {
                $merged[$key] = ['right' => $right, 'entries' => [], 'guards' => [], 'interface' => [], 'inactive' => $inactive];
            }

            $merged[$key]['entries'][] = $right->entryLabel();
            $merged[$key]['guards']    = [...$merged[$key]['guards'], ...$right->guards];
            $merged[$key]['interface'] = [...$merged[$key]['interface'], ...$right->interface];
        }

        $short = static fn(array $methods): array => array_map(
            static fn(string $method): string => substr($method, strlen('Ampache\\')),
            array_values(array_unique($methods))
        );

        $rows = [];
        foreach ($merged as $row) {
            $rows[] = [
                'right' => $row['right'],
                'entries' => implode(', ', $row['entries']),
                'inactive' => $row['inactive'],
                'guards' => $short($row['guards']),
                'interface' => $short($row['interface']),
            ];
        }

        return $rows;
    }

    /**
     * Every setting a condition reads, with its value and the help the preference pages show for it
     *
     * @return list<array{name: string, description: string, value: string, help: string}>
     */
    public function getSettings(): array
    {
        $settings = [];
        foreach ($this->rightsMatrix->settings() as $setting) {
            $settings[] = [
                'name' => $setting,
                'description' => $this->rightsEvaluator->describe($setting),
                'value' => $this->describeValue($setting, $this->values[$setting] ?? ''),
                'help' => $this->preferenceHelpCatalog->find($setting)->text ?? '',
            ];
        }

        return $settings;
    }

    public function getSettingsTitle(): string
    {
        if ($this->localValues) {
            return T_('Settings, as set on this server');
        }

        return T_('Settings, as a new install ships them');
    }

    /**
     * That the matrix is the intended rule, and on a page of the app who it is about and the column they fall in
     *
     * The generated documentation says the first in its own introduction.
     */
    public function getSummary(): ?string
    {
        if (!$this->localValues) {
            return null;
        }

        $intended = T_('This matrix states the intended rights; a failing probe test marks where Ampache does not enforce them yet.');
        if (!$this->user instanceof User) {
            return $intended;
        }

        $format = T_('You are %1$s, with the rights of: %2$s (access level %3$d)');
        if ($this->viewAs !== null) {
            $format = T_('%1$s has the rights of: %2$s (access level %3$d)');
        }

        $role = RightRoleEnum::fromUser($this->user)->label();
        $who  = sprintf($format, $this->user->username, $role, $this->user->access);
        // with authentication off, a visitor is the system account and has no name worth printing
        if ($this->user->getId() < 1) {
            $who = sprintf(T_('You are not signed in, with the rights of: %1$s (access level %2$d)'), $role, $this->user->access);
        }

        return $who . '. ' . $intended;
    }

    public function getViewAs(): ?string
    {
        return $this->viewAs;
    }

    /**
     * The generated documentation names the guards and what no test checks; the pages of the app keep to the rights
     */
    public function isDocumentation(): bool
    {
        return !$this->localValues;
    }

    /**
     * Whether this server, or the account shown, has switched the entry point off; the documentation never says so
     */
    public function isEntryOff(string $entry): bool
    {
        if (!$this->localValues || !array_key_exists($entry, RightsMatrix::ENTRY_SWITCHES)) {
            return false;
        }

        return array_all(
            RightsMatrix::ENTRY_SWITCHES[$entry],
            fn(string $setting): bool => ($this->values[$setting] ?? '') !== '1'
        );
    }

    /**
     * Whether every column is shown rather than the one of an account
     */
    public function isMatrix(): bool
    {
        return !$this->user instanceof User;
    }

    /**
     * Whether the account holds the right and, when not, what it lacks; a user is told when it holds on uploads only
     *
     * @return array{allowed: bool, text: string}
     */
    public function verdict(Right $right): array
    {
        if ($this->isEntryOff($right->entry)) {
            return ['allowed' => false, 'text' => sprintf(T_('Disabled: %s'), $right->entryLabel())];
        }

        $role    = RightRoleEnum::fromUser($this->user);
        $refusal = $this->rightsEvaluator->refusal($right, $role, $this->values);
        if ($refusal === null) {
            return ['allowed' => true, 'text' => ''];
        }

        if ($role === RightRoleEnum::USER && $this->rightsEvaluator->refusal($right, RightRoleEnum::OWNER, $this->values) === null) {
            return ['allowed' => true, 'text' => T_('On what you uploaded')];
        }

        return ['allowed' => false, 'text' => $refusal];
    }

    #[Override]
    protected function templateFile(): string
    {
        return $this->findTemplate('rights/rights.phtml');
    }

    /**
     * The key a reader can search for, the name they know in the tooltip, and the test in words
     *
     * @param array{0: string, 1: string, 2?: string} $condition
     * @return array{key: string, title: string, test: string, holds: bool}
     */
    private function describeCondition(array $condition): array
    {
        $test = '= ' . T_('On');
        if (Right::isLevel($condition)) {
            $test = '≤ ' . AccessLevelEnum::from((int) ($condition[2] ?? 0))->toDescription();
        }

        if ($condition[1] === Right::LEVEL_AT_MOST_OR_ZERO) {
            $test .= ' ' . T_('(everybody at 0)');
        }

        return [
            'key' => RightsEvaluator::settingKey($condition[0]),
            'title' => $this->rightsEvaluator->describe($condition[0]),
            'test' => $test,
            'holds' => $this->rightsEvaluator->holds($condition, $this->values),
        ];
    }

    /**
     * A setting value as the preference pages would show it: on or off, or a level by its name
     */
    private function describeValue(string $setting, string $value): string
    {
        $operators = $this->rightsMatrix->levelSettings()[$setting] ?? [];
        if ($operators === []) {
            if ($value === '1') {
                return T_('On');
            }

            return T_('Off');
        }

        $level = AccessLevelEnum::fromTextual($value);
        if (is_numeric($value)) {
            $level = AccessLevelEnum::tryFrom((int) $value) ?? AccessLevelEnum::DEFAULT;
        }

        if ($level === AccessLevelEnum::DEFAULT) {
            // a setting some guards read as everybody at 0 and others as nobody is left at its number
            $text = '0';
            if (!in_array(Right::LEVEL_AT_MOST_OR_ZERO, $operators, true)) {
                $text = T_('Nobody');
            }

            if (!in_array(Right::LEVEL_AT_MOST, $operators, true)) {
                $text = T_('Everybody');
            }

            return $text;
        }

        return sprintf('%s (%d)', $level->toDescription(), $level->value);
    }
}
