import {test} from '@playwright/test';
import {once} from 'node:events';
import {fileURLToPath} from 'node:url';

export function serveStudio(server) {
    test.beforeEach(async ({page}) => {
        await page.route('**/js/app.js', route => route.fulfill({
            contentType: 'text/javascript',
            path: fileURLToPath(new URL('../../public/js/app.js', import.meta.url)),
        }));
    });
    test.beforeAll(async () => {
        const listening = once(server, 'listening');
        server.listen(0, '127.0.0.1');
        await listening;
    });
    test.afterAll(async () => {
        server.closeAllConnections();
        await new Promise((resolve, reject) => server.close(error => error ? reject(error) : resolve()));
    });
}

export const modalEvents = `<script>
for (const [name, hidden] of [['open-modal', false], ['close-modal', true]]) {
    window.addEventListener(name, ({detail}) => {
        document.getElementById(detail.id).hidden = hidden;
    });
}
</script>`;
