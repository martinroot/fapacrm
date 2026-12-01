'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function eventsFrom(source, search) {
  const events = [];
  const values = new Map([['vf_uiq', 'abcdef1234567890'], ['vf_views', '4']]);
  const localStorage = {
    getItem: key => values.has(key) ? values.get(key) : null,
    setItem: (key, value) => values.set(key, String(value)),
  };
  const document = {
    cookie: 'vf_click=CANONICAL_ID; vf_site=CANONICAL_SITE',
    visibilityState: 'visible',
    querySelectorAll: () => [],
  };
  const context = {
    URLSearchParams, location: {search}, document, localStorage,
    fetch: (_url, options) => { events.push(JSON.parse(options.body)); return Promise.resolve(); },
    setInterval: () => 1, window: {}, Date, Math,
  };
  vm.runInNewContext(source, context);
  return events;
}

const local = fs.readFileSync('site-tools/js-detect.js', 'utf8');
const central = fs.readFileSync('site-tools/js-detect-central.js.tpl', 'utf8').replace('<?= DOMAIN_ID ?>', '57');
for (const [name, source] of [['local', local], ['central', central]]) {
  const events = eventsFrom(source, '?c2=RAW_MACRO&c1=MACRO_SITE&cid=INTERNAL_ROW_ID');
  assert.equal(events[0].click_ref, 'CANONICAL_ID', `${name} detector must prefer tracker cookie to raw c2/cid`);
  assert.equal(events[0].site_ref, 'MACRO_SITE', `${name} detector must keep publisher macrosId`);
  assert.equal(events[0].event_type, 'js_ready', `${name} detector sends JS-ready against the canonical ID`);
  if (name === 'central') assert.equal(events[0].domain_id, 57, 'central event includes the expected domain_id');
}
console.log('PASS ClickIdResolution');
