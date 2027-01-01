// Runs a page script in Node with a minimal stand in for a browser, and
// prints the requests it made.
//
// Usage: node browser_tests_harness.js <script file> <response file>
//
// Every request is answered with the JSON in the response file. The output
// is one line of JSON with the method, address, and body of each request,
// and any error the script logged.
'use strict';
const fs = require('fs');
const vm = require('vm');

const script = fs.readFileSync(process.argv[2], 'utf8');
const response = fs.readFileSync(process.argv[3], 'utf8');
const requests = [];
const errors = [];
const cookies = new Map();
const stored = new Map();

class XMLHttpRequest {
    constructor() { this.withCredentials = false; }
    open(method, url) { this.method = method; this.url = url; }
    setRequestHeader() {}
    send(body) {
        requests.push({ method: this.method, url: this.url, body: body });
        setImmediate(() => {
            this.status = 200;
            this.responseText = response;
            this.onload();
        });
    }
}

const context = vm.createContext({
    console: {
        log: (...a) => errors.push(a.join(' ')),
        warn: (...a) => errors.push(a.join(' ')),
        error: (...a) => errors.push(a.join(' '))
    },
    document: {
        get cookie() {
            return Array.from(cookies, ([name, value]) => name + '=' + value).join('; ');
        },
        set cookie(pair) {
            const at = pair.indexOf('=');
            cookies.set(pair.slice(0, at), pair.slice(at + 1).split(';')[0]);
        }
    },
    sessionStorage: {
        getItem: (key) => stored.has(key) ? stored.get(key) : null,
        setItem: (key, value) => { stored.set(key, String(value)); },
        removeItem: (key) => { stored.delete(key); },
        key: (index) => Array.from(stored.keys())[index] || null,
        get length() { return stored.size; }
    },
    navigator: { userAgent: 'node' },
    XMLHttpRequest: XMLHttpRequest,
    setTimeout: setTimeout,
    clearTimeout: clearTimeout,
    addEventListener: () => {},
    removeEventListener: () => {}
});
vm.runInContext('var window = this;', context);
vm.runInContext(script, context, { filename: 'page.js' });

// Node exits once no timer or answer is left, when the script is done.
process.on('exit', () => {
    process.stdout.write(JSON.stringify({ requests: requests, errors: errors }) + '\n');
});
