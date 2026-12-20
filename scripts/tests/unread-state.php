<?php

use forum\data\board\BoardCache;
use forum\data\board\BoardEditor;
use forum\data\thread\Thread;
use forum\data\thread\ThreadAction;
use forum\data\thread\ThreadEditor;
use forum\system\board\BoardListBuilder;
use forum\system\board\BoardPermissionHandler;
use forum\system\board\BoardStatusHandler;
use forum\system\cache\runtime\ThreadRuntimeCache;
use forum\system\endpoint\controller\forum\threads\GetUnreadThreadBadges;
use forum\system\listView\user\ThreadListView;
use forum\system\page\handler\BoardListPageHandler;
use forum\system\page\handler\BoardPageHandler;
use forum\system\page\handler\UnreadThreadListPageHandler;
use forum\system\thread\ThreadStatusHandler;
use forum\system\thread\ThreadVisitHandler;
use Laminas\Diactoros\ServerRequest;
use wcf\data\user\User;
use wcf\system\acl\ACLHandler;
use wcf\system\exception\PermissionDeniedException;
use wcf\system\user\storage\UserStorageHandler;
use wcf\system\visitTracker\VisitTracker;
use wcf\system\WCF;

function fixtureThread(int $boardID, int $time, array $data = []): Thread
{
    return ThreadEditor::create($data + [
        'boardID' => $boardID,
        'topic' => 'Unread fixture',
        'time' => $time,
        'lastPostTime' => $time,
    ]);
}

/** Compare the menu, the list query and the actual rows, not just two totals. */
function expectUnread(array $ids, string $message): void
{
    $count = count($ids);
    expectSame($count, (new UnreadThreadListPageHandler())->getOutstandingItemCount(), "$message: menu");
    expectSame(FORUM_MENU_SHOW_UNREAD_COUNT ? $count : 0, (new BoardListPageHandler())->getOutstandingItemCount(), "$message: forum");
    $view = new ThreadListView(0, 'unread');
    expectSame($count, $view->countItems(), "$message: list count");
    $actual = array_keys($view->getItems());
    sort($actual);
    sort($ids);
    expectSame($ids, $actual, "$message: thread IDs");
}

function checkGuest(): void
{
    $board = BoardEditor::create(['title' => 'Public']);
    BoardCache::getInstance()->reload();
    $thread = fixtureThread($board->boardID, TIME_NOW);
    (new ThreadAction([$thread], 'markAsRead'))->executeAction();
    ThreadAction::markAllAsRead($board);
    ThreadAction::markAllAsRead();
    expectSame([], BoardListBuilder::getUnreadThreadCounts(), 'No board counts for guests');
    expectSame(0, BoardListBuilder::getUnreadThreadCount(), 'No menu badge for guests');
    expectSame(false, (new ThreadListView(0, 'unread'))->isAccessible(), 'Guest cannot open unread list');
    expectSame(false, $thread->isNew(), 'No unread flag for guests');
    try {
        (new GetUnreadThreadBadges())(new ServerRequest(), []);
        $denied = false;
    } catch (PermissionDeniedException) {
        $denied = true;
    }
    expectSame(true, $denied, 'No personalized menu data for guests');
}

