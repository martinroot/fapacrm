#!/usr/bin/env python3
"""kadam-buy-guard-v1 — per-domain spend guard on Kadam Advertiser API v1.

Rule (unchanged, operator 03.11): active campaign with today's spend >= $0.20
and ROI < 0 -> pause; a campaign THIS guard paused on an earlier day -> activate
(retest). Payment/moderation statuses are never touched. Bids/GEO are untouched:
v1 status endpoints (/campaigns/pause, /campaigns/activate) change only status.

Data: spend = POST /stats/extended (timezone 3), revenue = crm_finance_daily.
All HTTP via curl (urllib gets Cloudflare 403). No secrets on disk/stdout.
Modes: --self-test, --dry-run, --only=<campaign_id>, --resume=<campaign_id>,
       default: full guard cycle over crm_buy_campaigns registry.
Writes require --apply (except --resume, which requires --apply too).
"""
import json, subprocess, time, os, sys, fcntl, re

BASE = 'https://partners.kadam.net/api/v1'
MIN_SPEND_OFF = 0.20
TODAY_OFF_ROI = 0.0
TZ = 3
MAX_REVENUE_AGE_SECONDS = 600
LOG = '/var/log/kadam-buy-guard-v1.log'
STATE = '/var/lib/kadam-buy-guard-v1.json'
LOCK = '/var/lock/kadam-buy-guard-v1.lock'
ACTIVE_STATUS = (1, 10)   # 1 active, 10 active/moderating
PAUSED_STATUS = (0,)
MODERATION_STATUS = (140,)

def writes_enabled(argv):
    """Writes are opt-in, scoped to one campaign, and disabled by dry-run."""
    if '--apply' not in argv or '--dry-run' in argv:
        return False
    return any(
        a.startswith(('--only=', '--resume=')) and a.split('=', 1)[1].isdigit() and int(a.split('=', 1)[1]) > 0
        for a in argv
    )


def log(msg):
    line = '[%s UTC] %s' % (time.strftime('%Y-%m-%d %H:%M:%S', time.gmtime()), msg)
    os.makedirs(os.path.dirname(LOG), exist_ok=True)
    with open(LOG, 'a') as f:
        f.write(line + '\n')
    print(line, flush=True)


def should_hold_after_resume(state, day):
    return bool(state.get('manual_resume') and state.get('resume_day') == day)


def campaign_revenue(amount, observed_sources, expected_sources, fresh_sources, campaigns_for_domain):
    """Domain revenue is usable only with full, fresh source coverage and one campaign."""
    if (expected_sources <= 0 or observed_sources != expected_sources
            or fresh_sources != expected_sources or campaigns_for_domain != 1 or amount is None):
        return None
    text = str(amount).strip()
    if not text or text.upper() == 'NULL':
        return None
    try:
        return float(text)
    except (TypeError, ValueError):
        return None


def revenue_query(day):
    if not isinstance(day, str) or not re.fullmatch(r'\d{4}-\d{2}-\d{2}', day):
        raise ValueError('business day must be YYYY-MM-DD')
    return ("SELECT j.domain_id, COUNT(DISTINCT j.connector), COUNT(DISTINCT f.connector), "
            "COUNT(DISTINCT CASE WHEN j.last_run_at >= DATE_SUB(NOW(), INTERVAL %d SECOND) "
            "THEN j.connector END), ROUND(SUM(f.amount),6) "
            "FROM (SELECT domain_id,connector,MAX(last_run_at) AS last_run_at "
            "FROM fapacrm.crm_cron_jobs WHERE job_type='revenue' AND is_enabled=1 "
            "GROUP BY domain_id,connector) j "
            "LEFT JOIN fapacrm.crm_finance_daily f ON f.domain_id=j.domain_id AND f.connector=j.connector "
            "AND f.d='" + day + "' AND f.kind='revenue' GROUP BY j.domain_id") % MAX_REVENUE_AGE_SECONDS


def sql(q):
    return subprocess.run(['mysql', '--protocol=socket', '-N', '-B', '-e', q],
                          capture_output=True, text=True).stdout.strip()


def sql_exec(q):
    result = subprocess.run(['mysql', '--protocol=socket', '-e', q],
                            capture_output=True, text=True, timeout=10)
    return result.returncode == 0


def sql_text(value):
    encoded = str(value).encode('utf-8').hex()
    return 'CONVERT(0x%s USING utf8mb4)' % encoded


