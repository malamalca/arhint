const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const vm = require('node:vm');

test('contact search ignores stale responses and resets results for short terms', () => {
    const template = readFileSync(join(__dirname, '../../templates/Contacts/index.php'), 'utf8');
    const start = template.indexOf('var searchRequest');
    const code = template.slice(start, template.indexOf('</script>', start));
    const rendered = [];
    const requests = [];
    let timer;
    let input;

    // Run the template's input handler with controllable timers and network completion order.
    function $() {
        return {
            ready(callback) { callback(); },
            click() {},
            focus() {},
            on(event, callback) {
                assert.equal(event, 'input');
                input = callback;
                return this;
            },
            replaceWith(table) { rendered.push(table); },
        };
    }
    $.get = url => {
        const request = {
            url,
            abort() { this.aborted = true; },
            done(callback) {
                this.respond = callback;
                return this;
            },
        };
        requests.push(request);
        return request;
    };
    class DOMParser {
        parseFromString(response) {
            return { getElementById: () => response };
        }
    }
    const window = {
        setTimeout(callback) { timer = callback; },
        clearTimeout() { timer = null; },
        history: { replaceState() {} },
    };
    vm.runInNewContext(code, {
        document: {}, window, $, DOMParser, searchTimer: null,
        searchUrl: '/crm/contacts?kind=C&term=__term__', onToggleSyncable() {},
    });

    input.call({ value: 'No' });
    input.call({ value: 'Novak' });
    timer();
    assert.equal(requests.length, 1);
    input.call({ value: 'A&B' });
    assert.equal(requests[0].aborted, true);
    timer();
    assert.equal(requests[1].url, '/crm/contacts?kind=C&term=A%26B');
    requests[1].respond('new');
    requests[0].respond('late');
    assert.deepEqual(rendered, ['new']);

    for (const value of ['x', '']) {
        input.call({ value });
        timer();
        const latest = requests.at(-1);
        assert.equal(latest.url, '/crm/contacts?kind=C&term=');
        latest.respond('all');
    }
    assert.deepEqual(rendered, ['new', 'all', 'all']);
});
