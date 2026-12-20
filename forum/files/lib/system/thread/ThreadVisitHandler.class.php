<?php

namespace forum\system\thread;

use forum\data\board\Board;
use forum\system\board\BoardListBuilder;
use forum\system\cache\runtime\ThreadRuntimeCache;
use wcf\system\SingletonFactory;
use wcf\system\user\storage\UserStorageHandler;
use wcf\system\visitTracker\VisitTracker;
use wcf\system\WCF;

/**
 * Determines the unread state of threads, taking the visit times of the
 * thread, its board and the global "mark all as read" into account.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
final class ThreadVisitHandler extends SingletonFactory
{
    public const THREAD_OBJECT_TYPE = 'com.tinsever.forum.thread';

    public const BOARD_OBJECT_TYPE = 'com.tinsever.forum.board';

    /** @var array<int, array<int, int>> user ID => board ID => visit time */
    private array $boardVisitTimes = [];

    /** @var array<int, int> user ID => global visit time */
    private array $globalVisitTimes = [];

    public function getGlobalVisitTime(): int
    {
        $user = WCF::getUser();
        if (!$user->userID) {
            return TIME_NOW;
        }

        if (!isset($this->globalVisitTimes[$user->userID])) {
            // Core's trackedUserVisits can be written back by an older request.
            // Read the marker once per user and request, applying Core's cutoffs.
            $sql = "SELECT  visitTime
                    FROM    wcf1_tracked_visit_type
                    WHERE   userID = ?
                        AND objectTypeID = ?";
            $statement = WCF::getDB()->prepare($sql);
            $statement->execute([$user->userID, VisitTracker::getInstance()->getObjectTypeID(self::THREAD_OBJECT_TYPE)]);
            $this->globalVisitTimes[$user->userID] = \max(
                TIME_NOW - VisitTracker::LIFETIME,
                $user->registrationDate,
                (int)$statement->fetchSingleColumn()
            );
        }

        return $this->globalVisitTimes[$user->userID];
    }

    public function getBoardVisitTime(int $boardID): int
    {
        $userID = WCF::getUser()->userID;
        if (!$userID) {
            return TIME_NOW;
        }

        if (!isset($this->boardVisitTimes[$userID])) {
            $sql = "SELECT  objectID, visitTime
                    FROM    wcf1_tracked_visit
                    WHERE   objectTypeID = ?
                        AND userID = ?";
            $statement = WCF::getDB()->prepare($sql);
            $statement->execute([VisitTracker::getInstance()->getObjectTypeID(self::BOARD_OBJECT_TYPE), $userID]);
            $this->boardVisitTimes[$userID] = $statement->fetchMap('objectID', 'visitTime');
        }

        return \max($this->getGlobalVisitTime(), $this->boardVisitTimes[$userID][$boardID] ?? 0);
    }

    public function getThreadVisitTime(int $boardID, ?int $threadVisitTime): int
    {
        if (!WCF::getUser()->userID) {
            return TIME_NOW;
        }

        return \max($this->getBoardVisitTime($boardID), $threadVisitTime ?? 0);
    }

    /**
     * @param int[] $threadIDs
     */
    public function trackThreadVisits(array $threadIDs, int $userID, int $time): void
    {
        $this->recordVisits(self::THREAD_OBJECT_TYPE, $threadIDs, $userID, $time);
        ThreadRuntimeCache::getInstance()->removeObjects($threadIDs);
        BoardListBuilder::resetUnreadThreadCounts();
    }

    /**
     * Discard previously loaded visit times and the counts based on them.
     */
    public function reset(): void
    {
        $this->globalVisitTimes = [];
        $this->boardVisitTimes = [];
        BoardListBuilder::resetUnreadThreadCounts();
    }

    public function markAllAsRead(?Board $board): void
    {
        $userID = WCF::getUser()->userID;
        if (!$userID) {
            return;
        }

        if ($board !== null) {
            $this->recordVisits(self::BOARD_OBJECT_TYPE, $board->getAllChildIDs(), $userID, TIME_NOW);
            $this->reset();

            return;
        }

        $typeID = VisitTracker::getInstance()->getObjectTypeID(self::THREAD_OBJECT_TYPE);
        $sql = "INSERT INTO             wcf1_tracked_visit_type (objectTypeID, userID, visitTime)
                VALUES                  (?, ?, ?)
                ON DUPLICATE KEY UPDATE visitTime = GREATEST(visitTime, ?)";
        WCF::getDB()->prepare($sql)->execute([$typeID, $userID, TIME_NOW, TIME_NOW]);

        // Keep Core's cleanup and invalidate its copy of the object type visits.
        $sql = "DELETE FROM wcf1_tracked_visit
                WHERE       userID = ?
                        AND objectTypeID = ?
                        AND visitTime <= ?";
        WCF::getDB()->prepare($sql)->execute([$userID, $typeID, TIME_NOW]);
        UserStorageHandler::getInstance()->reset([$userID], 'trackedUserVisits');
        $this->reset();
    }

    /**
     * A slower request for an earlier page must not replace a more recent
     * marker. Compare at write time under the unique user/type/object key.
     *
     * @param int[] $objectIDs
     */
    private function recordVisits(string $objectType, array $objectIDs, int $userID, int $time): void
    {
        $typeID = VisitTracker::getInstance()->getObjectTypeID($objectType);
        $sql = "INSERT INTO             wcf1_tracked_visit (objectTypeID, objectID, userID, visitTime)
                VALUES                  (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE visitTime = GREATEST(visitTime, ?)";
        $statement = WCF::getDB()->prepare($sql);
        foreach ($objectIDs as $objectID) {
            $statement->execute([$typeID, $objectID, $userID, $time, $time]);
        }
    }
}