def sql_json(value):
    if value is None:
        return 'NULL'
    encoded = json.dumps(value, ensure_ascii=False, separators=(',', ':')).encode('utf-8').hex()
    return 'CAST(0x%s AS JSON)' % encoded


def audit_insert_sql(domain_id, cid, action, target, before, after, result, error=None):
    if result not in ('ok', 'fail', 'dry'):
        raise ValueError('invalid audit result')
    error_sql = 'NULL' if error is None else sql_text(error)
    return ("INSERT INTO fapacrm.crm_buy_actions "
            "(actor,domain_id,campaign_id,action,target,before_json,after_json,result,error) VALUES (" +
            sql_text('guard:v1') + ',' + str(int(domain_id)) + ',' + str(int(cid)) + ',' +
            sql_text(action) + ',' + sql_text(target) + ',' + sql_json(before) + ',' +
            sql_json(after) + ", '" + result + "'," + error_sql + ')')


def audit_action(domain_id, cid, action, target, before, after, result, error=None):
    try:
        return sql_exec(audit_insert_sql(domain_id, cid, action, target, before, after, result, error))
    except Exception:
        return False


def bearer_query():
    return ("SELECT params_json FROM fapacrm.crm_cron_jobs "
            "WHERE connector='kadam_cost_v1' AND is_enabled=1 ORDER BY updated_at DESC LIMIT 30")


def probe_campaign_query():
    return "SELECT campaign_id FROM fapacrm.crm_buy_campaigns WHERE is_enabled=1 ORDER BY domain_id LIMIT 1"


def bearer():
    probes = sql(probe_campaign_query()).splitlines()
    if not probes or not probes[0].strip():
        return ''
    probe = int(probes[0])
    for raw in sql(bearer_query()).splitlines():
        try:
            params = json.loads(raw)
        except Exception:
            continue
        token = str(params.get('bearer') or params.get('api_key') or '').strip()
        if not token:
            continue
        try:
            response = api(token, 'GET', '/campaigns/' + str(probe), tries=1)
            data = response.get('data', response)
            if response.get('success') is True and int(data.get('id', 0)) == probe:
                return token
        except Exception:
            continue
    return ''


def api(token, method, path, body=None, tries=3):
    args = ['curl', '-s', '--compressed', '--max-time', '40', '-X', method,
            BASE + path, '-H', 'Authorization: Bearer ' + token,
            '-H', 'Accept: application/json', '-H', 'User-Agent: curl/8.5.0']
    if body is not None:
        args += ['-H', 'Content-Type: application/json',
                 '--data', json.dumps(body, ensure_ascii=False, separators=(',', ':'))]
    raw = ''
    for i in range(tries):
        r = subprocess.run(args, capture_output=True, text=True, errors='replace')
        raw = r.stdout
        try:
            d = json.loads(raw)
            if d.get('success') is True or (isinstance(d.get('data'), dict)):
                return d
        except Exception:
            pass
        time.sleep(5)
    raise RuntimeError('Kadam %s %s failed: %s' % (method, path, raw[:160]))


def campaign(token, cid):
    d = api(token, 'GET', '/campaigns/' + str(int(cid)))
    c = d.get('data', d)
    return {'id': int(c['id']), 'status': int(c.get('status', -1)),
            'name': str(c.get('name', '')), 'dayMoneyLimit': c.get('dayMoneyLimit')}


def campaign_metrics(rows):
    """Extract only the campaign-total slice; missing fields remain unknown."""
    def number(value):
        if value is None:
            return None
        text = str(value).strip().replace(' ', '').replace('$', '').replace(',', '.')
        if not text:
            return None
        try:
            return float(text)
        except (TypeError, ValueError):
            return None

    for row in rows or []:
        name = row.get('name') if isinstance(row, dict) else None
        if not isinstance(name, dict) or name.get('type') != 'slice':
            continue
        spend = number(row.get('spending'))
        clicks = number(row.get('clicks'))
        return {'spend': spend, 'clicks': int(clicks) if clicks is not None else None}
    return {'spend': None, 'clicks': None}


def performance_today(token, cid, day):
    d = api(token, 'POST', '/stats/extended', {
        'campaignIds': [int(cid)], 'perPage': 20,
        'filters': {'dateFrom': day, 'dateTo': day, 'timezone': TZ},
    })
    return campaign_metrics(d.get('data', {}).get('rows') or [])


def spend_today(token, cid, day):
    return performance_today(token, cid, day)['spend']


