const assert = require("node:assert/strict");
const { readFileSync } = require("node:fs");
const { join } = require("node:path");
const { test } = require("node:test");
const { setImmediate } = require("node:timers/promises");
const { runInNewContext } = require("node:vm");

const source = readFileSync(join(__dirname, "../../forum/files/js/Forum/Ui/Board/MarkAsRead.js"), "utf8");

function page(boardId) {
    const requests = [];
    const effects = [];
    const snackbar = new EventTarget();
    const button = {
        dataset: boardId ? { boardId } : {},
        disabled: false,
        addEventListener(type, listener) {
            assert.equal(type, "click");
            assert.equal(this.click, undefined, "setup must not register the button twice");
            this.click = listener;
        },
    };
    const announcement = {
        classList: { remove: () => effects.push("changed foreign announcement") },
        querySelector: () => null,
    };
    const modules = {
        exports: {},
        "WoltLabSuite/Core/Ajax/Backend": {
            prepareRequest: (url) => ({
                post: () => ({
                    fetchAsJson: () => new Promise((resolve, reject) => requests.push({ url, resolve, reject })),
                }),
            }),
        },
        "WoltLabSuite/Core/Component/Snackbar": {
            showDefaultSuccessSnackbar() {
                effects.push("success");
                return snackbar;
            },
        },
    };
    runInNewContext(source, {
        define: (deps, factory) => factory(...deps.map((name) => modules[name])),
        document: {
            querySelectorAll(selector) {
                if (selector === ".forumMarkAsReadButton") return [button];
                if (selector === ".forumThreadList__item--new") return [announcement];
                if (selector.includes(".newMessageBadge")) return [{ remove: () => effects.push("removed unrelated badge") }];
                return [];
            },
        },
        window: { WSC_RPC_API_URL: "/rpc/", location: { reload: () => effects.push("reload") } },
    });
    modules.exports.setup();
    modules.exports.setup();
    return { button, requests, effects, close: () => snackbar.dispatchEvent(new Event("snackbar:close")) };
}

for (const [boardId, endpoint] of [
    ["17", "/rpc/forum/boards/17/mark-as-read"],
    [undefined, "/rpc/forum/boards/mark-as-read"],
]) {
    test(`${endpoint} reloads once after confirmation without changing other threads`, async () => {
        const { button, requests, effects, close } = page(boardId);
        button.click();
        button.click();
        assert.deepEqual(requests.map(({ url }) => url), [endpoint]);
        assert.deepEqual(effects, []);

        requests[0].resolve([]);
        await setImmediate();
        assert.deepEqual(effects, ["success"]);
        button.click();
        assert.equal(requests.length, 1, "keep clicks blocked until the reload");
        close();
        close();
        assert.deepEqual(effects, ["success", "reload"]);
    });
}

test("a failed request propagates the original error and permits a retry", async () => {
    const { button, requests, effects, close } = page("17");
    const pending = button.click();
    const error = new Error("Request failed");
    requests[0].reject(error);
    await assert.rejects(pending, (reason) => reason === error);
    close();
    assert.deepEqual(effects, []);
    assert.equal(button.disabled, false);

    button.click();
    assert.equal(requests[1].url, requests[0].url);
    requests[1].resolve([]);
    await setImmediate();
    close();
    assert.deepEqual(effects, ["success", "reload"]);
});

test("an aborted WCF request does not report success or reload", async () => {
    const { button, requests, effects, close } = page();
    button.click();
    requests[0].resolve(undefined);
    await setImmediate();
    close();
    assert.deepEqual(effects, []);
    assert.equal(button.disabled, false);
});
