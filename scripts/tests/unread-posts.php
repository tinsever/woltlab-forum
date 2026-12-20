<?php

use forum\data\board\BoardCache;
use forum\data\board\BoardEditor;
use forum\data\post\Post;
use forum\data\post\PostAction;
use forum\data\post\PostEditor;
use forum\data\thread\Thread;
use forum\data\thread\ThreadAction;
use forum\data\thread\ThreadEditor;
use forum\data\thread\ViewableThreadList;
use forum\system\board\BoardListBuilder;
use forum\system\cache\runtime\ThreadRuntimeCache;
use forum\system\thread\ThreadVisitHandler;
use wcf\data\user\User;
use wcf\system\database\exception\DatabaseQueryExecutionException;
use wcf\system\html\input\HtmlInputProcessor;
use wcf\system\visitTracker\VisitTracker;
use wcf\system\WCF;

function checkConcurrentPosts(): void
{
    $board = BoardEditor::create(['title' => 'Concurrent posts']);
    BoardCache::getInstance()->reload();
    $alice = ['userID' => WCF::getUser()->userID, 'username' => WCF::getUser()->username];

    foreach (['Different seconds' => TIME_NOW - 1, 'Same second' => TIME_NOW] as $case => $visitTime) {
        $thread = ThreadEditor::create(['boardID' => $board->boardID, 'topic' => $case]);
        $data = ['threadID' => $thread->threadID, 'message' => 'Post'];
        PostEditor::create($data + $alice + ['time' => $visitTime]);
        (new ThreadEditor($thread))->rebuild();
        (new ThreadAction([$thread], 'markAsRead', ['visitTime' => $visitTime]))->executeAction();

        // Both requests read the thread before either reply updates it.
        $writer = new ThreadEditor(new Thread($thread->threadID));
        $delayedWriter = new ThreadEditor(new Thread($thread->threadID));
        $first = PostEditor::create($data + ['time' => TIME_NOW, 'username' => 'Guest', 'attachments' => 1]);
        $second = PostEditor::create($data + $alice + ['time' => $visitTime, 'attachments' => 2]);

        // The higher ID wins only when both replies have the same timestamp.
        [$latest, $delayed] = $visitTime === TIME_NOW ? [$second, $first] : [$first, $second];
        $writer->addPost($latest);
        $delayedWriter->addPost($delayed);

        $list = new ViewableThreadList([$board->boardID]);
        $list->setObjectIDs([$thread->threadID]);
        $list->readObjects();
        $updated = $list->getSingleObject();
        expectSame(
            [$latest->time, $latest->postID, $latest->userID, $latest->username],
            [$updated->lastPostTime, $updated->lastPostID, $updated->lastPosterID, $updated->lastPoster],
            "$case – last post"
        );
        expectSame(2, $updated->replies, "$case – replies");
        expectSame(3, $updated->attachments, "$case – attachments");
        expectSame($visitTime, $updated->getVisitTime(), "$case – last visit");
        expectSame($visitTime < TIME_NOW, $updated->isNew(), "$case – unread state");
        expectSame(
            $visitTime < TIME_NOW ? 1 : 0,
            BoardListBuilder::getUnreadThreadCounts()[$board->boardID] ?? 0,
            "$case – unread threads"
        );
        if ($visitTime < TIME_NOW) {
            (new PostEditor($latest))->update(['isDeleted' => 1]);
            $writer->rebuild();
            expectSame(0, BoardListBuilder::getUnreadThreadCounts()[$board->boardID] ?? 0, 'Rebuild clears a warm counter');
        }
        (new ThreadAction([$updated], 'markAsRead'))->executeAction();
    }

    checkReplyRebuild($board->boardID);
    checkPostCopy($board->boardID);
}

function checkMergedPosts(): void
{
    $board = BoardEditor::create(['title' => 'Double posts']);
    BoardCache::getInstance()->reload();
    $thread = fixtureThread($board->boardID, TIME_NOW - 10);
    $data = [
        'threadID' => $thread->threadID,
        'userID' => WCF::getUser()->userID,
        'username' => WCF::getUser()->username,
        'isDisabled' => 0,
    ];
    $post = PostEditor::create($data + ['message' => '<p>Original</p>', 'time' => $thread->time]);
    (new ThreadEditor($thread))->rebuild();
    $reply = static function (string $text) use ($thread, $data): array {
        $input = new HtmlInputProcessor();
        $input->processIntermediate("<p>$text</p>", Post::OBJECT_TYPE);

        return ['data' => $data + ['time' => TIME_NOW], 'thread' => $thread, 'htmlInputProcessor' => $input];
    };

    // The append must be part of the same transaction as the locking read.
    $failed = new class ([], 'create', $reply('Failed')) extends PostAction {
        protected function appendToPost(Post $post): Post
        {
            parent::appendToPost($post);
            throw new LogicException('Interrupted append');
        }
    };
    try {
        $failed->executeAction();
        throw new RuntimeException('Expected an interrupted append');
    } catch (LogicException $e) {
        expectSame('Interrupted append', $e->getMessage(), 'Append failure reaches the caller');
    }
    expectSame($post->message, (new Post($post->postID))->message, 'Failed append leaves the message intact');

    // Both actions received the original thread, before it had a last post.
    foreach (['First', 'Second'] as $text) {
        $action = new PostAction([], 'create', $reply($text));
        $action->executeAction();
        expectSame(true, $action->mergedIntoPreviousPost, "Merge $text reply");
    }
    $message = (new Post($post->postID))->message;
    expectSame('OriginalFirstSecond', strip_tags($message), 'All messages survive in order');
    expectSame(0, (new Thread($thread->threadID))->replies, 'Appends do not count as separate replies');
    checkPostCopy($board->boardID);
}

