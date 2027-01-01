// Runs the page of examples/CustomFlowElement.php in Node with a minimal
// stand in for a browser, and prints what the visitor sees.
//
// Usage: node custom_flow_element_harness.js <page URL> <settings>
//
// <settings> is JSON with the members
//   dateOfBirth  what the visitor types when asked, or null for none
//   latitude     the latitude the browser gives, or null where the visitor
//                refuses, or "missing" for a browser with no geolocation
//   cookies      the cookies the browser already holds, by name
//   stored       what the tab's session storage already holds, by key
//
// The output is one line of JSON with the questions asked, the cookies each
// update was sent with, the text of each part of the page, and the cookies
// and session storage at the end, for the next visit in the same tab.
'use strict';
const http = require('http');
const vm = require('vm');

const pageUrl = new URL(process.argv[2]);
const settings = JSON.parse(process.argv[3]);
const cookies = Object.assign({}, settings.cookies);
const questions = [];
const updates = [];
const errors = [];

const cookieHeader = () => Object.keys(cookies)
    .map((name) => name + '=' + cookies[name]).join('; ');

// Every request goes to the server the page came from, as the page names
// the address the readme serves it on.
function request(url, method, headers, body, done) {
    const asked = new URL(url, pageUrl);
    const sent = Object.assign({ 'Content-Length': Buffer.byteLength(body) }, headers);
    if (cookieHeader() !== '') {
        sent.Cookie = cookieHeader();
    }
    const call = http.request({
        host: pageUrl.hostname,
        port: pageUrl.port,
        path: asked.pathname + asked.search,
        method: method,
        headers: sent
    }, (response) => {
        let text = '';
        response.setEncoding('utf8');
        response.on('data', (part) => { text += part; });
        response.on('end', () => done(response.statusCode, text));
    });
    call.on('error', (err) => errors.push(err.message));
    call.end(body);
}

// The members of an element the page uses.
function makeElement(text) {
    const element = {
        children: [],
        own: text || '',
        appendChild(child) { element.children.push(child); return child; },
        removeChild(child) {
            element.children = element.children.filter((each) => each !== child);
            return child;
        },
        get lastElementChild() { return element.children[element.children.length - 1] || null; },
        get textContent() {
            return element.own + element.children.map((each) => each.textContent).join('');
        },
        set textContent(value) { element.children = []; element.own = String(value); }
    };
    return element;
}

class XMLHttpRequest {
    constructor() { this.withCredentials = false; this.headers = {}; }
    open(method, url) { this.method = method; this.url = url; }
    setRequestHeader(name, value) { this.headers[name] = value; }
    send(body) {
        updates.push(cookieHeader());
        request(this.url, this.method, this.headers, body, (status, text) => {
            this.status = status;
            this.responseText = text;
            this.onload();
        });
    }
}

request(pageUrl.href, 'GET', {}, '', (status, page) => {
    const elements = {};
    for (const found of page.matchAll(/<div id='([a-z]+)'>(.*?)<\/div>/gs)) {
        elements[found[1]] = makeElement('');
        if (found[2] !== '') {
            elements[found[1]].appendChild(makeElement(found[2].replace(/<[^>]*>/g, '')));
        }
    }
    const stored = new Map(Object.entries(settings.stored || {}));
    const storage = {
        getItem: (key) => stored.has(key) ? stored.get(key) : null,
        setItem: (key, value) => { stored.set(key, String(value)); },
        removeItem: (key) => { stored.delete(key); },
        key: (index) => Array.from(stored.keys())[index] || null,
        get length() { return stored.size; }
    };
    const sandbox = {
        console: { log: (...a) => errors.push(a.join(' ')), warn: () => {}, error: (...a) => errors.push(a.join(' ')) },
        document: {
            get cookie() { return cookieHeader(); },
            set cookie(pair) {
                const at = pair.indexOf('=');
                cookies[pair.slice(0, at)] = pair.slice(at + 1).split(';')[0];
            },
            getElementById: (id) => elements[id] || null,
            createElement: () => makeElement(''),
            createTextNode: (text) => makeElement(text)
        },
        // An entry can also be read and written as a property.
        sessionStorage: new Proxy(storage, {
            get: (target, key) => key in target ? target[key] : stored.get(key),
            set: (target, key, value) => { stored.set(key, String(value)); return true; }
        }),
        navigator: { userAgent: 'node' },
        prompt: (question) => { questions.push(question); return settings.dateOfBirth; },
        XMLHttpRequest: XMLHttpRequest,
        setTimeout: setTimeout,
        clearTimeout: clearTimeout,
        addEventListener: () => {},
        removeEventListener: () => {}
    };
    if (settings.latitude !== 'missing') {
        // A browser answers after the page's script has run.
        sandbox.navigator.geolocation = {
            getCurrentPosition: (got, refused) => setTimeout(() => {
                if (settings.latitude !== null) {
                    got({ coords: { latitude: settings.latitude, longitude: 0 } });
                } else if (refused) {
                    refused({ code: 1 });
                }
            }, 50)
        };
    }
    const context = vm.createContext(sandbox);
    vm.runInContext('var window = this;', context);
    for (const found of page.matchAll(/<script>(.*?)<\/script>/gs)) {
        try {
            vm.runInContext(found[1], context, { filename: 'page.js' });
        } catch (err) {
            errors.push(String(err && err.message));
        }
    }
    // Node exits once no timer or request is left, when the page is done.
    process.on('exit', () => {
        const text = {};
        Object.keys(elements).forEach((id) => { text[id] = elements[id].textContent; });
        process.stdout.write(JSON.stringify({
            status: status, questions: questions, updates: updates, text: text, errors: errors,
            cookies: cookies, stored: Object.fromEntries(stored)
        }) + '\n');
    });
});
