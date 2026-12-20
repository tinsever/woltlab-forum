<?php

use forum\data\board\BoardCache;
use forum\data\board\BoardEditor;
use forum\data\thread\ThreadAction;
use forum\system\board\BoardStatusHandler;
use forum\system\endpoint\controller\forum\threads\GetUnreadThreadBadges;
use forum\system\listView\user\TaggedThreadListView;
use Laminas\Diactoros\ServerRequest;
use wcf\data\menu\item\MenuItemEditor;
use wcf\data\menu\MenuCache;
use wcf\data\page\PageCache;
use wcf\data\tag\Tag;
use wcf\event\endpoint\ControllerCollecting;
use wcf\system\event\EventHandler;
use wcf\system\tagging\TagEngine;
use wcf\system\WCF;

function checkUnreadMenu(): void
{
    $board = BoardEditor::create(['title' => 'Tagged threads']);
    BoardCache::getInstance()->reload();
    $thread = fixtureThread($board->boardID, TIME_NOW - 30, ['username' => 'Guest', 'lastPoster' => 'Guest']);
    $languageID = WCF::getLanguage()->languageID;
    TagEngine::getInstance()->addObjectTags('com.tinsever.forum.thread', $thread->threadID, ['fixture'], $languageID);
    $tag = Tag::getTag('fixture', $languageID);
    $view = new TaggedThreadListView([$tag->tagID]);
    expectSame(1, $view->countItems(), 'One tagged thread');
    expectSame(true, str_contains($view->renderItems(), "forum/threads/{$thread->threadID}/mark-as-read"), 'Tagged thread has a read button');

    // Put an administrator-created board link in this request's menu only.
    $cache = MenuCache::getInstance();
    $items = $cache->getMenuItemsByMenuID($cache->getMainMenuID());
    $custom = MenuItemEditor::create([
        'menuID' => $cache->getMainMenuID(),
        'identifier' => 'com.woltlab.wcf.genericFixture',
        'title' => 'My board',
        'packageID' => 1,
        'pageID' => PageCache::getInstance()->getPageByIdentifier('com.tinsever.forum.Board')->pageID,
        'pageObjectID' => $board->boardID,
    ]);
    $items->setMenuItems($items->getObjects() + [$custom->itemID => $custom]);

    $event = new ControllerCollecting();
    EventHandler::getInstance()->fire($event);
    $endpoints = array_filter($event->getControllers(), static fn($c) => $c instanceof GetUnreadThreadBadges);
    expectSame(1, count($endpoints), 'Menu endpoint registered in Core');
    $endpoint = reset($endpoints);
    $badges = static function () use ($endpoint): array {
        $response = $endpoint(new ServerRequest(), []);

        return json_decode((string)$response->getBody(), true, flags: JSON_THROW_ON_ERROR)['badges'];
    };

    $unread = 'com.tinsever.forum.UnreadThreadList';
    $menu = $badges();
    expectSame('1', $menu[$unread]['count'], 'Menu endpoint returns the unread count');
    expectSame(true, str_contains($menu[$unread]['label'], '1'), 'Accessible menu label includes the count');
    expectSame(FORUM_MENU_SHOW_UNREAD_COUNT ? '1' : null, $menu['com.tinsever.forum.BoardList']['count'] ?? null, 'Forum badge follows its setting');
    BoardStatusHandler::saveStatus($board->boardID, 'ignoring');
    $ignored = $badges();
    expectSame(null, $ignored[$unread], 'Ignoring the last unread board removes the badge');
    expectSame('1', $ignored[$custom->identifier]['count'], 'The custom link keeps the board-specific count');
    expectSame(true, str_starts_with($ignored[$custom->identifier]['label'], 'My board '), 'The custom label uses the link title');
    BoardStatusHandler::saveStatus($board->boardID, null);
    expectSame('1', $badges()[$unread]['count'], 'Restoring the board restores the badge');
    (new ThreadAction([$thread], 'markAsRead'))->executeAction();
    $read = $badges();
    expectSame(null, $read[$unread], 'Reading the final thread removes the badge');
    expectSame(null, $read[$custom->identifier], 'Reading the thread also clears the custom badge');
    $view = new TaggedThreadListView([$tag->tagID]);
    expectSame(false, str_contains($view->renderItems(), '/mark-as-read'), 'No read button on a read tag result');
}