function checkReplyRebuild(int $boardID): void
{
    $thread = fixtureThread($boardID, TIME_NOW - 10);
    $data = ['threadID' => $thread->threadID, 'message' => '<p>Post</p>', 'isDisabled' => 0];
    PostEditor::create($data + ['time' => $thread->time]);
    $editor = new ThreadEditor($thread);
    $editor->rebuild();
    $runtime = ThreadRuntimeCache::getInstance();
    $runtime->getObject($thread->threadID);

    // The attachment hook used to run between the INSERT and the counter increment.
    $attachments = new class ($editor) implements Countable {
        public function __construct(private ThreadEditor $editor) {}

        public function count(): int
        {
            return 2;
        }

        public function updateObjectID(int $postID): void
        {
            $this->editor->rebuild();
        }
    };
    $reply = (new PostAction([], 'create', [
        'thread' => $thread,
        'data' => $data + ['time' => TIME_NOW],
        'attachmentHandler' => $attachments,
    ]))->executeAction()['returnValues'];
    $updated = new Thread($thread->threadID);
    expectSame(
        [$reply->postID, 1, 2],
        [$updated->lastPostID, $updated->replies, $updated->attachments],
        'Rebuild counts a reply once'
    );
    expectSame(
        $reply->postID,
        $runtime->getObject($thread->threadID)->lastPostID,
        'Guest reply refreshes the thread cache'
    );

    // A counter overflow after the INSERT must roll back only this reply.
    $editor->update(['attachments' => 32767]);
    WCF::getDB()->prepare('SAVEPOINT before_reply')->execute();
    try {
        (new PostAction([], 'create', [
            'thread' => $thread,
            'data' => $data + ['time' => TIME_NOW, 'attachments' => 1],
        ]))->executeAction();
        throw new RuntimeException('Expected an attachment counter overflow');
    } catch (DatabaseQueryExecutionException $e) {
        expectSame('22003', $e->getSqlState(), 'Counter overflow reaches the caller');
    }
    $statement = WCF::getDB()->prepare('SELECT COUNT(*) FROM forum1_post WHERE threadID = ?');
    $statement->execute([$thread->threadID]);
    expectSame(2, $statement->fetchSingleColumn(), 'Failed reply leaves no post');
    // Releasing this savepoint fails if the action ended the outer transaction.
    WCF::getDB()->prepare('RELEASE SAVEPOINT before_reply')->execute();
    expectSame(32767, (new Thread($thread->threadID))->attachments, 'Outer transaction keeps earlier writes');
}

// To exercise automatic merging, also run the scenario with
// define('FORUM_POST_MERGE_DOUBLE_POSTS', 5) before loading WSC.
function checkPostCopy(int $boardID): void
{
    $bob = User::getUserByUsername('bob');
    $author = ['userID' => $bob->userID, 'username' => $bob->username];
    $source = fixtureThread($boardID, TIME_NOW);
    $target = fixtureThread($boardID, TIME_NOW - 1);
    $post = PostEditor::create($author + [
        'threadID' => $source->threadID,
        'time' => TIME_NOW,
        'message' => '<p>Copy me</p>',
    ]);
    $original = PostEditor::create($author + [
        'threadID' => $target->threadID,
        'time' => $target->time,
        'message' => '<p>Original</p>',
    ]);
    (new ThreadEditor($target))->rebuild();
    ThreadVisitHandler::getInstance()->trackThreadVisits([$target->threadID], $bob->userID, $target->time);

    $runtime = ThreadRuntimeCache::getInstance();
    (new PostAction([$post], 'copy', ['thread' => $runtime->getObject($target->threadID)]))->executeAction();

    $updated = $runtime->getObject($target->threadID);
    expectSame(1, $updated->replies, 'Copy creates a separate reply even with double-post merging enabled');
    $copy = new Post($updated->lastPostID);
    expectSame([$post->userID, $post->message], [$copy->userID, $copy->message], 'Copy keeps author and message');
    expectSame($original->message, (new Post($original->postID))->message, 'Copy leaves the previous post intact');
    $statement = WCF::getDB()->prepare('SELECT visitTime FROM wcf1_tracked_visit
        WHERE userID = ? AND objectTypeID = ? AND objectID = ?');
    $typeID = VisitTracker::getInstance()->getObjectTypeID(ThreadVisitHandler::THREAD_OBJECT_TYPE);
    $statement->execute([$bob->userID, $typeID, $target->threadID]);
    expectSame($target->time, $statement->fetchSingleColumn(), 'Copy does not advance the original author’s visit');
}
