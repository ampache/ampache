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

namespace Ampache\Module\Api\Method;

use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Reading the user a method is asked about, from `filter` or from its `username` alias.
 */
trait UserParameterTrait
{
    /**
     * API8 reads `filter` first, so the id in a REST path wins, and `username` is always a name even when it is all digits.
     * API6 and older read `filter` first as well, and treat a numeric value as an id.
     *
     * @param array<string, mixed> $input
     * @return null|array{value: string, byName: bool}
     */
    private function userParameter(array $input, int $apiVersion): ?array
    {
        if ($apiVersion === 8) {
            if (isset($input['filter'])) {
                return ['value' => (string) $input['filter'], 'byName' => false];
            }

            return isset($input['username'])
                ? ['value' => (string) $input['username'], 'byName' => true]
                : null;
        }

        $value = $input['filter'] ?? $input['username'] ?? null;

        return ($value === null)
            ? null
            : ['value' => (string) $value, 'byName' => false];
    }

    /**
     * The parameter an API8 caller named the user with, which is what an error about that user reports
     *
     * @param array{value: string, byName: bool} $parameter
     */
    private function userParameterName(array $parameter): string
    {
        $name = 'filter';
        if ($parameter['byName']) {
            $name = 'username';
        }

        return $name;
    }

    /**
     * API8 refuses what the caller may not do to this user against the parameter that asked for it
     */
    private function writeAccessDenied(
        ResponseInterface $response,
        ApiOutputInterface $output,
        int $apiVersion,
        string $type,
    ): ResponseInterface {
        $response->getBody()->write(
            $output->error(
                $apiVersion,
                ErrorCodeEnum::FAILED_ACCESS_CHECK,
                'Access Denied',
                static::ACTION,
                $type
            )
        );

        return $response;
    }

    /**
     * API6 and older answer every refusal about a user this way, API8 a refused value or a failed change,
     * against the parameter `$type` it names
     */
    private function writeBadRequest(
        ResponseInterface $response,
        ApiOutputInterface $output,
        int $apiVersion,
        string $value,
        string $type = 'system',
    ): ResponseInterface {
        $errorType = 'system';
        if ($apiVersion === 8) {
            $errorType = $type;
        }

        $response->getBody()->write(
            $output->error(
                $apiVersion,
                ErrorCodeEnum::BAD_REQUEST,
                sprintf('Bad Request: %s', $value),
                static::ACTION,
                $errorType
            )
        );

        return $response;
    }

    /**
     * A missing user is not found, reported against the parameter that named them in API8
     *
     * @param array{value: string, byName: bool} $parameter
     */
    private function writeUserNotFound(
        ResponseInterface $response,
        ApiOutputInterface $output,
        int $apiVersion,
        array $parameter,
    ): ResponseInterface {
        $errorType = 'username';
        if ($apiVersion === 8) {
            $errorType = $this->userParameterName($parameter);
        }

        $response->getBody()->write(
            $output->error(
                $apiVersion,
                ErrorCodeEnum::NOT_FOUND,
                sprintf('Not Found: %s', $parameter['value']),
                static::ACTION,
                $errorType
            )
        );

        return $response;
    }
}
