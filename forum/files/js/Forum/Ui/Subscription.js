/**
 * Handles the subscription dropdowns of boards and threads.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
define(["require", "exports", "WoltLabSuite/Core/Ajax/Backend", "WoltLabSuite/Core/Component/Snackbar", "WoltLabSuite/Core/Helper/PromiseMutex", "WoltLabSuite/Core/Ui/Dropdown/Simple", "Forum/Ui/UnreadBadges"], function (require, exports, Backend_1, Snackbar_1, PromiseMutex_1, Simple_1, UnreadBadges_1) {
    "use strict";
    Object.defineProperty(exports, "__esModule", { value: true });
    exports.setup = setup;

    const icons = {
        "": ["bookmark", false],
        watching: ["bookmark", true],
        ignoring: ["eye-slash", false],
    };

    async function changeStatus(container, buttons, status) {
        const response = await (0, Backend_1.prepareRequest)(container.dataset.endpoint)
            .post({ status })
            .fetchAsJson();
        if (response === undefined) {
            // WCF returns undefined when a request is aborted.
            return;
        }

        if (container.dataset.status === "ignoring" || response.status === "ignoring") {
            void (0, UnreadBadges_1.refresh)();
        }
        container.dataset.status = response.status;
        buttons.forEach((button) => {
            button.closest("li").classList.toggle("active", button.dataset.status === response.status);
        });

        const icon = container.querySelector(".dropdownToggle fa-icon");
        if (icon) {
            const [name, solid] = icons[response.status] || icons[""];
            icon.setIcon(name, solid);
        }

        const label = container.querySelector(".dropdownToggle span");
        const key = response.status ? "label" + response.status.charAt(0).toUpperCase() + response.status.slice(1) : "labelDefault";
        if (label && container.dataset[key]) {
            label.textContent = container.dataset[key];
        }

        (0, Snackbar_1.showDefaultSuccessSnackbar)();
    }

    function setup() {
        document.querySelectorAll(".forumSubscription").forEach((container) => {
            if (container.dataset.forumInitialized) {
                return;
            }

            // WCF moves the menu into its overlay during bootstrap.
            const toggle = container.querySelector(".dropdownToggle");
            const menu = (0, Simple_1.getDropdownMenu)(toggle.dataset.target) ?? container.querySelector(".dropdownMenu");
            if (!menu) {
                return;
            }
            container.dataset.forumInitialized = "true";

            const buttons = menu.querySelectorAll("button[data-status]");
            const select = (0, PromiseMutex_1.promiseMutex)((status) => changeStatus(container, buttons, status));
            buttons.forEach((button) => {
                // WCF's keyboard navigation clicks the list item directly.
                button.closest("li").addEventListener("click", () => select(button.dataset.status));
            });
        });
    }
});
