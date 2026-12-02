'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync('pages/manual_bids.php', 'utf8');
let script = source.match(/<script\b[^>]*>([\s\S]*?)<\/script>/i)?.[1];
assert.ok(script, 'manual bids inline script exists');
script = script.replace(/<\?=.*?\?>/gs, '""').replace(/\nmbLoad\(0\);\s*$/, '\n');
const elements = {
  mbFrom: {value:'2026-11-25'}, mbTo:{value:'2026-12-01'},
  mbCid:{value:'955006', selectedOptions:[{dataset:{domainId:'57'}}]},
  mbScope:{value:'campaign'},
  mbMinEpm:{value:'0'}, mbSort:{value:'impressions'},
  mbBulkCpc:{value:'0.0001',min:'0',step:'0.0001',removeAttribute(){}},
  mbBody:{innerHTML:''}, mbMeta:{textContent:''}, mbMsg:{innerHTML:''}, mbSourceNote:{innerHTML:''},
};
const requests=[];
const response={
  success:true, from:'2026-11-25', to:'2026-12-01', days:7, visitors:4, csrf:'csrf',
  rows:[{cc:'US',days:7,kadam_clicks:20,js_unique:4,impressions:500,money:0.8,epm:1.6,epc:0.04}],
  snapshot:{snapshot_id:'snap-test',sources:{kadam:{status:'ok'},mybid:{status:'ok'},clicks:{status:'ok'}}},
};
const context={
  document:{getElementById:id=>elements[id],querySelectorAll:()=>[]},
  location:{href:''}, FormData, AbortController, setTimeout, clearTimeout, confirm:()=>true,
  fetch:async url=>{requests.push(String(url));return {ok:true,json:async()=>response};},
  console, URLSearchParams,
};
vm.runInNewContext(script,context);
(async()=>{
  await context.mbLoad(0);
  assert.equal(requests.length,1);
  assert.match(requests[0],/action=top_countries/);
  assert.match(requests[0],/domain_id=57/);
  assert.match(requests[0],/campaign_id=955006/);
  assert.match(requests[0],/from=2026-11-25/);
  assert.match(requests[0],/to=2026-12-01/);
  assert.match(elements.mbBody.innerHTML,/US/);
  assert.match(elements.mbMeta.textContent,/snap-test/);
  elements.mbScope.value='account';
  elements.mbMinEpm.value='0.5';
  requests.length=0;
  await context.mbLoad(0);
  assert.equal(requests.length,2);
  assert.match(requests[0],/action=algorithm/);
  assert.match(requests[0],/campaign_id=955006/);
  assert.match(requests[1],/action=account_geo/);
  assert.match(requests[1],/min_epm=0\.5/);
  assert.match(elements.mbSourceNote.innerHTML,/всего аккаунта/);
  assert.match(elements.mbSourceNote.innerHTML,/955006/);
  console.log('PASS ManualBidScopeUi');
})().catch(e=>{console.error(e);process.exitCode=1;});
