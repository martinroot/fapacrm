'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync('pages/finance_geo.php', 'utf8');
let script = source.match(/<script\b[^>]*>([\s\S]*?)<\/script>/i)?.[1];
assert.ok(script, 'GEO inline script exists');
script = script.replace(/<\?=\s*\(int\)\$domainId\s*\?>/g, '57')
  .replace(/<\?=\s*json_encode\(csrf_token\(\)\)\s*\?>/g, '""')
  .replace(/<\?=\s*\(int\)\$cid\s*\?>/g, '955006')
  .replace(/\ngeoRefresh\(0\);\s*$/, '\n');
const elements = {
  gcFrom:{value:'2026-11-25'}, gcTo:{value:'2026-12-01'}, gcMinEpm:{value:'0'},
  gcUpdated:{textContent:''}, gcMsg:{innerHTML:''},
};
const requests=[];
const response={success:true,from:'2026-11-25',to:'2026-12-01',visitors:5,
  rows:[{cc:'US',suggested_bid:0.003,ads_per_user:12,hold_reason:null}],
  decisions:[{scope:{country_cc:'US'},decision:'shadow_candidate',recommended_bid:0.003,
    algorithm_version:'buy-heuristic-v1',reason_code:'heuristic_unvalidated',applied_state:'not_applied'}],
  snapshot:{snapshot_id:'snapshot-test',sources:{kadam:{status:'ok'},mybid:{status:'ok'},clicks:{status:'ok'}}}};
const suggestion={textContent:'',className:'',title:''}, ads={textContent:''};
const row={dataset:{cc:'US'},querySelector:selector=>selector==='[data-suggest]'?suggestion:ads};
const context={
  document:{getElementById:id=>elements[id],querySelectorAll:selector=>selector==='#tabCountries tbody tr[data-cc]'?[row]:[]},
  AbortController,setTimeout,clearTimeout,encodeURIComponent,URLSearchParams,
  fetch:async url=>{requests.push(String(url));return {ok:true,json:async()=>response};},
  console,location:{href:''},setTimeout,
};
vm.runInNewContext(script,context);
(async()=>{
  await context.geoRefresh(1);
  assert.equal(requests.length,1);
  assert.match(requests[0],/action=top_countries/);
  assert.match(requests[0],/domain_id=57/);
  assert.match(requests[0],/campaign_id=955006/);
  assert.match(requests[0],/from=2026-11-25/);
  assert.match(requests[0],/to=2026-12-01/);
  assert.match(elements.gcUpdated.textContent,/kadam:ok/);
  assert.match(elements.gcUpdated.textContent,/snapshot-tes/);
  assert.match(suggestion.textContent,/SHADOW 0\.003000/);
  assert.match(suggestion.title,/buy-heuristic-v1/);
  assert.match(suggestion.title,/not_applied/);
  console.log('PASS FinanceGeoScopeUi');
})().catch(e=>{console.error(e);process.exitCode=1;});
