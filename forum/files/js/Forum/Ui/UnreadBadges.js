/**
 * Keeps the main menu in sync after thread and subscription changes.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
define(["require", "exports", "WoltLabSuite/Core/Ajax/Backend", "WoltLabSuite/Core/Helper/Selector"], function (require, exports, Backend_1, Selector_1) {
    "use strict";
    Object.defineProperty(exports, "__esModule", { value: true });
    exports.setup = setup;
    exports.refresh = refresh;

    let loading = false;
    let pending = false;
    let badges = {};
    const refills = new WeakMap();

    function updateBadge(link, className, value) {
        let badge = link.querySelector("." + className);
        if (!value) {
            badge?.remove();
            link.removeAttribute("aria-label");
            return;
        }

        if (!badge) {
            badge = document.createElement("span");
            badge.className = className + " badge badgeUpdate";
            badge.setAttribute("aria-hidden", "true");
            link.append(badge);
        }
        badge.textContent = value.count;
        link.setAttribute("aria-label", value.label);
    }

    async function refresh() {
        // Coalesce overlapping actions. Never apply a count fetched before the
        // latest action completed, even when its row has already disappeared.
        if (loading) {
            pending = true;
            return;
        }

        loading = true;
        try {
            const response = await (0, Backend_1.prepareRequest)(window.WSC_RPC_API_URL + "forum/threads/unread-badges")
                .get()
                .disableLoadingIndicator()
                .fetchAsJson();
            if (!response || pending) {
                return;
            }

            badges = response.badges;
            for (const [identifier, value] of Object.entries(badges)) {
                const selector = '[data-identifier="' + CSS.escape(identifier) + '"]';
                document.querySelectorAll(selector + " > .boxMenuLink").forEach((link) => {
                    updateBadge(link, "boxMenuLinkOutstandingItems", value);
                });
                // Core removes a mobile counter at zero but won't recreate it.
                document.querySelectorAll(".pageMenuMainItemLink" + selector).forEach((link) => {
                    updateBadge(link, "pageMenuMainItemCounter", value);
                });
            }
        }
        finally {
            loading = false;
            if (pending) {
                pending = false;
                void refresh();
            }
        }
    }

    function getPagination(list) {
        return document.getElementById(list.id.replace(/_items$/, "_pagination"));
    }

    function refill(list) {
        // Core loads a whole page asynchronously and applies responses in arrival
        // order. Wait for the rows to be replaced before asking for another page.
        if (refills.has(list)) {
            refills.set(list, true);
            return;
        }

        refills.set(list, false);
        const finish = () => {
            observer.disconnect();
            clearTimeout(timeout);
            const again = refills.get(list);
            refills.delete(list);
            if (again) {
                refill(list);
            }
        };
        const observer = new MutationObserver(finish);
        observer.observe(list, { childList: true });
        // A failed request never replaces the rows. Allow another attempt.
        const timeout = setTimeout(finish, 15000);
        list.dispatchEvent(new CustomEvent("interaction:invalidate-all"));
    }

    function setup() {
        // Core creates the mobile links on first open, without the desktop labels.
        (0, Selector_1.wheneverFirstSeen)(".pageMenuMainItemLink[data-identifier]", (link) => {
            const identifier = link.dataset.identifier;
            if (Object.hasOwn(badges, identifier)) {
                updateBadge(link, "pageMenuMainItemCounter", badges[identifier]);
            } else if (identifier.startsWith("com.tinsever.forum.")) {
                const desktop = document.querySelector('[data-identifier="' + CSS.escape(identifier) + '"] > .boxMenuLink');
                const label = desktop?.getAttribute("aria-label");
                if (label) {
                    link.setAttribute("aria-label", label);
                }
            }
        });

        // Core invalidates a row even if the request was rejected or aborted.
        // Query the actual counts instead of decrementing them on every click.
        (0, Selector_1.wheneverFirstSeen)(".listView__items.forumThreadList .listView__item", (item) => {
            const unreadList = item.closest(".forumUnreadThreadList");
            item.addEventListener("interaction:invalidate", (event) => {
                if (unreadList && (getPagination(unreadList)?.count > 1 || !item.isConnected)) {
                    // A read row leaves this list. Refill the page and recalculate
                    // pagination instead of replacing just the disappearing row.
                    event.stopPropagation();
                    refill(unreadList);
                }
                void refresh();
            });
            item.addEventListener("interaction:remove", refresh);
        });
        (0, Selector_1.wheneverFirstSeen)(".listView__items.forumThreadList", (list) => {
            list.addEventListener("interaction:invalidate-all", () => {
                if (!refills.has(list)) {
                    void refresh();
                }
            });
        });
        (0, Selector_1.wheneverFirstSeen)(".listView__items.forumUnreadThreadList", (list) => {
            const pagination = getPagination(list);
            if (!pagination) {
                return;
            }

            // Core clamps the server result to the last page but keeps the old
            // page in the URL and in its client-side state.
            new MutationObserver(() => {
                const lastPage = Math.max(1, pagination.count);
                if (pagination.page > lastPage) {
                    pagination.jumpToPage(lastPage);
                }
            }).observe(pagination, { attributes: true, attributeFilter: ["count"] });
        });
    }
});
