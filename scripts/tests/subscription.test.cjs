const assert = require("node:assert/strict");
const { readFileSync } = require("node:fs");
const { join } = require("node:path");
const { test } = require("node:test");
const { setImmediate } = require("node:timers/promises");
const { runInNewContext } = require("node:vm");

const source = readFileSync(join(__dirname, "../../forum/files/js/Forum/Ui/Subscription.js"), "utf8");

function dropdown(endpoint, statuses = ["", "watching", "ignoring"]) {
    const toggle = { dataset: {} };
    const label = { textContent: "Subscribe" };
    const icon = { setIcon(...args) { this.value = args; } };
    const buttons = statuses.map((status) => {
        const item = new EventTarget();
        item.active = status === "";
        item.classList = { toggle(name, active) { if (name === "active") item.active = active; } };
        const button = new EventTarget();
        button.dataset = { status };
        button.closest = (selector) => selector === "li" ? item : null;
        item.querySelector = (selector) => selector.startsWith("button") ? button : null;
        // Node's EventTarget does not bubble button clicks to the parent list item.
        button.addEventListener("click", () => item.dispatchEvent(new Event("click")));
        return button;
    });
    const items = buttons.map((button) => button.closest("li"));
    const menu = { querySelectorAll: (selector) => ({ li: items, "button[data-status]": buttons })[selector] ?? [] };
    const container = {
        dataset: { endpoint, status: "", labelDefault: "Subscribe", labelWatching: "Watching", labelIgnoring: "Ignored" },
        querySelector: (selector) => ({
            ".dropdownToggle": toggle,
            ".dropdownToggle fa-icon": icon,
            ".dropdownToggle span": label,
            ".dropdownMenu": toggle.dataset.target ? null : menu,
        })[selector],
        querySelectorAll: (selector) => toggle.dataset.target ? [] : menu.querySelectorAll(selector.replace(".dropdownMenu ", "")),
    };
    return {
        container, toggle, menu, label, icon,
        click(status, keyboard = false) {
            const button = buttons.find((button) => button.dataset.status === status);
            // WCF activates the focused list item directly when Enter is pressed.
            const target = keyboard ? button.closest("li") : button;
            target.dispatchEvent(new Event("click"));
        },
        active: () => statuses.filter((_, i) => items[i].active),
    };
}

function page(...dropdowns) {
    const menus = new Map();
    const requests = [];
    const pending = [];
    let successes = 0;
    let refreshes = 0;
    const modules = {
        exports: {},
        "Forum/Ui/UnreadBadges": { refresh() { refreshes++; } },
        "WoltLabSuite/Core/Ui/Dropdown/Simple": { getDropdownMenu: (id) => menus.get(id) },
        "WoltLabSuite/Core/Helper/PromiseMutex": {
            promiseMutex(callback) {
                let busy = false;
                return (...args) => {
                    if (busy) return false;
                    busy = true;
                    void callback(...args).finally(() => { busy = false; });
                    return true;
                };
            },
        },
        "WoltLabSuite/Core/Ajax/Backend": {
            prepareRequest: (url) => ({
                post: ({ status }) => ({
                    fetchAsJson() {
                        requests.push([url, status]);
                        return new Promise((resolve) => pending.push(resolve));
                    },
                }),
            }),
        },
        "WoltLabSuite/Core/Component/Snackbar": { showDefaultSuccessSnackbar() { successes++; } },
    };
    runInNewContext(source, {
        document: { querySelectorAll: (selector) => selector === ".forumSubscription" ? dropdowns.map((d) => d.container) : [] },
        define: (deps, factory) => factory(...deps.map((name) => modules[name])),
    });
    function bootstrap() {
        // WCF moves the same menu into its overlay and links it through the toggle.
        dropdowns.forEach(({ toggle, menu }, i) => {
            toggle.dataset.target = "wcf" + i;
            menus.set(toggle.dataset.target, menu);
        });
    }
    async function respond(body) {
        assert.ok(pending.length, "expected a pending subscription request");
        pending.shift()(body);
        await setImmediate();
    }
    return { setup: modules.exports.setup, bootstrap, requests, respond, successes: () => successes, refreshes: () => refreshes };
}

for (const path of ["threads/42", "boards/7"]) {
    test(`${path} updates its relocated subscription menu once per selection`, async () => {
        const endpoint = `/forum/${path}/subscription`;
        const view = dropdown(endpoint);
        const app = page(view);
        app.bootstrap();
        app.setup();
        app.setup();

        const expected = [];
        for (const [status, label, icon, keyboard] of [
            ["ignoring", "Ignored", ["eye-slash", false], false],
            ["watching", "Watching", ["bookmark", true], true],
            ["", "Subscribe", ["bookmark", false], false],
        ]) {
            view.click(status, keyboard);
            assert.equal(app.successes(), expected.length);
            expected.push([endpoint, status]);
            assert.deepEqual(app.requests, expected);
            await app.respond({ status });
            assert.deepEqual(view.active(), [status]);
            assert.equal(view.container.dataset.status, status);
            assert.equal(view.label.textContent, label);
            assert.deepEqual(view.icon.value, icon);
            assert.equal(app.successes(), expected.length);
            assert.equal(app.refreshes(), Math.min(2, expected.length), "only changes to the ignore status affect the menu");
        }
    });
}

test("a menu moved after setup still highlights the selected entry", async () => {
    const view = dropdown("/forum/boards/8/subscription", ["", "watching"]);
    const app = page(view);
    app.setup();
    app.bootstrap();
    view.click("watching");
    await app.respond({ status: "watching" });
    assert.deepEqual(view.active(), ["watching"]);
});

test("concurrent clicks are blocked only within the same dropdown", async () => {
    const thread = dropdown("/forum/threads/3/subscription");
    const board = dropdown("/forum/boards/9/subscription");
    const app = page(thread, board);
    app.setup();
    app.bootstrap();
    thread.click("ignoring");
    thread.click("ignoring");
    board.click("watching");
    assert.deepEqual(app.requests, [["/forum/threads/3/subscription", "ignoring"], ["/forum/boards/9/subscription", "watching"]]);
    await app.respond({ status: "ignoring" });
    assert.deepEqual(thread.active(), ["ignoring"]);
    assert.deepEqual(board.active(), [""]);
    await app.respond({ status: "watching" });
    assert.deepEqual(board.active(), ["watching"]);
});

test("an aborted request leaves the selection unchanged and allows a retry", async () => {
    const view = dropdown("/forum/threads/3/subscription");
    const app = page(view);
    app.setup();
    view.click("ignoring");
    await app.respond(undefined);
    assert.deepEqual(view.active(), [""]);
    assert.equal(app.successes(), 0);
    assert.equal(app.refreshes(), 0);

    view.click("ignoring");
    await app.respond({ status: "ignoring" });
    assert.deepEqual(view.active(), ["ignoring"]);
    assert.equal(app.successes(), 1);
});
