// Small DOM/fetch mocks exercise the dashboard module without a live server.
// Run: node tests/dashboard-ui.test.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require('node:path').join(__dirname, '../public/gateway-dashboard.js'), 'utf8');

function element(extra = {}) {
    return Object.assign({
        disabled: false, hidden: false, checked: false, textContent: '',
        dataset: {}, isConnected: true,
        setAttribute() {}, removeAttribute() {}, replaceWith(next) { this.replaced = next; },
        classList: {toggle() {}},
        querySelector() { return null; },
    }, extra);
}

(async () => {
    const notice = element(), summary = element(), nextSummary = element({textContent:'1 active account'});
    function card(id, active) {
        const badges = element(), actions = element(), message = element();
        return element({
            dataset: {accountSyncCard:id, accountActive:active},
            querySelector(selector) {
                return {'[data-account-sync-badges]':badges,'[data-account-sync-actions]':actions,'[data-account-action-message]':message}[selector];
            },
        });
    }
    const old = [card('1','1'),card('2','1')];
    const next = [card('1','0'),card('2','1')];
    const button = element();
    const handlers = {};
    const root = element({
        querySelector(selector) { return selector === '[data-account-sync-summary]' ? summary : notice; },
        querySelectorAll(selector) { return selector === '[data-account-sync-card]' ? old : [button]; },
        addEventListener(event, cb) { handlers[event] = cb; },
    });
    const updated = {
        querySelector() { return nextSummary; },
        querySelectorAll() { return next; },
    };
    const page = {querySelector() { return updated; }};
    const requests = [];
    const context = {
        document: {querySelector: selector => selector === '[data-account-sync-root]' ? root : null, importNode: node => node},
        location: {href:'https://example.test/accounts',replace: () => assert.fail('No full reload expected')},
        URL, Date,
        FormData: class {},
        DOMParser: class {parseFromString() { return page; }},
        fetch: async (url, options) => {
            requests.push({url, options});
            if (options.method === 'POST') return {ok:true,json:async()=>({message:'Account disabled.'})};
            return {ok:true,text:async()=>'<html></html>'};
        },
    };
    vm.runInNewContext(source, context);
    const form = {action:'https://example.test/accounts/1/toggle',closest: selector => selector === 'form[data-account-action]' ? form : old[0]};
    await handlers.submit({target:form,preventDefault(){}});
    assert.equal(requests.length,2);
    assert.equal(requests[0].options.headers.Accept,'application/json');
    assert.equal(requests[1].options.cache,'no-store');
    assert.equal(old[0].dataset.accountActive,'0');
    assert.equal(old[1].querySelector('[data-account-sync-actions]').replaced,next[1].querySelector('[data-account-sync-actions]'));
    assert.equal(summary.replaced,nextSummary);
    assert.equal(old[0].querySelector('[data-account-action-message]').textContent,'Account disabled.');
    assert.equal(button.disabled,false);
    console.log('PASS: account update syncs server controls across cards without document navigation');

    // Exercise page and all-filter selections with an explicit snapshot
    // containing IDs from other pages; neither action selects a protected row.
    const row1 = element({value:'1',matches:sel=>sel==='[data-order-check]'});
    const row2 = element({value:'2',matches:sel=>sel==='[data-order-check]'});
    const header = element({matches:sel=>sel==='[data-order-page-select]'});
    const count = element(), del = element(), clear = element();
    const all = element({dataset:{orderEligibleIds:'1,2,3,4'}});
    const search = element({value:''});
    const form2 = element({elements:{namedItem:()=>search},matches:sel=>sel==='[data-order-search]',querySelectorAll:()=>[],prepend(){}});
    const results2 = element({
        querySelectorAll:()=>[row1,row2],
        querySelector:selector=>({
            '[data-order-page-select]':header,'[data-order-selected-count]':count,
            '[data-order-delete]':del,'[data-order-deselect]':clear,'[data-order-select-all]':all,
        })[selector] || null
    });
    const orderHandlers = {};
    const root2 = {
        querySelector: sel=>({
            '[data-order-search]':form2,'[data-order-results]':results2,'[data-order-feedback]':element(),
        })[sel],
        addEventListener:(name,cb)=>orderHandlers[name]=cb,
    };
    const searchRequests = [];
    const historyUpdates = [];
    const newPage = {querySelector:sel=>sel==='[data-orders-page]'?root2:null};
    vm.runInNewContext(source,{
        document:{querySelector:sel=>sel==='[data-orders-page]'?root2:null,importNode:node=>node,activeElement:search},
        window:{addEventListener(){}}, Set, URL, URLSearchParams, AbortController, clearTimeout, setTimeout,
        location:{href:'https://example.test/orders?environment=live&status=pending&page=2',origin:'https://example.test'},
        history:{replaceState:(_state,_title,url)=>historyUpdates.push(url)},
        FormData:class { *[Symbol.iterator]() { yield ['environment','live']; yield ['status','pending']; yield ['q',search.value]; }},
        DOMParser:class {parseFromString(){ return newPage; }},
        fetch:async(url,options)=>{searchRequests.push({url,options}); return {ok:true,text:async()=>'<html></html>'};},
    });
    assert.equal(del.disabled,true);
    header.checked=true;
    orderHandlers.change({target:header});
    assert.equal(count.textContent,'2 selected');
    assert.equal(row1.checked,true);
    assert.equal(del.disabled,false);
    orderHandlers.click({target:{closest:sel=>sel==='[data-order-select-all]'?all:null}});
    assert.equal(count.textContent,'4 selected');
    row1.checked=false;
    orderHandlers.change({target:row1});
    assert.equal(count.textContent,'3 selected');
    orderHandlers.click({target:{closest:sel=>sel==='[data-order-deselect]'?clear:null}});
    assert.equal(count.textContent,'0 selected');
    assert.equal(del.disabled,true);
    console.log('PASS: page selection, all matching selection, deselection and protected submit state');
    search.value='ORD123';
    await orderHandlers.submit({target:form2,preventDefault(){}});
    await new Promise(resolve=>setTimeout(resolve,5));
    assert.equal(searchRequests.length,1);
    assert.equal(searchRequests[0].url.searchParams.get('q'),'ORD123');
    assert.equal(searchRequests[0].url.searchParams.get('status'),'pending');
    assert.equal(searchRequests[0].url.searchParams.has('page'),false);
    assert.equal(searchRequests[0].options.cache,'no-store');
    assert.equal(historyUpdates.length,1);
    console.log('PASS: live search keeps filter, resets pagination and replaces URL without navigation');
})().catch(error => { console.error(error); process.exitCode=1; });
