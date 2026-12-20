<?php

use forum\data\board\BoardCache;
use forum\data\board\BoardEditor;
use forum\data\post\Post;
use forum\data\post\PostEditor;
use forum\data\thread\Thread;
use forum\data\thread\ThreadAction;
use forum\data\thread\ThreadEditor;
use forum\system\post\PostNotificationHandler;
use wcf\data\user\notification\UserNotification;
use wcf\data\user\notification\UserNotificationEditor;
use wcf\data\user\User;
use wcf\system\user\notification\UserNotificationHandler;
use wcf\system\WCF;

function checkReadNotifications(): void
{
    $aliceID = WCF::getUser()->userID;
    $bobID = User::getUserByUsername('bob')->userID;
    $visitTime = TIME_NOW - 10;
    $board = BoardEditor::create(['title' => 'Read notifications']);
    BoardCache::getInstance()->reload();
    $first = ThreadEditor::create([
        'boardID' => $board->boardID,
        'topic' => 'Partially read thread',
        'lastPostTime' => $visitTime + 1,
    ]);
    $second = ThreadEditor::create([
        'boardID' => $board->boardID,
        'topic' => 'Other thread',
        'lastPostTime' => $visitTime - 1,
    ]);
    $post = static fn(Thread $thread, int $time): Post => PostEditor::create([
        'threadID' => $thread->threadID,
        'time' => $time,
        'message' => 'Test post',
    ]);

    $handler = UserNotificationHandler::getInstance();
    $events = $handler->getEvents(PostNotificationHandler::OBJECT_TYPE);
    $events['like'] = $handler->getEvent('com.tinsever.forum.likeablePost.notification', 'like');
    $notify = static function (Post $post, string $name, int $userID, int $confirmTime = 0) use ($events): int {
        return UserNotificationEditor::create([
            'packageID' => $events[$name]->packageID,
            'eventID' => $events[$name]->eventID,
            'objectID' => $post->postID,
            'baseObjectID' => $post->threadID,
            'userID' => $userID,
            'time' => TIME_NOW,
            'confirmTime' => $confirmTime,
        ])->notificationID;
    };
    $confirmedAt = static fn(int $id): int => (new UserNotification($id))->confirmTime;

    // WSC stacks reply notifications per thread, but mentions and quotes refer to individual posts.
    $thread = $notify($post($first, $visitTime - 3), 'thread', $aliceID);
    $reply = $post($first, $visitTime - 2);
    $response = $notify($reply, 'post', $aliceID);
    $otherRecipient = $notify($reply, 'post', $bobID);
    $otherEvent = $notify($reply, 'like', $aliceID);
    $confirmed = $notify($post($first, $visitTime - 1), 'quote', $aliceID, $visitTime - 1);
    $mention = $notify($post($first, $visitTime), 'mention', $aliceID);
    $laterQuote = $notify($post($first, $visitTime + 1), 'quote', $aliceID);
    $otherThread = $notify($post($second, $visitTime - 1), 'post', $aliceID);

    expectSame(6, $handler->getNotificationCount(true), 'Six notifications are open before reading');
    (new ThreadAction([$first], 'markAsRead', ['visitTime' => $visitTime]))->executeAction();
    expectSame(3, $handler->getNotificationCount(), 'The menu counts only the three remaining notifications');
    expectSame(TIME_NOW, $confirmedAt($thread), 'Reading the first post confirms the thread notification');
    expectSame(TIME_NOW, $confirmedAt($response), 'Reading an older reply confirms its notification');
    expectSame(TIME_NOW, $confirmedAt($mention), 'The post at the visit time is included');
    expectSame(0, $confirmedAt($laterQuote), 'A later quote remains open');
    expectSame(0, $confirmedAt($otherThread), 'Notifications in the other thread remain open');

    (new ThreadAction([$first->threadID, $second->threadID], 'markAsRead'))->executeAction();
    expectSame(1, $handler->getNotificationCount(), 'Only the like remains open');
    expectSame(TIME_NOW, $confirmedAt($laterQuote), 'Reading both threads includes the later quote');
    expectSame(TIME_NOW, $confirmedAt($otherThread), 'Reading both threads includes the other reply');
    expectSame($visitTime - 1, $confirmedAt($confirmed), 'An earlier confirmation time is preserved');
    expectSame(0, $confirmedAt($otherRecipient), 'Bob’s notification for the same reply remains open');
    expectSame(0, $confirmedAt($otherEvent), 'A like with the same object ID remains open');
}
