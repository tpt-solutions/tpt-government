/**
 * Tests for public/js/offline-queue.js (I6).
 */
const OfflineQueue = require('../../../public/js/offline-queue.js');

function response(status) {
    return { ok: status >= 200 && status < 300, status };
}

function newQueue(opts = {}) {
    return new OfflineQueue({ store: OfflineQueue.memoryStore(), ...opts });
}

describe('OfflineQueue.enqueue', () => {
    test('stores a POST to the API and reports it as pending', async () => {
        const queue = newQueue();
        const saved = await queue.enqueue({ url: '/api/applications', method: 'post', body: '{"a":1}' });

        expect(saved).toEqual(expect.objectContaining({ url: '/api/applications', method: 'POST' }));
        expect(await queue.pending()).toBe(1);
    });

    test('refuses safe methods, which have nothing to replay', async () => {
        const queue = newQueue();
        await expect(queue.enqueue({ url: '/api/services', method: 'GET' })).rejects.toThrow(/Only/);
        expect(await queue.pending()).toBe(0);
    });

    test('refuses URLs outside the API', async () => {
        const queue = newQueue();
        await expect(queue.enqueue({ url: 'https://evil.example/collect', method: 'POST' })).rejects.toThrow(/API/);
    });

    test('refuses a body over the size limit', async () => {
        const queue = newQueue();
        const big = 'x'.repeat(OfflineQueue.MAX_BODY_BYTES + 1);
        await expect(queue.enqueue({ url: '/api/x', method: 'POST', body: big })).rejects.toThrow(/too large/);
    });

    test('refuses once the queue is full', async () => {
        const queue = newQueue({ maxItems: 2 });
        await queue.enqueue({ url: '/api/a', method: 'POST' });
        await queue.enqueue({ url: '/api/b', method: 'POST' });
        await expect(queue.enqueue({ url: '/api/c', method: 'POST' })).rejects.toThrow(/Too many/);
    });

    test('stores no credentials, even if the caller passes them', async () => {
        const store = OfflineQueue.memoryStore();
        const queue = new OfflineQueue({ store });
        await queue.enqueue({
            url: '/api/applications', method: 'POST', body: '{}',
            headers: { Authorization: 'Bearer secret', Cookie: 'sid=1' },
            csrfToken: 'token',
        });

        const [record] = await store.all();
        expect(Object.keys(record).sort()).toEqual(['body', 'contentType', 'id', 'method', 'queuedAt', 'url']);
        expect(JSON.stringify(record)).not.toMatch(/secret|sid=1|token/);
    });
});

describe('OfflineQueue.flush', () => {
    test('sends queued requests in the order they were made and empties the queue', async () => {
        const queue = newQueue();
        await queue.enqueue({ url: '/api/one', method: 'POST', body: '1' });
        await queue.enqueue({ url: '/api/two', method: 'PUT', body: '2' });

        const calls = [];
        const fetchImpl = jest.fn(async (url, init) => { calls.push([url, init.method]); return response(201); });
        const result = await queue.flush(fetchImpl, async () => ({ 'X-CSRF-Token': 'fresh' }));

        expect(calls).toEqual([['/api/one', 'POST'], ['/api/two', 'PUT']]);
        expect(fetchImpl.mock.calls[0][1].headers['X-CSRF-Token']).toBe('fresh');
        expect(result).toEqual({ sent: 2, rejected: [], pending: 0, stoppedReason: null });
    });

    test('keeps a request and stops on a network error, so order is preserved', async () => {
        const queue = newQueue();
        await queue.enqueue({ url: '/api/one', method: 'POST' });
        await queue.enqueue({ url: '/api/two', method: 'POST' });

        const fetchImpl = jest.fn().mockRejectedValueOnce(new TypeError('Failed to fetch'));
        const result = await queue.flush(fetchImpl);

        expect(fetchImpl).toHaveBeenCalledTimes(1);
        expect(result).toMatchObject({ sent: 0, pending: 2, stoppedReason: 'network' });
    });

    test.each([401, 403, 408, 429, 500, 503])('keeps the queue and stops on HTTP %i', async (status) => {
        const queue = newQueue();
        await queue.enqueue({ url: '/api/one', method: 'POST' });
        await queue.enqueue({ url: '/api/two', method: 'POST' });

        const fetchImpl = jest.fn().mockResolvedValue(response(status));
        const result = await queue.flush(fetchImpl);

        expect(fetchImpl).toHaveBeenCalledTimes(1);
        expect(result.pending).toBe(2);
        expect(result.stoppedReason).toBe(`http-${status}`);
    });

    test('drops a request the server rejects as invalid, and reports it', async () => {
        const queue = newQueue();
        await queue.enqueue({ url: '/api/bad', method: 'POST' });
        await queue.enqueue({ url: '/api/good', method: 'POST' });

        const fetchImpl = jest.fn()
            .mockResolvedValueOnce(response(422))
            .mockResolvedValueOnce(response(200));
        const result = await queue.flush(fetchImpl);

        expect(result.rejected).toEqual([expect.objectContaining({ url: '/api/bad', status: 422 })]);
        expect(result.sent).toBe(1);
        expect(result.pending).toBe(0);
    });

    test('an empty queue sends nothing', async () => {
        const fetchImpl = jest.fn();
        const result = await newQueue().flush(fetchImpl);
        expect(fetchImpl).not.toHaveBeenCalled();
        expect(result).toEqual({ sent: 0, rejected: [], pending: 0, stoppedReason: null });
    });

    test('clear() removes everything without sending', async () => {
        const queue = newQueue();
        await queue.enqueue({ url: '/api/one', method: 'POST' });
        await queue.clear();
        expect(await queue.pending()).toBe(0);
    });
});
