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

namespace Ampache\Repository;

use Ampache\Module\Database\DatabaseConnectionInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\PrivateMessageInterface;
use Ampache\Repository\Model\User;
use PDO;

/**
 * Manages database access related to private-message
 *
 * Table: `user_pvmsg`
 */
final readonly class PrivateMessageRepository implements PrivateMessageRepositoryInterface
{
    public const int SUBJECT_MAX_LENGTH = 80;

    public function __construct(
        private ModelFactoryInterface $modelFactory,
        private DatabaseConnectionInterface $connection,
    ) {}

    /**
     * Clear old messages from the subsonic chat message list.
     */
    public function cleanChatMessages(int $days = 30): void
    {
        $this->connection->query(
            sprintf(
                'DELETE FROM `user_pvmsg` WHERE `to_user` = 0 AND `creation_date` <= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL %d day))',
                $days
            )
        );
    }

    /**
     * Creates a private message and returns the id of the newly created object
     */
    public function create(
        ?User $recipient,
        User $sender,
        string $subject,
        string $message,
    ): int {
        $toUserId = 0;

        // the `subject` column holds 80 characters and a longer value is refused outright
        if (mb_strlen($subject) > self::SUBJECT_MAX_LENGTH) {
            $subject = mb_substr($subject, 0, self::SUBJECT_MAX_LENGTH - 1) . '…';
        }

        if ($recipient instanceof User) {
            $toUserId = $recipient->getId();
        }

        $this->connection->query(
            'INSERT INTO `user_pvmsg` (`subject`, `message`, `from_user`, `to_user`, `creation_date`, `is_read`) VALUES (?, ?, ?, ?, UNIX_TIMESTAMP(), 0)',
            [
                $subject,
                $message,
                $sender->getId(),
                $toUserId,
            ]
        );

        return $this->connection->getLastInsertedId();
    }

    public function delete(PrivateMessageInterface $message): void
    {
        $this->connection->query(
            'DELETE FROM `user_pvmsg` WHERE `id` = ?',
            [$message->getId()]
        );
    }

    public function findById(
        int $privateMessageId,
    ): ?PrivateMessageInterface {
        $item = $this->modelFactory->createPrivateMsg($privateMessageId);
        if ($item->isNew()) {
            return null;
        }

        return $item;
    }

    /**
     * Get the subsonic chat messages.
     *
     * @return int[]
     */
    public function getChatMessages(int $since = 0): array
    {
        $result = $this->connection->query(
            'SELECT `id` FROM `user_pvmsg` WHERE `to_user` = 0  AND `user_pvmsg`.`creation_date` > ? ORDER BY `user_pvmsg`.`creation_date` DESC',
            [$since]
        );

        $ids = [];
        while ($rowId = $result->fetchColumn()) {
            $ids[] = (int) $rowId;
        }

        return $ids;
    }

    /**
     * Returns the full rows for a set of ids, for the object cache
     *
     * @param array<int|string> $privateMessageIds
     * @return list<array<string, mixed>>
     */
    public function getRowsByIds(array $privateMessageIds): array
    {
        if ($privateMessageIds === []) {
            return [];
        }

        $result = $this->connection->query(
            'SELECT * FROM `user_pvmsg` WHERE `id` IN (' . implode(',', array_map(intval(...), $privateMessageIds)) . ')'
        );

        $results = [];
        while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            $results[] = $row;
        }

        return $results;
    }

    /**
     * Get the user received private messages.
     */
    public function getUnreadCount(
        User $user,
    ): int {
        return (int) $this->connection->fetchOne(
            "SELECT count(`id`) as `amount` FROM `user_pvmsg` WHERE `to_user` = ? AND `is_read` = '0'",
            [$user->getId()]
        );
    }

    public function setIsRead(PrivateMessageInterface $message, int $state): void
    {
        $this->connection->query(
            'UPDATE `user_pvmsg` SET `is_read` = ? WHERE `id` = ?',
            [$state, $message->getId()]
        );
    }
}
