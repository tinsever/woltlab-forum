<?php

namespace forum\system\board;

use wcf\system\database\util\PreparedStatementConditionBuilder;
use wcf\system\SingletonFactory;
use wcf\system\WCF;

/**
 * Manages the subscription and ignore status of boards for users.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
final class BoardStatusHandler extends SingletonFactory
{
    public const STATUS_WATCHING = 'watching';

    public const STATUS_IGNORING = 'ignoring';

    /**
     * Keep each user's statuses in this request only. An earlier request can
     * finish after saveStatus() and put stale ignores back into user storage.
     *
     * @var array<int, array<int, array{status: string, enableNotification: int}>>
     */
    private array $statusByUser = [];

    /**
     * @return array<int, array{status: string, enableNotification: int}>
     */
    private function getStatuses(): array
    {
        $userID = WCF::getUser()->userID;
        if (!$userID) {
            return [];
        }

        if (!isset($this->statusByUser[$userID])) {
            $sql = "SELECT  boardID, status, enableNotification
                    FROM    forum1_board_user_status
                    WHERE   userID = ?";
            $statement = WCF::getDB()->prepare($sql);
            $statement->execute([$userID]);
            $status = [];
            while ($row = $statement->fetchArray()) {
                $status[$row['boardID']] = [
                    'status' => $row['status'],
                    'enableNotification' => \intval($row['enableNotification']),
                ];
            }
            $this->statusByUser[$userID] = $status;
        }

        return $this->statusByUser[$userID];
    }

    public function getStatus(int $boardID): ?string
    {
        return $this->getStatuses()[$boardID]['status'] ?? null;
    }

    public function isSubscribed(int $boardID): bool
    {
        return $this->getStatus($boardID) === self::STATUS_WATCHING;
    }

    public function isIgnored(int $boardID): bool
    {
        return $this->getStatus($boardID) === self::STATUS_IGNORING;
    }

    public function hasNotification(int $boardID): bool
    {
        return $this->isSubscribed($boardID) && !empty($this->getStatuses()[$boardID]['enableNotification']);
    }

    /**
     * @return int[]
     */
    public function getIgnoredBoardIDs(): array
    {
        return \array_keys(\array_filter(
            $this->getStatuses(),
            static fn($status) => $status['status'] === self::STATUS_IGNORING
        ));
    }

    /**
     * @return int[]
     */
    public function getSubscribedBoardIDs(): array
    {
        return \array_keys(\array_filter(
            $this->getStatuses(),
            static fn($status) => $status['status'] === self::STATUS_WATCHING
        ));
    }

    /**
     * Saves the status of a board for the given user, `null` removes any status.
     */
    public static function saveStatus(int $boardID, ?string $status, bool $enableNotification = true, ?int $userID = null): void
    {
        $userID ??= WCF::getUser()->userID;
        if (!$userID) {
            return;
        }

        if ($status === null) {
            $sql = "DELETE FROM forum1_board_user_status
                    WHERE       boardID = ?
                            AND userID = ?";
            $statement = WCF::getDB()->prepare($sql);
            $statement->execute([$boardID, $userID]);
        } else {
            $sql = "INSERT INTO             forum1_board_user_status
                                            (boardID, userID, status, enableNotification)
                    VALUES                  (?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE status = VALUES(status),
                                            enableNotification = VALUES(enableNotification)";
            $statement = WCF::getDB()->prepare($sql);
            $statement->execute([$boardID, $userID, $status, $enableNotification ? 1 : 0]);
        }

        unset(self::getInstance()->statusByUser[$userID]);
    }

    /**
     * Returns the ids of the users that subscribed to the board with notifications enabled.
     *
     * @return int[]
     */
    public static function getSubscribers(int $boardID): array
    {
        $sql = "SELECT  userID
                FROM    forum1_board_user_status
                WHERE   boardID = ?
                    AND status = ?
                    AND enableNotification = ?";
        $statement = WCF::getDB()->prepare($sql);
        $statement->execute([$boardID, self::STATUS_WATCHING, 1]);

        return $statement->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * Removes the users that ignore the given board from the list of user ids.
     *
     * @param int[] $userIDs
     * @return int[]
     */
    public static function filterIgnoredUserIDs(array $userIDs, int $boardID): array
    {
        if ($userIDs === []) {
            return [];
        }

        $conditions = new PreparedStatementConditionBuilder();
        $conditions->add('boardID = ?', [$boardID]);
        $conditions->add('status = ?', [self::STATUS_IGNORING]);
        $conditions->add('userID IN (?)', [$userIDs]);

        $sql = "SELECT  userID
                FROM    forum1_board_user_status
                " . $conditions;
        $statement = WCF::getDB()->prepare($sql);
        $statement->execute($conditions->getParameters());
        $ignoringUserIDs = $statement->fetchAll(\PDO::FETCH_COLUMN);

        return \array_values(\array_diff($userIDs, $ignoringUserIDs));
    }
}
