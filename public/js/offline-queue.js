/**
 * Offline submission queue (I6).
 *
 * Holds state-changing API requests that could not be sent because the device was offline, and
 * sends them later, in the order they were made.
 *
 * What is stored: the URL, method, JSON body and Content-Type of each request. Nothing else. The
 * bearer token and CSRF token are never stored; the page supplies fresh ones when it flushes. That
 * is why the service worker only asks an open page to flush (see sw.js) and does not send requests
 * itself.
 *
 * Works in the page, in a service worker (via importScripts) and under Jest. The storage is
 * injectable: the default is IndexedDB, and an in-memory store is used when IndexedDB is missing.
 */
(function (root) {
    'use strict';

    var DB_NAME = 'tpt-offline';
    var STORE_NAME = 'outbox';
    var MAX_ITEMS = 100;
    var MAX_BODY_BYTES = 256 * 1024;
    var UNSAFE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /** Reduce a promise-returning IndexedDB request to a promise. */
    function promisify(request) {
        return new Promise(function (resolve, reject) {
            request.onsuccess = function () { resolve(request.result); };
            request.onerror = function () { reject(request.error); };
        });
    }

    /** Storage backed by IndexedDB. Each record is { id, url, method, contentType, body, queuedAt }. */
    function indexedDBStore(indexedDB) {
        var dbPromise = null;

        function db() {
            if (!dbPromise) {
                dbPromise = new Promise(function (resolve, reject) {
                    var open = indexedDB.open(DB_NAME, 1);
                    open.onupgradeneeded = function () {
                        open.result.createObjectStore(STORE_NAME, { keyPath: 'id', autoIncrement: true });
                    };
                    open.onsuccess = function () { resolve(open.result); };
                    open.onerror = function () { reject(open.error); };
                });
            }
            return dbPromise;
        }

        async function tx(mode, fn) {
            var database = await db();
            var transaction = database.transaction(STORE_NAME, mode);
            return fn(transaction.objectStore(STORE_NAME));
        }

        return {
            add: function (record) { return tx('readwrite', function (s) { return promisify(s.add(record)); }); },
            all: function () { return tx('readonly', function (s) { return promisify(s.getAll()); }); },
            remove: function (id) { return tx('readwrite', function (s) { return promisify(s.delete(id)); }); },
            clear: function () { return tx('readwrite', function (s) { return promisify(s.clear()); }); }
        };
    }

    /** In-memory storage, for tests and for environments without IndexedDB. */
    function memoryStore() {
        var records = [];
        var nextId = 1;
        return {
            add: async function (record) {
                var stored = Object.assign({}, record, { id: nextId++ });
                records.push(stored);
                return stored.id;
            },
            all: async function () { return records.map(function (r) { return Object.assign({}, r); }); },
            remove: async function (id) { records = records.filter(function (r) { return r.id !== id; }); },
            clear: async function () { records = []; }
        };
    }

    function defaultStore() {
        var idb = root.indexedDB || (typeof self !== 'undefined' && self.indexedDB);
        return idb ? indexedDBStore(idb) : memoryStore();
    }

    function OfflineQueue(options) {
        var opts = options || {};
        this.store = opts.store || defaultStore();
        this.maxItems = opts.maxItems || MAX_ITEMS;
    }

    /**
     * Add a request to the queue.
     * Refuses safe methods (nothing to replay), URLs outside the API, and bodies that are too large.
     * Returns the stored record without its body.
     */
    OfflineQueue.prototype.enqueue = async function (request) {
        var method = String(request.method || '').toUpperCase();
        if (UNSAFE_METHODS.indexOf(method) === -1) {
            throw new Error('Only ' + UNSAFE_METHODS.join(', ') + ' requests can be queued');
        }
        var url = String(request.url || '');
        if (url.indexOf('/api/') !== 0) {
            throw new Error('Only API requests (/api/...) can be queued');
        }
        var body = request.body === undefined || request.body === null ? '' : String(request.body);
        if (body.length > MAX_BODY_BYTES) {
            throw new Error('This form is too large to save offline');
        }
        var items = await this.store.all();
        if (items.length >= this.maxItems) {
            throw new Error('Too many saved requests. Connect to the internet to send them first.');
        }
        var record = {
            url: url,
            method: method,
            contentType: request.contentType || 'application/json',
            body: body,
            queuedAt: new Date().toISOString()
        };
        record.id = await this.store.add(record);
        return { id: record.id, url: record.url, method: record.method, queuedAt: record.queuedAt };
    };

    /** Number of requests waiting to be sent. */
    OfflineQueue.prototype.pending = async function () {
        return (await this.store.all()).length;
    };

    /**
     * Send queued requests in order.
     *
     * @param {Function} fetchImpl  fetch-compatible function
     * @param {Function} headersFor  async function returning the auth headers to add (token, CSRF)
     * @returns {Promise<{sent:number, rejected:Array, pending:number, stoppedReason:?string}>}
     *
     * Outcomes per request:
     *  - 2xx: removed, counted as sent.
     *  - other 4xx (except 401, 403, 408, 429): removed and listed in `rejected`. Retrying would fail
     *    the same way, so the citizen is told to check the form.
     *  - 401, 403, 408, 429, 5xx or a network error: kept, and the flush stops. Later requests keep
     *    their order.
     */
    OfflineQueue.prototype.flush = async function (fetchImpl, headersFor) {
        var items = await this.store.all();
        var result = { sent: 0, rejected: [], pending: items.length, stoppedReason: null };
        var retryable = [401, 403, 408, 429];

        for (var i = 0; i < items.length; i++) {
            var item = items[i];
            var response;
            try {
                var headers = Object.assign({ 'Content-Type': item.contentType, 'Accept': 'application/json' },
                    headersFor ? await headersFor() : {});
                response = await fetchImpl(item.url, {
                    method: item.method,
                    headers: headers,
                    body: item.body === '' ? undefined : item.body,
                    credentials: 'same-origin'
                });
            } catch (error) {
                result.stoppedReason = 'network';
                break;
            }

            if (response.ok) {
                await this.store.remove(item.id);
                result.sent++;
            } else if (response.status >= 400 && response.status < 500 && retryable.indexOf(response.status) === -1) {
                await this.store.remove(item.id);
                result.rejected.push({ id: item.id, url: item.url, status: response.status });
            } else {
                result.stoppedReason = 'http-' + response.status;
                break;
            }
        }

        result.pending = await this.pending();
        return result;
    };

    /** Remove everything without sending it (for example, after the citizen signs out). */
    OfflineQueue.prototype.clear = async function () {
        await this.store.clear();
    };

    OfflineQueue.MAX_BODY_BYTES = MAX_BODY_BYTES;
    OfflineQueue.memoryStore = memoryStore;

    root.OfflineQueue = OfflineQueue;
    /* global module */
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = OfflineQueue;
    }
})(typeof globalThis !== 'undefined' ? globalThis : (typeof self !== 'undefined' ? self : this));
