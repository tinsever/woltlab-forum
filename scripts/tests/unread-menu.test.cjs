const assert = require("node:assert/strict");
const { readFileSync } = require("node:fs");
const { join } = require("node:path");
const { test } = require("node:test");
const { setImmediate } = require("node:timers/promises");
const { runInNewContext } = require("node:vm");

const source = readFileSync(join(__dirname, "../../forum/files/js/Forum/Ui/UnreadBadges.js"), "utf8");

function link(className) {
    return {
        badge: null,
        attributes: {},
        setAttribute(name, value) { this.attributes[name] = value; },
        removeAttribute(name) { delete this.attributes[name]; },
        querySelector(selector) { return selector === "." + className ? this.badge : null; },
        append(badge) {
            assert.equal(this.badge, null);
            assert.ok(badge.className.split(" ").includes(className));
            badge.remove = () => { this.badge = null; };
            this.badge = badge;
        },
    };
}

function page(paginated = false) {
    const desktop = link("boxMenuLinkOutstandingItems");
    const mobile = link("pageMenuMainItemCounter");
    const row = new EventTarget();
    row.isConnected = true;
    const list = new EventTarget();
    list.id = "threads_items";
    row.closest = (selector) => paginated && selector === ".forumUnreadThreadList" ? list : null;
    const pagination = { count: 2, page: 2, jumpToPage(number) { this.page = number; } };
    const requests = [];
    const timeouts = new Set();
    let onMobileLink;
    const modules = {
        exports: {},
        "WoltLabSuite/Core/Helper/Selector": {
            wheneverFirstSeen(selector, callback) {
                if (selector === ".pageMenuMainItemLink[data-identifier]") onMobileLink = callback;
                if (selector === ".listView__items.forumThreadList .listView__item") callback(row);
                if (selector === ".listView__items.forumThreadList") callback(list);
                if (paginated && selector === ".listView__items.forumUnreadThreadList") callback(list);
            },
        },
        "WoltLabSuite/Core/Ajax/Backend": {
            prepareRequest(url) {
                assert.equal(url, "/rpc/forum/threads/unread-badges");
                return {
                    get() { return this; },
                    disableLoadingIndicator() { return this; },
                    fetchAsJson() { return new Promise((resolve, reject) => requests.push({ resolve, reject })); },
                };
            },
        },
    };
    runInNewContext(source, {
        document: {
            getElementById: (id) => id === "threads_pagination" ? pagination : null,
            createElement: () => ({ attributes: {}, setAttribute(name, value) { this.attributes[name] = value; } }),
            querySelector: (selector) => selector === '[data-identifier="com.tinsever.forum.BoardList"] > .boxMenuLink'
                ? { getAttribute: (name) => name === "aria-label" ? "Forum (1 Eintrag)" : null } : null,
            querySelectorAll: (selector) => ({
                '[data-identifier="custom.7"] > .boxMenuLink': [desktop],
                '.pageMenuMainItemLink[data-identifier="custom.7"]': [mobile],
            })[selector] ?? [],
        },
        window: { WSC_RPC_API_URL: "/rpc/" },
        CustomEvent: Event,
        setTimeout(callback) { timeouts.add(callback); return callback; },
        clearTimeout(callback) { timeouts.delete(callback); },
        MutationObserver: class {
            constructor(callback) { this.callback = callback; }
            observe(target) { target.changed = this.callback; }
            disconnect() {}
        },
        CSS: { escape: (value) => value },
        define: (deps, factory) => factory(...deps.map((name) => modules[name])),
    });
    modules.exports.setup();
    async function respond(count) {
        const value = count ? { count, label: "Forum (" + count + ")" } : null;
        requests.shift().resolve({ badges: { "custom.7": value } });
        await setImmediate();
    }
    function check(count) {
        for (const item of [desktop, mobile]) {
            if (count) {
                assert.equal(item.badge?.textContent, count);
                assert.equal(item.badge.attributes["aria-hidden"], "true");
                assert.equal(item.attributes["aria-label"], "Forum (" + count + ")");
            } else {
                assert.equal(item.badge, null);
                assert.equal(item.attributes["aria-label"], undefined);
            }
        }
    }
    function openMenu(identifier) {
        const item = link("pageMenuMainItemCounter");
        item.dataset = { identifier };
        onMobileLink(item);
        return item;
    }
    return { row, list, pagination, requests, timeouts, respond, check, openMenu, refresh: modules.exports.refresh };
}

