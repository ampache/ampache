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

namespace Ampache\Database;

use Ampache\Module\Database\Query\Search;
use Ampache\Module\System\Dba;
use Ampache\Repository\Model\User;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;

/**
 * Runs every rule of every search type with every operator it offers, so a rule whose SQL the schema rejects fails here.
 * It proves the statement is valid, not that the right rows come back; the other search tests assert the results.
 */
class SearchRuleSmokeDatabaseTest extends SearchDatabaseTestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function typeProvider(): array
    {
        $types = [];
        foreach (Search::VALID_TYPES as $type) {
            $types[$type] = [$type];
        }

        return $types;
    }

    #[DataProvider('typeProvider')]
    public function testEveryRuleAndOperatorRuns(string $type): void
    {
        $user = Mockery::mock(User::class);
        $user->shouldReceive('getId')->andReturn(2);

        $search = new Search(0, $type, $user);
        $bases  = $search->get_basetypes();
        $failed = [];
        $ran    = 0;
        foreach ($search->get_rule_types() as $rule) {
            $base = $search->get_rule_type_by_name($rule['name']);
            if ($base === null || !isset($bases[$base])) {
                $failed[] = $rule['name'] . ': no operator list';
                continue;
            }

            $input = match ($base) {
                'text', 'multiple' => 'a',
                'date' => '2020-01-01',
                default => '1',
            };
            foreach ($bases[$base] as $index => $operator) {
                $this->resetError();
                ++$ran;
                try {
                    Search::run([
                        'type' => $type,
                        'operator' => 'and',
                        'rule_1' => $rule['name'],
                        'rule_1_operator' => $index,
                        'rule_1_input' => $input,
                    ], $user);
                } catch (\Throwable $error) {
                    $failed[] = sprintf('%s %s: %s', $rule['name'], $operator['name'], $error->getMessage());
                    continue;
                }

                if (Dba::error() !== '') {
                    $failed[] = sprintf('%s %s: %s', $rule['name'], $operator['name'], Dba::error());
                }
            }
        }

        self::assertGreaterThan(0, $ran, $type . ' offers no rules');
        self::assertSame([], $failed);
    }

    public function testTheDetectorSeesAFailingStatement(): void
    {
        $this->resetError();
        Dba::read('SELECT `nothing` FROM `no_such_table`', [], true);

        self::assertNotSame('', Dba::error());
    }

    private function resetError(): void
    {
        (new ReflectionProperty(Dba::class, '_error'))->setValue(null, '');
    }
}
