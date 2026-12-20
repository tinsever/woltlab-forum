<?php

use forum\data\board\Board;
use forum\data\board\BoardCache;
use forum\data\board\BoardEditor;
use forum\data\thread\ThreadAction;
use forum\data\thread\ThreadEditor;
use forum\system\board\BoardListBuilder;
use forum\system\thread\ThreadStatusHandler;

function checkBoardPreviews(): void
{
    $root = BoardEditor::create(['title' => 'Preview root', 'boardType' => Board::TYPE_CATEGORY]);
    $category = BoardEditor::create([
        'title' => 'Preview category',
        'boardType' => Board::TYPE_CATEGORY,
        'parentID' => $root->boardID,
    ]);
    $board = BoardEditor::create(['title' => 'Previews', 'parentID' => $category->boardID]);
    BoardCache::getInstance()->reload();

    // Fill every preview slot, then hide a newer thread that would displace the oldest one.
    $limit = FORUM_BOARD_LIST_LAST_THREADS;
    $visibleIDs = [];
    for ($i = 0; $i < $limit; $i++) {
        $thread = ThreadEditor::create([
            'boardID' => $board->boardID,
            'topic' => "Visible $i",
            'lastPostTime' => TIME_NOW - 2 - $i,
        ]);
        $visibleIDs[] = $thread->threadID;
    }
    $ignored = ThreadEditor::create([
        'boardID' => $board->boardID,
        'topic' => 'Ignored',
        'lastPostTime' => TIME_NOW - 1,
        'replies' => 1,
    ]);
    (new BoardEditor($board))->rebuildStats();
    ThreadStatusHandler::saveStatus($ignored->threadID, ThreadStatusHandler::STATUS_IGNORING);

    $builder = new BoardListBuilder($root->boardID);
    for ($pass = 1; $pass <= 2; $pass++) {
        $node = $builder->getNodes()[0];
        expectSame(
            [$limit + 1, $limit + 2, $limit],
            [$node->threads, $node->posts, $node->unreadThreads],
            "Category counters on pass $pass"
        );
        expectSame(
            $visibleIDs,
            array_column($node->children[0]->lastThreads, 'threadID'),
            "Board previews on pass $pass"
        );
        expectSame($visibleIDs, array_column($node->lastThreads, 'threadID'), "Category previews on pass $pass");
    }

    ThreadAction::markAllAsRead($board);
    expectSame(0, $builder->getNodes()[0]->unreadThreads, 'Category after marking the board as read');
}