test("reading the last row of page two refills the unread list and returns to page one", async () => {
    const app = page(true);
    let refills = 0;
    app.list.addEventListener("interaction:invalidate-all", () => refills++);
    app.row.dispatchEvent(new Event("interaction:invalidate"));
    assert.equal(refills, 1);
    assert.equal(app.requests.length, 1);
    app.pagination.count = 1;
    app.pagination.changed();
    app.list.changed();
    assert.equal(app.pagination.page, 1);
    await app.respond("5");
    app.check("5");
    app.row.dispatchEvent(new Event("interaction:invalidate"));
    assert.equal(refills, 1);
    await app.respond("4");
    app.check("4");
});

test("parallel read actions share one trailing page reload and recover if the list request fails", async () => {
    const app = page(true);
    let refills = 0;
    app.list.addEventListener("interaction:invalidate-all", () => refills++);
    for (let i = 0; i < 3; i++) {
        app.row.dispatchEvent(new Event("interaction:invalidate"));
    }
    assert.equal(refills, 1);
    await app.respond("9");
    await app.respond("7");
    app.check("7");
    app.list.changed();
    assert.equal(refills, 2);
    assert.equal(app.timeouts.size, 1);
    for (const timeout of app.timeouts) timeout();
    app.row.dispatchEvent(new Event("interaction:invalidate"));
    assert.equal(refills, 3);
    app.list.changed();
    assert.equal(app.timeouts.size, 0);
    await app.respond("6");
    app.check("6");
});

test("desktop and mobile badges disappear at zero and return with the translated label", async () => {
    const app = page();
    for (const count of ["1,234", "1", null, "1"]) {
        app.row.dispatchEvent(new Event("interaction:invalidate"));
        await app.respond(count);
        app.check(count);
    }
});

test("a mobile menu opened later gets the current labels without another request", async () => {
    const app = page();
    const initial = app.openMenu("com.tinsever.forum.BoardList");
    assert.equal(initial.attributes["aria-label"], "Forum (1 Eintrag)");
    void app.refresh();
    await app.respond("2");
    const custom = app.openMenu("custom.7");
    assert.equal(custom.badge.textContent, "2");
    assert.equal(custom.attributes["aria-label"], "Forum (2)");
    assert.equal(app.requests.length, 0);
});

test("changes during a refresh discard stale data and share one follow-up request", async () => {
    const app = page();
    app.row.dispatchEvent(new Event("interaction:invalidate"));
    app.row.dispatchEvent(new Event("interaction:remove"));
    app.list.dispatchEvent(new Event("interaction:invalidate-all"));
    assert.equal(app.requests.length, 1);
    await app.respond("2");
    app.check(null);
    assert.equal(app.requests.length, 1);
    await app.respond("1");
    app.check("1");
    assert.equal(app.requests.length, 0);
});

test("aborted and failed refreshes preserve the current count and allow a retry", async () => {
    const app = page();
    void app.refresh();
    await app.respond("3");
    const aborted = app.refresh();
    app.requests.shift().resolve(undefined);
    await aborted;
    app.check("3");
    const failed = app.refresh();
    app.requests.shift().reject(new Error("not available"));
    await assert.rejects(failed, /not available/);
    app.check("3");
    void app.refresh();
    await app.respond(null);
    app.check(null);
});
