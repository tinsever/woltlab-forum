/**
 * Marks all boards or a single board as read.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
define(["require", "exports", "WoltLabSuite/Core/Ajax/Backend", "WoltLabSuite/Core/Component/Snackbar"], function (require, exports, Backend_1, Snackbar_1) {
    "use strict";
    Object.defineProperty(exports, "__esModule", { value: true });
    exports.setup = setup;

    async function markAsRead(button) {
        if (button.disabled) {
            return;
        }
        button.disabled = true;

        const boardId = button.dataset.boardId;
        const url = boardId
            ? `${window.WSC_RPC_API_URL}forum/boards/${boardId}/mark-as-read`
            : `${window.WSC_RPC_API_URL}forum/boards/mark-as-read`;

        try {
            const response = await (0, Backend_1.prepareRequest)(url).post().fetchAsJson();
            if (response === undefined) {
                // WCF returns undefined when a request is aborted.
                button.disabled = false;
                return;
            }

            // Only the server knows which announcements and unread counts changed.
            (0, Snackbar_1.showDefaultSuccessSnackbar)().addEventListener("snackbar:close", () => {
                window.location.reload();
            }, { once: true });
        }
        catch (error) {
            button.disabled = false;
            throw error;
        }
    }

    function setup() {
        document.querySelectorAll(".forumMarkAsReadButton").forEach((button) => {
            if (button.dataset.forumInitialized) {
                return;
            }
            button.dataset.forumInitialized = "true";

            button.addEventListener("click", () => markAsRead(button));
        });
    }
});
