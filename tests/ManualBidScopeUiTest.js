'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync('pages/manual_bids.php', 'utf8');
let script = source.match(/<script\b[^>]*>([\s\S]*?)<\/script>/i)?.[1];
assert.ok(script, 'manual bids inline script exists');
script = script.replace(/<\?=.*?\?>/gs, '""').replace(/\nmbLoad\(0\);\s*$/, '\n');
const elements = {
  mbFrom:{value:'2026-11-26'}, mbTo:{value:'2026-12-02'},
  mbCid:{value:'948645', selectedOptions:[{dataset:{domainId:'58'}}]},
  mbFreq:{value:'3.5'},
  mbMinEpm:{value:'0.5'}, mbSort:{value:'impressions'},
  mbBulkCpc:{value:'0.0001',min:'0',step:'0.0001',removeAttribute(){}},
  mbBody:{innerHTML:''}, mbMeta:{textContent:''}, mbMsg:{innerHTML:''},
  mbSourceNote:{innerHTML:''}, mbApplyCid:{textContent:''},
};
const requests=[];
const response={
  success:true, from:'2026-11-26', to:'2026-12-02', days:7, campaigns:385, csrf:'csrf',
  countries:[
    {cc:'DE',days:7,epm:0.48,effEpm:1.68,impressions:1018,money:0.488},
    {cc:'RU',days:2,epm:1.30,effEpm:4.55,impressions:281,money:0.367},
    {cc:'GB',days:1,epm:0.16,effEpm:0.56,impressions:869,money:0.14},
  ],
};
const caps={success:true,csrf:'csrf',data:{max_bid_override:0.0002}};
const context={
  document:{getElementById:id=>elements[id],querySelectorAll:()=>[]},
  location:{href:''}, FormData, AbortController, setTimeout, clearTimeout, confirm:()=>true,
  fetch:async url=>{
    requests.push(String(url));
    return {ok:true,json:async()=>String(url).includes('action=algorithm')?caps:response};
  },
  console, URLSearchParams,
};
vm.runInNewContext(script,context);
(async()=>{
  await context.mbLoad(0);
  assert.equal(requests.length,2);
  assert.match(requests[0],/action=algorithm/);
  assert.match(requests[0],/campaign_id=948645/);
  assert.match(requests[1],/action=account_geo/);
  assert.match(requests[1],/min_epm=0/);
  assert.match(elements.mbSourceNote.innerHTML,/топ-15/);
  assert.match(elements.mbSourceNote.innerHTML,/3\.5 показов/);
  assert.equal(elements.mbApplyCid.textContent,'948645');
  assert.match(elements.mbBody.innerHTML,/DE/);
  assert.match(elements.mbBody.innerHTML,/1\.6800/);
  assert.match(elements.mbMeta.textContent,/\/15 стран/);
  console.log('PASS ManualBidScopeUi');
})().catch(e=>{console.error(e);process.exitCode=1;});