def set_status(token, cid, status):
    if status not in (0, 1):
        return False, 'unsupported desired status', None
    path = '/campaigns/pause' if status == 0 else '/campaigns/activate'
    try:
        response = api(token, 'POST', path, {'campaignIds': [int(cid)]})
        if not isinstance(response, dict) or response.get('success') is not True:
            return False, 'provider rejected status request', None
        time.sleep(2)
        rb = campaign(token, cid)
    except Exception:
        return False, 'status request/readback error', None
    want = PAUSED_STATUS if status == 0 else ACTIVE_STATUS
    ok = rb['status'] in want
    return ok, 'readback status=%d' % rb['status'], rb

def apply_status_if_approved(token, cid, status, apply=False):
    if not apply:
        return False, 'dry-run; explicit --apply required', None
    return set_status(token, cid, status)


def test_row(cid):
    """Активная тест-запись с критериями (или None)."""
    r = subprocess.run(['mysql', '--protocol=socket', '-N', '-B', '-e',
                        "SELECT COALESCE(criteria_json,'{}'), expires_at FROM fapacrm.crm_buy_test_mode "
                        "WHERE campaign_id=" + str(int(cid)) + " AND expires_at > NOW() LIMIT 1"],
                       capture_output=True, text=True, timeout=10)
    if r.returncode != 0 or not r.stdout.strip():
        return None
    crit_json, exp = r.stdout.strip().split('\t', 1)
    try:
        crit = json.loads(crit_json or '{}')
    except Exception:
        crit = {}
    return {'criteria': crit if isinstance(crit, dict) else {}, 'expires_at': exp}


def test_expired(t, spend, clicks):
    """Критерий теста выполнен — можно снимать флаг и применять обычное правило."""
    if not t:
        return False
    c = t['criteria']
    if float(c.get('max_spend') or 0) > 0 and spend >= float(c['max_spend']):
        return True
    if int(c.get('min_clicks') or 0) > 0 and clicks >= int(c['min_clicks']):
        return True
    return False


def clear_test_mode(cid, apply=False):
    """Remove the test row only on an explicitly applied guard cycle."""
    if not apply:
        return False
    result = subprocess.run(['mysql', '--protocol=socket', '-e',
                             "DELETE FROM fapacrm.crm_buy_test_mode WHERE campaign_id=" + str(int(cid))],
                            capture_output=True, text=True, timeout=10)
    return result.returncode == 0


def algorithm_settings(cid):
    r = subprocess.run(['mysql', '--protocol=socket', '-N', '-B', '-e',
                        "SELECT min_spend,max_loss_pct,retest_enabled,max_loss_usd FROM fapacrm.crm_buy_algorithm_settings "
                        "WHERE campaign_id=" + str(int(cid)) + " LIMIT 1"],
                       capture_output=True, text=True, timeout=10)
    if r.returncode == 0 and r.stdout.strip():
        a = r.stdout.strip().split('\t')
        cap = None if len(a) < 4 or a[3] in ('', 'NULL') else float(a[3])
        return float(a[0]), float(a[1]), int(a[2]) == 1, cap
    return MIN_SPEND_OFF, TODAY_OFF_ROI * 100, True, None


def eligible(clicks, spend, rev, test_mode=None, now_spend=0.0,
             min_spend=None, max_loss_pct=None, max_loss_usd=None):
    """Pure loss rule; an explicit absolute cap replaces the legacy ROI threshold."""
    if test_mode and not test_expired(test_mode, now_spend, clicks):
        return False
    if spend is None or rev is None:
        return False
    if spend <= 0:
        return False
    if max_loss_usd is not None:
        try:
            cap = float(max_loss_usd)
        except (TypeError, ValueError):
            return False
        if cap <= 0:
            return False
        return round(float(spend) - float(rev), 6) >= round(cap, 6)
    if min_spend is None:
        min_spend = MIN_SPEND_OFF
    if max_loss_pct is None:
        max_loss_pct = TODAY_OFF_ROI * 100
    return spend >= min_spend and (rev - spend) / spend * 100 < max_loss_pct


