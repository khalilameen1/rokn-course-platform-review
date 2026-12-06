import {test} from '@playwright/test';
import {once} from 'node:events';

export function serveStudio(server) {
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
