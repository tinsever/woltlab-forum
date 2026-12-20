<?php

namespace forum\system\event\listener;

use forum\system\cache\runtime\ThreadRuntimeCache;
use wcf\system\event\listener\IParameterizedEventListener;

/**
 * Cached threads include the visit time of the previous user.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
final class ThreadCacheChangeUserListener implements IParameterizedEventListener
{
    #[\Override]
    public function execute($eventObj, $className, $eventName, array &$parameters)
    {
        $cache = ThreadRuntimeCache::getInstance();
        $cache->removeObjects(\array_keys($cache->getCachedObjects()));
    }
}
