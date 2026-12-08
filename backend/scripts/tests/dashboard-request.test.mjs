import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {createServer} from 'node:http';
import {test} from 'node:test';
import vm from 'node:vm';

test('dashboard fetch preserves form data, login redirects and cancelled reads', async t => {
    const server = createServer(async (request, response) => {
        if (request.url === '/private') {
            response.writeHead(302, {Location: '/login'}).end();
            return;
        }
        if (request.url === '/forbidden') {
            response.writeHead(403, {'Content-Type': 'application/json'}).end('{}');
            return;
        }
        const chunks = [];
        for await (const chunk of request) chunks.push(chunk);
        response.setHeader('Content-Type', 'application/json');
        response.end(JSON.stringify({body: Buffer.concat(chunks).toString(), type: request.headers['content-type']}));
    });
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    t.after(() => { server.closeAllConnections(); server.close(); });
    const origin = `http://127.0.0.1:${server.address().port}`;
    const globals = {
        fetch, Request, Response, Headers, FormData, URL, URLSearchParams, Blob, AbortController,
        TextEncoder, ReadableStream, setTimeout, clearTimeout, queueMicrotask,
        location: new URL(origin), navigator: {product: 'test'},
    };
    globals.window = globals;
    vm.runInNewContext(await readFile(new URL('../../public/admin/assets/js/request.js', import.meta.url), 'utf8'), globals);
    const api = globals.RoknAdminRequest;
    const body = new FormData();
    body.append('course', '42');
    const saved = await api.request(origin + '/course', {method: 'POST', body});
    assert.match(saved.type, /^multipart\/form-data; boundary=/);
    assert.match(saved.body, /name="course"\r\n\r\n42/);
    await assert.rejects(api.request(origin + '/private'), {status: 401});
    await assert.rejects(api.request(origin + '/forbidden'), {
        status: 403,
        message: 'هذا الإجراء غير متاح لحسابك',
    });
    const controller = new AbortController();
    controller.abort();
    await assert.rejects(api.request(origin, {signal: controller.signal}), {code: 'cancelled'});
});