function checkVisibility(): void
{
    $alice = WCF::getUser();
    $bob = User::getUserByUsername('bob');
    $db = WCF::getDB();
    $public = BoardEditor::create(['title' => 'Public'])->boardID;
    $private = BoardEditor::create(['title' => 'Private', 'isPrivate' => 1])->boardID;
    $denied = BoardEditor::create(['title' => 'No access'])->boardID;
    $child = BoardEditor::create(['title' => 'Inherited', 'parentID' => $denied])->boardID;
    $db->prepare("INSERT INTO wcf1_acl_option_to_user (optionID, objectID, userID, optionValue)
                  SELECT optionID, ?, ?, 0 FROM wcf1_acl_option WHERE objectTypeID = ? AND optionName = 'canReadThread'")
        ->execute([$denied, $alice->userID, ACLHandler::getInstance()->getObjectTypeID('com.tinsever.forum.board')]);
    BoardEditor::resetCache();

    $time = TIME_NOW - 1;
    $first = fixtureThread($public, $time);
    $second = fixtureThread($public, $time, ['isAnnouncement' => 1, 'languageID' => $alice->getLanguageIDs()[0]]);
    $own = fixtureThread($private, $time, ['userID' => $alice->userID]);
    fixtureThread($private, $time, ['userID' => $bob->userID]);
    fixtureThread($private, $time);
    fixtureThread($denied, $time);
    fixtureThread($child, $time);
    fixtureThread($public, $time, ['isDisabled' => 1, 'userID' => $alice->userID]);
    fixtureThread($public, $time, ['isDeleted' => 1]);
    fixtureThread($public, $time, ['movedThreadID' => $first->threadID]);
    $language = $db->prepare('SELECT languageID FROM wcf1_language WHERE languageID <> ?');
    $language->execute([$alice->getLanguageIDs()[0]]);
    $otherLanguage = $language->fetchSingleColumn();
    fixtureThread($public, $time, ['languageID' => $otherLanguage]);

    // Old releases stored this field permanently. It must no longer be consulted.
    UserStorageHandler::getInstance()->update($alice->userID, 'forumUnreadThreads', json_encode([$public => 99]));
    ThreadStatusHandler::saveStatus($first->threadID, 'ignoring', false, $bob->userID);
    BoardStatusHandler::saveStatus($public, 'ignoring', false, $bob->userID);
    expectUnread([$first->threadID, $second->threadID, $own->threadID], 'Private, inaccessible, moved and hidden threads');
    $queries = $db->getQueryCount();
    $counts = BoardListBuilder::getUnreadThreadCounts();
    ksort($counts);
    expectSame([$public => 2, $private => 1], $counts, 'Per-board counts');
    expectSame($queries, $db->getQueryCount(), 'Board list reuses the menu result');
    ThreadStatusHandler::saveStatus($first->threadID, 'ignoring');
    expectUnread([$second->threadID, $own->threadID], 'Ignore thread');
    BoardStatusHandler::saveStatus($public, 'ignoring');
    expectUnread([$own->threadID], 'Ignore board');
    expectSame(1, (new BoardPageHandler())->getOutstandingItemCount($public), 'Ignored board keeps its own count');
    BoardStatusHandler::saveStatus($public, 'watching', false);
    ThreadStatusHandler::saveStatus($first->threadID, 'watching', false);
    expectUnread([$first->threadID, $second->threadID, $own->threadID], 'Watch without notifications');
    BoardStatusHandler::saveStatus($public, null);
    ThreadStatusHandler::saveStatus($first->threadID, null);
    expectUnread([$first->threadID, $second->threadID, $own->threadID], 'Remove both subscriptions');

    (new ThreadAction([$first], 'update', ['data' => ['languageID' => $otherLanguage]]))->executeAction();
    expectUnread([$second->threadID, $own->threadID], 'Change the content language of an unread thread');
    (new ThreadAction([$first], 'update', ['data' => ['languageID' => null]]))->executeAction();
    expectUnread([$first->threadID, $second->threadID, $own->threadID], 'Remove the content language');
    $db->prepare("INSERT INTO wcf1_acl_option_to_user (optionID, objectID, userID, optionValue)
                  SELECT optionID, ?, ?, 0 FROM wcf1_acl_option WHERE objectTypeID = ? AND optionName = 'canReadThread'")
        ->execute([$public, $alice->userID, ACLHandler::getInstance()->getObjectTypeID('com.tinsever.forum.board')]);
    BoardPermissionHandler::resetCache();
    expectUnread([$own->threadID], 'Revoke permissions after the menu was rendered');
}

function checkVisits(): void
{
    $parent = BoardEditor::create(['title' => 'Parent']);
    $child = BoardEditor::create(['title' => 'Child', 'parentID' => $parent->boardID]);
    $other = BoardEditor::create(['title' => 'Sibling']);
    BoardCache::getInstance()->reload();
    $time = TIME_NOW - 30;
    $first = fixtureThread($parent->boardID, $time);
    $second = fixtureThread($child->boardID, $time);
    $third = fixtureThread($other->boardID, $time);
    $registration = WCF::getUser()->registrationDate;
    fixtureThread($other->boardID, $registration - 1);
    fixtureThread($other->boardID, $registration);
    $recent = fixtureThread($other->boardID, $registration + 1);
    $all = [$first->threadID, $second->threadID, $third->threadID, $recent->threadID];

    $tracker = VisitTracker::getInstance();
    $tracker->trackObjectVisitByUserIDs(ThreadVisitHandler::THREAD_OBJECT_TYPE, $first->threadID, [User::getUserByUsername('bob')->userID]);
    $tracker->trackObjectVisit(ThreadVisitHandler::BOARD_OBJECT_TYPE, $child->boardID, $time - 1);
    expectUnread($all, 'Registration cutoff and visits by another user');
    expectSame(2, (new BoardPageHandler())->getOutstandingItemCount($parent->boardID), 'Parent counts child exactly once');
    $runtime = ThreadRuntimeCache::getInstance();
    expectSame(true, $runtime->getObject($first->threadID)->isNew(), 'Thread starts unread');
    (new ThreadAction([$first], 'markAsRead', ['visitTime' => $time - 1]))->executeAction();
    expectUnread($all, 'Partial visit');
    (new ThreadAction([$first], 'markAsRead', ['visitTime' => $time]))->executeAction();
    expectUnread([$second->threadID, $third->threadID, $recent->threadID], 'Last post at the visit time');
    expectSame(false, $runtime->getObject($first->threadID)->isNew(), 'A fresh lookup sees the read marker');
    signIn('bob');
    expectSame(true, $runtime->getObject($second->threadID)->isNew(), 'Another user has not visited the child');
    (new ThreadAction([$second], 'markAsRead'))->executeAction();
    expectSame(false, $runtime->getObject($second->threadID)->isNew(), 'The other user reads the child');
    signIn('alice');
    expectSame(true, $runtime->getObject($second->threadID)->isNew(), 'The previous user still has an unread child');
    (new ThreadAction([$first], 'markAsRead', ['visitTime' => $time - 1]))->executeAction();
    expectUnread([$second->threadID, $third->threadID, $recent->threadID], 'Delayed earlier page cannot undo the visit');

    ThreadAction::markAllAsRead($parent);
    expectUnread([$third->threadID, $recent->threadID], 'Read parent and descendants only');
    expectSame(false, $second->isNew(), 'Clear cached child visit time');
    (new ThreadAction([$recent], 'markAsRead'))->executeAction();
    expectUnread([$third->threadID], 'One sibling remains unread');
    ThreadAction::markAllAsRead();
    expectUnread([], 'Mark all after warming visit and count caches');
    expectSame(false, $third->isNew(), 'Global marker updates thread flag');
    $queries = WCF::getDB()->getQueryCount();
    expectSame([], BoardListBuilder::getUnreadThreadCounts(), 'No counts remain');
    expectSame($queries, WCF::getDB()->getQueryCount(), 'An empty result is cached too');
    ThreadAction::markAllAsRead();
    expectUnread([], 'Repeated mark all');
}

function checkExpiry(): void
{
    $board = BoardEditor::create(['title' => 'Expiry']);
    BoardCache::getInstance()->reload();
    $cutoff = TIME_NOW - VisitTracker::LIFETIME;
    fixtureThread($board->boardID, $cutoff - 1);
    fixtureThread($board->boardID, $cutoff);
    $inside = fixtureThread($board->boardID, $cutoff + 1);
    expectUnread([$inside->threadID], 'Rolling visit cutoff');
}

/** The first process finishes last. Its deferred cache writes must not undo the second request. */
function checkOverlappingRequests(string $scenario): void
{
    if ($scenario === 'overlap') {
        $board = BoardEditor::create(['title' => 'Overlapping requests']);
        $visible = BoardEditor::create(['title' => 'Visible in both requests']);
        BoardEditor::resetCache();
        fixtureThread($board->boardID, TIME_NOW - 1);
        $other = fixtureThread($visible->boardID, TIME_NOW - 1);
        WCF::getDB()->prepare('INSERT INTO forum1_board_user_status (boardID, userID, status) VALUES (?, ?, ?)')
            ->execute([$board->boardID, WCF::getUser()->userID, 'ignoring']);
        // Core can initialize its own cache even when Plenum no longer reads it.
        VisitTracker::getInstance()->getVisitTime(ThreadVisitHandler::THREAD_OBJECT_TYPE);
        expectUnread([$other->threadID], 'First request loads ignored board and old visits');
        expectSame(true, BoardStatusHandler::getInstance()->isIgnored($board->boardID), 'Initially ignored');
        runRequest('mark-all');
        return;
    }

    $statement = WCF::getDB()->prepare('SELECT boardID, threadID FROM forum1_thread ORDER BY threadID');
    $statement->execute();
    $thread = $statement->fetchArray();
    $both = [$thread['threadID'], $statement->fetchArray()['threadID']];
    if ($scenario === 'mark-all') {
        BoardStatusHandler::saveStatus($thread['boardID'], null);
        expectUnread($both, 'Second request removes ignore');
        ThreadAction::markAllAsRead();
        return;
    }

    expectUnread([], 'Late shutdown cannot revive unread threads');
    expectSame(false, BoardStatusHandler::getInstance()->isIgnored($thread['boardID']), 'Late shutdown cannot revive ignored board');
    signIn('bob');
    expectUnread($both, 'Second user has independent read markers');
    signIn('alice');
    expectUnread([], 'Returning to first user');
}
