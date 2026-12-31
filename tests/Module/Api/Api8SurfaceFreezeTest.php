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

namespace Ampache\Module\Api;

use Ampache\MockeryTestCase;

/**
 * Freezes the API8 surface: a response field, a parameter or a method may be added, never removed, retyped or made required.
 * Run with AMPACHE_UPDATE_API_FREEZE=1 to rewrite the baseline after a change that is allowed to break (a new API version).
 */
class Api8SurfaceFreezeTest extends MockeryTestCase
{
    private const string BASELINE = __DIR__ . '/../../Fixtures/Api/api8-surface.json';

    /** @var array<string, mixed>|null */
    private ?array $spec = null;

    public function testTheSurfaceOnlyGrows(): void
    {
        $current = $this->surface();

        if (getenv('AMPACHE_UPDATE_API_FREEZE') === '1') {
            file_put_contents(self::BASELINE, json_encode($current, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        }

        $baseline = json_decode((string) file_get_contents(self::BASELINE), true, flags: JSON_THROW_ON_ERROR);
        $broken   = [];

        foreach ($baseline['fields'] as $key => $signature) {
            if (!array_key_exists($key, $current['fields'])) {
                $broken[] = 'removed field ' . $key;
            } elseif ($current['fields'][$key] !== $signature) {
                $broken[] = 'retyped field ' . $key . ': ' . $signature . ' -> ' . $current['fields'][$key];
            }
        }

        foreach ($baseline['parameters'] as $key => $signature) {
            if (!array_key_exists($key, $current['parameters'])) {
                $broken[] = 'removed parameter ' . $key;
            } elseif ($current['parameters'][$key] !== $signature) {
                $broken[] = 'changed parameter ' . $key . ': ' . $signature . ' -> ' . $current['parameters'][$key];
            }
        }

        foreach ($baseline['responses'] as $key => $signature) {
            if (($current['responses'][$key] ?? null) !== $signature) {
                $broken[] = 'changed response ' . $key . ': ' . $signature . ' -> ' . ($current['responses'][$key] ?? 'gone');
            }
        }

        foreach (array_diff_key($current['parameters'], $baseline['parameters']) as $key => $signature) {
            if (str_starts_with($signature, 'required')) {
                $broken[] = 'new required parameter ' . $key;
            }
        }

        self::assertSame([], $broken, 'API8 only grows; a deliberate break needs AMPACHE_UPDATE_API_FREEZE=1 and a new API version');
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, string> $fields
     */
    private function collect(array $schema, string $path, array &$fields): void
    {
        foreach ($schema['allOf'] ?? [] as $part) {
            $this->collect($part, $path, $fields);
        }
        foreach ($schema['properties'] ?? [] as $name => $property) {
            $fields[$path . '.' . $name] = $this->signature($property);
            if (isset($property['properties'])) {
                $this->collect($property, $path . '.' . $name, $fields);
            }
            if (isset($property['items']['properties'])) {
                $this->collect($property['items'], $path . '.' . $name . '[]', $fields);
            }
        }
    }

    /**
     * @param array<string, mixed> $parameter
     * @return array<string, mixed>
     */
    private function resolveParameter(array $parameter): array
    {
        return isset($parameter['$ref'])
            ? $this->spec()['components']['parameters'][basename((string) $parameter['$ref'])]
            : $parameter;
    }

    /**
     * @param array<string, mixed> $node
     */
    private function signature(array $node): string
    {
        if (isset($node['$ref'])) {
            return '#' . basename((string) $node['$ref']);
        }
        foreach (['oneOf', 'anyOf', 'allOf'] as $combinator) {
            if (isset($node[$combinator])) {
                $parts = array_map(fn(array $part): string => $this->signature($part), $node[$combinator]);
                sort($parts);

                return $combinator . '(' . implode('|', $parts) . ')';
            }
        }

        $type = (string) ($node['type'] ?? 'any');
        if ($type === 'array') {
            $type = 'array<' . $this->signature($node['items'] ?? []) . '>';
        }

        return $type . (!empty($node['nullable']) ? '?' : '') . (isset($node['format']) ? ':' . $node['format'] : '');
    }

    /**
     * @return array<string, mixed>
     */
    private function spec(): array
    {
        if ($this->spec === null) {
            $this->spec = json_decode((string) file_get_contents(__DIR__ . '/../../../docs/openapi.json'), true, flags: JSON_THROW_ON_ERROR);
        }

        return $this->spec;
    }

    /**
     * @return array{fields: array<string, string>, parameters: array<string, string>, responses: array<string, string>}
     */
    private function surface(): array
    {
        $fields = [];
        foreach ($this->spec()['components']['schemas'] as $name => $schema) {
            $this->collect($schema, $name, $fields);
        }

        $parameters = [];
        $responses  = [];
        foreach ($this->spec()['paths'] as $path => $item) {
            foreach ($item as $verb => $operation) {
                if (!is_array($operation) || !isset($operation['responses'])) {
                    continue;
                }
                $key = strtoupper((string) $verb) . ' ' . $path;
                foreach ($operation['parameters'] ?? [] as $parameter) {
                    $parameter                                                            = $this->resolveParameter($parameter);
                    $parameters[$key . ' ' . $parameter['in'] . ':' . $parameter['name']] = (($parameter['required'] ?? false) ? 'required ' : 'optional ') . $this->signature($parameter['schema'] ?? []);
                }
                $schema = $operation['responses']['200']['content']['application/json']['schema'] ?? null;
                if ($schema !== null) {
                    $responses[$key] = $this->signature($schema);
                }
            }
        }

        ksort($fields);
        ksort($parameters);
        ksort($responses);

        return ['fields' => $fields, 'parameters' => $parameters, 'responses' => $responses];
    }
}
