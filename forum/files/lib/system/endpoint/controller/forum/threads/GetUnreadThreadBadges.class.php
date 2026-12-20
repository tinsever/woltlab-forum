<?php

namespace forum\system\endpoint\controller\forum\threads;

use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use wcf\data\menu\MenuCache;
use wcf\system\endpoint\GetRequest;
use wcf\system\endpoint\IController;
use wcf\system\exception\PermissionDeniedException;
use wcf\system\WCF;
use wcf\util\StringUtil;

/**
 * Returns the active user's counters and translated labels for the main menu.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
#[GetRequest('/forum/threads/unread-badges')]
final class GetUnreadThreadBadges implements IController
{
    #[\Override]
    public function __invoke(ServerRequestInterface $request, array $variables): ResponseInterface
    {
        if (!WCF::getUser()->userID) {
            throw new PermissionDeniedException();
        }

        $badges = [];
        $menu = MenuCache::getInstance()->getMainMenu();
        foreach ($menu?->getMenuItemNodeList() ?? [] as $item) {
            // Custom links to boards and thread lists have their own menu identifiers.
            if (!\in_array($item->getPage()?->identifier, [
                'com.tinsever.forum.Board',
                'com.tinsever.forum.BoardList',
                'com.tinsever.forum.UnreadThreadList',
            ], true)) {
                continue;
            }

            $count = $item->getOutstandingItems();
            $badges[$item->identifier] = $count ? [
                'count' => StringUtil::formatNumeric($count),
                'label' => $item->getTitle() . ' ' . WCF::getLanguage()->getDynamicVariable(
                    'wcf.page.menu.outstandingItems',
                    ['menuItemNode' => $item]
                ),
            ] : null;
        }

        return new JsonResponse(['badges' => $badges]);
    }
}
