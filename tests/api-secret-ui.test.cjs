// Synthetic DOM/fetch/clipboard test; no API credential, server or mail required.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../public/gateway-credential-secrets.js'), 'utf8');
function element(extra = {}) {
    return Object.assign({disabled:false, hidden:false, value:'', textContent:'', events:{},
        addEventListener(name, fn) { this.events[name]=fn; }, focus(){}, select(){this.selected=true;}}, extra);
}
function card(mode, available = true) {
    const nodes = {
        'value': element(), show:element({disabled:!available}), copy:element(), 'copy-label':element(),
        'otp-form':element(), otp:element(), verify:element(), cancel:element(), status:element(),
    };
    return {nodes, dataset:{requestUrl:'/request/'+mode, verifyUrl:'/verify/'+mode},
        querySelector(s) {return nodes[s.slice(13,-1)];}};
}
(async () => {
    const live = card('live'), sandbox = card('sandbox'), unavailable = card('missing', false);
    const calls=[], copied=[], docEvents={}, winEvents={}, timers=new Map();
    let counter=0, clock=1000; let failure=false;
    let delayedResolve=null;
    const document={
        hidden:false, querySelector:()=>({content:'csrf-test'}), querySelectorAll:()=>[live,sandbox,unavailable],
        addEventListener(name,fn){docEvents[name]=fn;},
    };
    const createResponse=(status,data)=>({status,ok:status>=200&&status<300,json:async()=>data});
    const context={
        document, window:{addEventListener(name,fn){winEvents[name]=fn;}},
        navigator:{clipboard:{writeText:async value=>{copied.push(value);}}},
        Date:{now:()=>clock}, Error,
        setTimeout:(fn,ms)=>{timers.set(++counter,{fn,ms});return counter;},
        clearTimeout:id=>timers.delete(id),
        fetch:async (url,options)=>{
            calls.push({url,options});
            if(url.includes('/request/')) return createResponse(200,{challenge_id:'a'.repeat(32),expires_in:300});
            if(failure) return createResponse(422,{errors:{otp:['Incorrect verification code.']}});
            if(delayedResolve) return new Promise(resolve=>{delayedResolve=()=>resolve(createResponse(200,{secret:'synthetic-late-secret',display_seconds:60}));});
            return createResponse(200,{secret:'synthetic-'+url.split('/').pop(),display_seconds:60});
        },
    };
    vm.runInNewContext(source,context);
    const L=live.nodes, S=sandbox.nodes;
    assert.equal(L.value.value,''); assert.equal(L.copy.disabled,true); assert.equal(L.show.textContent,'Show Secret');
    assert.equal(unavailable.nodes.show.disabled,true); assert.equal(unavailable.nodes.copy.disabled,true);
    await L.show.events.click();
    assert.equal(calls[0].url,'/request/live'); assert.equal(calls[0].options.headers['X-CSRF-TOKEN'],'csrf-test');
    assert.equal(calls[0].options.cache,'no-store'); assert.equal(L['otp-form'].hidden,false);
    assert.equal(L.value.value,''); assert.equal(L.copy.disabled,true);
    const formEvent={preventDefault(){}};
    L.otp.value='123456'; failure=true;
    await L['otp-form'].events.submit(formEvent);
    assert.match(L.status.textContent,/Incorrect/);assert.equal(L.value.value,'');
    L.otp.value='123456'; failure=false;
    await L['otp-form'].events.submit(formEvent);
    assert.equal(L.value.value,'synthetic-live'); assert.equal(L.show.textContent,'Hide Secret'); assert.equal(L.copy.disabled,false);
    assert.equal(L['otp-form'].hidden,true); assert.equal(L.otp.value,'');
    await L.copy.events.click();
    assert.deepEqual(copied,['synthetic-live']);
    const timer=[...timers.values()][0]; assert.equal(timer.ms,60000);
    timer.fn(); assert.equal(L.value.value,''); assert.equal(L.copy.disabled,true); assert.equal(L.show.textContent,'Show Secret');
    await S.show.events.click(); S.otp.value='123456'; await S['otp-form'].events.submit(formEvent);
    assert.equal(S.value.value,'synthetic-sandbox'); assert.equal(L.value.value,'');
    document.hidden=true; docEvents.visibilitychange();
    assert.equal(S.value.value,''); assert.equal(S.copy.disabled,true);
    document.hidden=false;
    await S.show.events.click(); S.otp.value='123456'; await S['otp-form'].events.submit(formEvent);
    await S.show.events.click(); assert.equal(S.value.value,'');
    await L.show.events.click(); L.otp.value='123456';
    delayedResolve=()=>{};
    const inflight=L['otp-form'].events.submit(formEvent);
    winEvents.pagehide();
    delayedResolve();
    await inflight;
    assert.equal(L.value.value,''); assert.equal(L.copy.disabled,true);
    assert.equal(S.value.value,'');
    console.log('PASS: permanent controls, OTP gating, same-origin CSRF POST, wrong code, copy, 60-second hide, tab hiding, navigation and late-response rejection');
})().catch(error=>{console.error(error);process.exit(1);});
