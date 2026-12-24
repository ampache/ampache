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
 */

namespace Ampache\Module\Metadata;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Database\Exception\DatabaseException;
use Ampache\Repository\MetadataFieldRepositoryInterface;
use Ampache\Repository\MetadataRepositoryInterface;
use Ampache\Repository\Model\Metadata;
use Ampache\Repository\Model\MetadataField;
use ArrayIterator;
use Traversable;

/**
 * Manages the access to metadata related data
 */
final class MetadataManager implements MetadataManagerInterface
{
    /**
     * Cache variable for disabled metadata field names
     * @var null|list<string>
     */
    private ?array $disabledMetadataFields = null;

    public function __construct(
        private readonly MetadataRepositoryInterface $metadataRepository,
        private readonly MetadataFieldRepositoryInterface $metadataFieldRepository,
        private readonly ConfigContainerInterface $configContainer,
    ) {}

    /**
     * Adds a new metadata item
     */
    public function addMetadata(
        MetadataEnabledInterface $item,
        string $name,
        string $data,
    ): void {
        $raw  = $data;
        $data = $this->decodeData($raw);
        if ($data === null) {
            debug_event(self::class, sprintf('Skipped undecodable metadata "%s": %s', $name, bin2hex(substr($raw, 0, 64))), 4);

            return;
        }

        $metadata = $this->metadataRepository->prototype()
            ->setField($this->getOrCreateField($name))
            ->setObjectId($item->getId())
            ->setType($item->getMetadataItemType())
            ->setData($data);

        $metadata->save();
    }

    /**
     * Cleans up metadata-related database tables
     */
    public function collectGarbage(): void
    {
        $this->metadataRepository->collectGarbage();
        $this->metadataFieldRepository->collectGarbage();
    }

    /**
     * Deletes a metadata-item
     */
    public function deleteMetadata(Metadata $metadata): void
    {
        $this->metadataRepository->remove($metadata);
    }

    /**
     * Return all disabled Metadata field names
     *
     * @return list<string>
     */
    public function getDisabledMetadataFields(): array
    {
        if ($this->disabledMetadataFields === null) {
            $disabledFieldNames = [];

            // search field-name by database-primary keys
            $ids = explode(',', (string) $this->configContainer->get(ConfigurationKeyEnum::DISABLED_CUSTOM_METADATA_FIELDS));
            foreach ($ids as $fieldId) {
                $field = $this->metadataFieldRepository->findById((int) $fieldId);
                if ($field instanceof MetadataField) {
                    $disabledFieldNames[] = $field->getName();
                }
            }

            // add field-names from config
            $this->disabledMetadataFields = array_merge(
                $disabledFieldNames,
                explode(',', (string) $this->configContainer->get(ConfigurationKeyEnum::DISABLED_CUSTOM_METADATA_FIELDS_INPUT))
            );
        }

        return $this->disabledMetadataFields;
    }

    /**
     * Returns the metadata for the given item
     *
     * Will return an empty iterator if custom metadata is disabled
     *
     * @return Traversable<Metadata>
     */
    public function getMetadata(
        MetadataEnabledInterface $item,
    ): Traversable {
        if (!$this->isCustomMetadataEnabled()) {
            return new ArrayIterator();
        }

        return $this->metadataRepository->findByObjectIdAndType($item->getId(), $item->getMetadataItemType());
    }

    /**
     * Returns `true` if custom metadata is enabled
     */
    public function isCustomMetadataEnabled(): bool
    {
        return $this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::ENABLE_CUSTOM_METADATA);
    }

    /**
     * @throws DatabaseException
     */
    public function updateOrAddMetadata(
        MetadataEnabledInterface $item,
        string $name,
        string $data,
    ): void {
        $raw  = $data;
        $data = $this->decodeData($raw);
        if ($data === null) {
            debug_event(self::class, sprintf('Skipped undecodable metadata "%s": %s', $name, bin2hex(substr($raw, 0, 64))), 4);

            return;
        }

        $field = $this->getOrCreateField($name);

        $metadata = $this->metadataRepository->findByObjectIdAndFieldAndType($item->getId(), $field, $item->getMetadataItemType());
        if ($metadata instanceof Metadata) {
            $metadata->setData($data);
            $metadata->save();
        } else {
            $this->addMetadata($item, $name, $data);
        }
    }

    /**
     * Returns the data as utf8, or null when it is binary that cannot be decoded into text
     */
    private function decodeData(string $data): ?string
    {
        if (mb_check_encoding($data, 'UTF-8')) {
            return preg_match('/[^\P{Cc}\t\r\n]/u', $data) === 1 ? null : $data;
        }

        // a UTF-16 byte order mark means an untranscoded text frame
        $encoding = match (substr($data, 0, 2)) {
            "\xFE\xFF" => 'UTF-16BE',
            "\xFF\xFE" => 'UTF-16LE',
            default => null,
        };
        if ($encoding === null || !mb_check_encoding($data, $encoding)) {
            return null;
        }

        $decoded = mb_convert_encoding(substr($data, 2), 'UTF-8', $encoding);

        // reject results holding control characters or unassigned code points, which is binary and not text
        if (preg_match('/[^\P{C}\t\r\n]/u', $decoded) === 1) {
            return null;
        }

        return trim($decoded, "\0");
    }

    private function getOrCreateField(string $name): MetadataField
    {
        $field = $this->metadataFieldRepository->findByName($name);
        if (!$field instanceof MetadataField) {
            $field = $this->metadataFieldRepository->prototype();
            $field->setName($name);
            $field->save();
        }

        return $field;
    }
}