def self_test():
    assert not eligible(1, 0.19, 0.0), 'below spend threshold'
    assert eligible(1, 0.20, 0.19), 'strict loss'
    assert not eligible(1, 0.20, 0.20), 'zero ROI not off'
    assert not eligible(1, 0.20, 0.21), 'profit not off'
    assert not eligible(1, 0.0, 0.0), 'no division by zero'
    t = {'expires_at': '2099-01-01 00:00:00', 'criteria': {'max_spend': 0.4, 'min_clicks': 0}}
    assert not eligible(5, 0.20, 0.10, test_mode=t, now_spend=0.2), 'test still active'
    assert eligible(5, 0.20, 0.10, test_mode=t, now_spend=0.5), 'test spend criterion met'
    assert eligible(1, 0.50, 0.45, min_spend=0.4, max_loss_pct=-5), 'custom thresholds'
    print('PASS guard v1 rule: spend>0.2, ROI<0, test criteria, custom thresholds')


def main():
    if '--self-test' in sys.argv:
        self_test()
        return
    if '--apply' in sys.argv and '--dry-run' not in sys.argv and not writes_enabled(sys.argv):
        log('APPLY refused: specify one positive --only=<campaign_id> or --resume=<campaign_id>')
        return
    apply = writes_enabled(sys.argv)
    dry = not apply
    only = next((a.split('=', 1)[1] for a in sys.argv if a.startswith('--only=')), None)
    resume = next((a.split('=', 1)[1] for a in sys.argv if a.startswith('--resume=')), None)
    lp = open(LOCK, 'a+')
    try:
        fcntl.flock(lp, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except BlockingIOError:
        print('guard v1 lock busy; skipped')
        return

    token = bearer()
    if not token:
        log('no bearer in CRM; abort')
        return
    day = time.strftime('%Y-%m-%d', time.gmtime(time.time() + TZ * 3600))
    rows = [l.split('\t') for l in sql(
        'SELECT campaign_id, domain_id FROM fapacrm.crm_buy_campaigns WHERE is_enabled=1 ORDER BY domain_id'
    ).splitlines() if l.strip()]
    reg = {r[0]: int(r[1]) for r in rows if len(r) == 2}
    campaigns_by_domain = {}
    for did in reg.values():
        campaigns_by_domain[did] = campaigns_by_domain.get(did, 0) + 1
    rev = {}
    for line in sql(revenue_query(day)).splitlines():
        parts = line.split('\t')
        if len(parts) != 5:
            continue
        did, expected, observed, fresh, amount = int(parts[0]), int(parts[1]), int(parts[2]), int(parts[3]), parts[4]
        rev[did] = campaign_revenue(amount, observed, expected, fresh, campaigns_by_domain.get(did, 0))
    state = {}
    if os.path.exists(STATE):
        try:
            state = json.load(open(STATE))
        except Exception:
            state = {}

    if resume:
        if resume not in reg:
            log('RESUME refused: campaign %s not in registry' % resume)
            return
        c = campaign(token, resume)
        if c['status'] == 0:
            if not apply:
                log('DRY RESUME %s (%s) status=0; pass --apply to write' % (resume, c['name']))
                return
            baseline = spend_today(token, resume, day)
            ok, detail, after = apply_status_if_approved(token, resume, 1, apply=apply)
            audit_ok = audit_action(reg[resume], int(resume), 'guard_manual_resume', 'campaign:%s' % resume,
                                    {'status':c['status'],'day':day,'resume_spend':baseline},
                                    {'status':after['status']} if after else {}, 'ok' if ok else 'fail', None if ok else detail)
            if not audit_ok:
                log('AUDIT FAILED for resume cid=%s' % resume)
            if ok:
                s = state.get(resume, {})
                s.update({'retest_day': day, 'manual_resume': True,
                          'resume_day': day, 'resume_spend': baseline})
                state[resume] = s
                with open(STATE, 'w') as f:
                    json.dump(state, f, ensure_ascii=False)
                log('RESUMED %s (%s) %s' % (resume, c['name'], detail))
            else:
                log('RESUME FAILED %s %s' % (resume, detail))
        else:
            log('RESUME skipped %s: status=%d (not paused)' % (resume, c['status']))
        return

    targets = [only] if only else list(reg)
    log('cycle: registry=%d targets=%d kadam_day=%s%s' %
        (len(reg), len(targets), day, ' DRY-RUN' if dry else ''))
    changed = False
    for cid in targets:
        if cid not in reg:
            log('skip %s: not in registry' % cid)
            continue
        c = campaign(token, cid)
        st = c['status']
        if st in MODERATION_STATUS:
            log('%s: moderation status=%d; skip' % (cid, st))
            continue
        metrics = performance_today(token, cid, day)
        spend = metrics['spend']; clicks = metrics['clicks']
        if spend is None or clicks is None:
            log('%s: HOLD missing Kadam spend/clicks for %s' % (cid, day))
            continue
        rv = rev.get(reg[cid])
        if rv is None:
            log('%s: HOLD missing or unattributed revenue for %s' % (cid, day))
            continue
        s = state.get(cid, {})
        base = float(s.get('resume_spend') or 0) if (
            s.get('manual_resume') and s.get('resume_day') == day) else 0.0
        fresh = max(0.0, spend - base)
        if should_hold_after_resume(s, day):
            log('%s: HOLD post-resume same-day window lacks aligned revenue' % cid)
            continue
        trow = test_row(cid)
        if trow and test_expired(trow, fresh, clicks):
            if apply:
                if not clear_test_mode(cid, apply=True):
                    log('%s: HOLD failed to clear completed test mode' % cid)
                    continue
                audit_ok = audit_action(reg[cid], int(cid), 'guard_test_mode_clear', 'campaign:%s' % cid,
                                        {'active':True,'criteria':trow['criteria'],'expires_at':trow['expires_at']},
                                        {'active':False}, 'ok')
                if not audit_ok:
                    log('%s: AUDIT FAILED clearing completed test mode' % cid)
                    continue
                log('%s: TEST CRITERION MET — cleared test flag' % cid)
            else:
                log('%s: DRY TEST CRITERION MET — would clear test flag' % cid)
            trow = None
        min_spend, max_loss, retest_enabled, max_loss_usd = algorithm_settings(cid)
        if st in ACTIVE_STATUS and trow:
            log('%s: SKIP PAUSE — test_mode active (criteria %s)' % (cid, trow['criteria']))
            continue
        if st in ACTIVE_STATUS and eligible(clicks, fresh, rv,
                                            min_spend=min_spend, max_loss_pct=max_loss,
                                            max_loss_usd=max_loss_usd):
            net_loss = round(fresh - rv, 6)
            what = ('OFF net_loss=%.4f cap=%.2f spend=%.4f rev=%.4f' % (net_loss, max_loss_usd, fresh, rv)
                    if max_loss_usd is not None else
                    'OFF spend=%.4f (+%.4f since resume) rev=%.4f roi=%.2f min=%.2f loss=%.1f%%' % (
                        spend, fresh, rv, (rv - fresh) / fresh * 100 if fresh > 0 else 0, min_spend, max_loss))
            if dry:
                log('DRY %s %s' % (cid, what))
                continue
            ok, detail, after = apply_status_if_approved(token, cid, 0, apply=apply)
            audit_ok = audit_action(reg[cid], int(cid), 'guard_pause', 'campaign:%s' % cid,
                                    {'status':st,'day':day,'spend':spend,'spend_since_resume':fresh,
                                     'clicks':clicks,'revenue':rv,'reason':'loss_threshold'},
                                    {'status':after['status']} if after else {}, 'ok' if ok else 'fail', None if ok else detail)
            if not audit_ok:
                log('%s: AUDIT FAILED for pause' % cid)
            if ok:
                s.update({'off_day': day, 'cost': spend, 'rev': rv,
                          'roi': (rv - spend) / spend})
                state[cid] = s
                changed = True
                log('%s: PAUSED %s %s' % (cid, what, detail))
            else:
                log('%s: OFF FAILED %s' % (cid, detail))
        elif st in PAUSED_STATUS and retest_enabled and s.get('off_day') and s['off_day'] != day:
            if dry:
                log('DRY %s RETEST off_day=%s' % (cid, s['off_day']))
                continue
            ok, detail, after = apply_status_if_approved(token, cid, 1, apply=apply)
            audit_ok = audit_action(reg[cid], int(cid), 'guard_retest', 'campaign:%s' % cid,
                                    {'status':st,'day':day,'off_day':s.get('off_day')},
                                    {'status':after['status']} if after else {}, 'ok' if ok else 'fail', None if ok else detail)
            if not audit_ok:
                log('%s: AUDIT FAILED for retest' % cid)
            if ok:
                s['retest_day'] = day
                state[cid] = s
                changed = True
                log('%s: RESUMED retest %s' % (cid, detail))
            else:
                log('%s: RETEST FAILED %s' % (cid, detail))
    if changed:
        with open(STATE, 'w') as f:
            json.dump(state, f, ensure_ascii=False)
    log('cycle done')


if __name__ == '__main__':
    main()
