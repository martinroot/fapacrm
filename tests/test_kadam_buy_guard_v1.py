#!/usr/bin/env python3
import importlib.util
from pathlib import Path
import unittest

SCRIPT = Path(__file__).resolve().parents[1] / 'tools' / 'kadam-buy-guard-v1.py'
_spec = importlib.util.spec_from_file_location('kadam_buy_guard_v1', SCRIPT)
guard = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(guard)

class GuardWriteGateTest(unittest.TestCase):
    def test_only_explicit_apply_enables_writes(self):
        self.assertTrue(hasattr(guard, 'writes_enabled'))
        self.assertFalse(guard.writes_enabled(['guard', '--only=955006']))
        self.assertFalse(guard.writes_enabled(['guard', '--apply']))
        self.assertFalse(guard.writes_enabled(['guard', '--apply', '--dry-run']))
        self.assertTrue(guard.writes_enabled(['guard', '--only=955006', '--apply']))
        self.assertTrue(guard.writes_enabled(['guard', '--resume=955006', '--apply']))

class GuardMetricContractTest(unittest.TestCase):
    def test_campaign_metrics_use_total_slice_not_country_slice(self):
        self.assertTrue(hasattr(guard, 'campaign_metrics'))
        rows = [
            {'name': {'type':'slice_value'}, 'spending':'99.00', 'clicks':'999'},
            {'name': {'type':'slice'}, 'spending':'0.30', 'clicks':'37'},
        ]
        self.assertEqual(guard.campaign_metrics(rows), {'spend':0.30,'clicks':37})

    def test_revenue_query_uses_explicit_business_day(self):
        self.assertTrue(hasattr(guard, 'revenue_query'))
        query = guard.revenue_query('2026-12-01')
        self.assertIn("d='2026-12-01'", query)
        self.assertNotIn('CURDATE()', query)
        self.assertIn('crm_cron_jobs', query)
        self.assertIn('COUNT(DISTINCT j.connector)', query)
        self.assertIn('f.connector=j.connector', query)

    def test_revenue_query_requires_fresh_connector_runs(self):
        query = guard.revenue_query('2026-12-01')
        self.assertIn('last_run_at', query)
        self.assertIn('INTERVAL 600 SECOND', query)
        self.assertIn('COUNT(DISTINCT CASE WHEN', query)

    def test_revenue_is_known_only_for_one_campaign_domain(self):
        self.assertTrue(hasattr(guard, 'campaign_revenue'))
        self.assertEqual(guard.campaign_revenue('0.000000', 1, 1, 1, 1), 0.0)
        self.assertIsNone(guard.campaign_revenue('1.20', 1, 2, 2, 1))
        self.assertIsNone(guard.campaign_revenue('1.20', 0, 1, 1, 1))
        self.assertIsNone(guard.campaign_revenue('1.20', 2, 2, 2, 2))
        self.assertIsNone(guard.campaign_revenue('NULL', 1, 1, 1, 1))

    def test_revenue_requires_every_connector_to_be_fresh(self):
        self.assertEqual(guard.campaign_revenue('0.02', 1, 1, 1, 1), 0.02)
        self.assertIsNone(guard.campaign_revenue('0.02', 1, 1, 0, 1))
        self.assertIsNone(guard.campaign_revenue('0.02', 1, 2, 2, 1))

    def test_absolute_loss_limit_overrides_percentage_rule(self):
        self.assertTrue(guard.eligible(100, 0.60, 0.20, max_loss_usd=0.40, max_loss_pct=0))
        self.assertFalse(guard.eligible(100, 0.60, 0.200001, max_loss_usd=0.40, max_loss_pct=0))
        self.assertFalse(guard.eligible(100, 0.30, 0.0, max_loss_usd=0.40, max_loss_pct=0))
        self.assertFalse(guard.eligible(100, 0.60, None, max_loss_usd=0.40, max_loss_pct=0))

    def test_legacy_percentage_rule_remains_when_absolute_cap_unset(self):
        self.assertTrue(guard.eligible(100, 0.30, 0.29, max_loss_usd=None, max_loss_pct=0))
        self.assertFalse(guard.eligible(100, 0.30, 0.31, max_loss_usd=None, max_loss_pct=0))

    def test_algorithm_settings_reads_nullable_absolute_loss_cap(self):
        from unittest.mock import patch
        completed = type('Completed', (), {'returncode':0, 'stdout':'0.20\t0.00\t1\t0.40\n'})()
        with patch.object(guard.subprocess, 'run', return_value=completed) as run:
            self.assertEqual(guard.algorithm_settings(948645), (0.2, 0.0, True, 0.4))
            self.assertIn('max_loss_usd', run.call_args.args[0][-1])

    def test_missing_money_is_hold_not_zero_revenue(self):
        self.assertFalse(guard.eligible(10, 0.5, None))

    def test_dry_status_action_never_calls_network(self):
        from unittest.mock import patch
        self.assertTrue(hasattr(guard, 'apply_status_if_approved'))
        with patch.object(guard, 'set_status') as set_status:
            ok, detail, after = guard.apply_status_if_approved('',955006,0,apply=False)
            self.assertFalse(ok)
            set_status.assert_not_called()

    def test_dry_run_never_deletes_test_mode(self):
        from unittest.mock import patch
        self.assertTrue(hasattr(guard, 'clear_test_mode'))
        with patch.object(guard.subprocess, 'run') as run:
            self.assertFalse(guard.clear_test_mode(955006, apply=False))
            run.assert_not_called()

    def test_post_resume_same_day_is_hold_until_full_day_revenue_aligns(self):
        self.assertTrue(hasattr(guard, 'should_hold_after_resume'))
        self.assertTrue(guard.should_hold_after_resume({'manual_resume':True,'resume_day':'2026-12-01'}, '2026-12-01'))
        self.assertFalse(guard.should_hold_after_resume({'manual_resume':True,'resume_day':'2026-11-30'}, '2026-12-01'))
        self.assertFalse(guard.should_hold_after_resume({'manual_resume':False,'resume_day':'2026-12-01'}, '2026-12-01'))

    def test_bearer_comes_from_enabled_v1_jobs_not_hardcoded_domain(self):
        self.assertTrue(hasattr(guard, 'bearer_query'))
        query = guard.bearer_query().lower()
        self.assertIn("connector='kadam_cost_v1'", query)
        self.assertIn('is_enabled=1', query)
        self.assertNotIn('domain_id=49', query)
        self.assertTrue(hasattr(guard, 'probe_campaign_query'))

    def test_console_only_advertises_guard_enforced_test_criteria(self):
        source = (SCRIPT.parents[1] / 'api_buy_console.php').read_text()
        start = source.index("$criteria = [", source.index("if ($action === 'test_on'"))
        end = source.index("$st = $db->prepare('INSERT INTO crm_buy_test_mode", start)
        criteria = source[start:end]
        self.assertIn("'max_spend'", criteria)
        self.assertIn("'min_clicks'", criteria)
        self.assertNotIn("'max_roi_pct'", criteria)
        self.assertNotIn("'min_ads_per_user'", criteria)

    def test_test_mode_min_clicks_uses_clicks_not_impressions(self):
        t = {'criteria': {'max_spend':0, 'min_clicks':100}}
        self.assertFalse(guard.test_expired(t, 0.25, 99))
        self.assertTrue(guard.test_expired(t, 0.25, 100))

    def test_audit_sql_stores_aggregate_before_after_json(self):
        self.assertTrue(hasattr(guard, 'audit_insert_sql'))
        q = guard.audit_insert_sql(57,955006,'guard_pause','campaign:955006',
                                   {'status':10,'spend':0.25,'clicks':100},
                                   {'status':0},'ok',None)
        self.assertIn('fapacrm.crm_buy_actions', q)
        self.assertIn('CAST(0x', q)
        self.assertIn(guard.sql_text('guard_pause'), q)
        self.assertNotIn('click_id', q)

    def test_status_success_requires_exact_readback(self):
        from unittest.mock import patch
        with patch.object(guard, 'api') as api_call, patch.object(guard, 'campaign') as get_campaign, patch.object(guard.time, 'sleep'):
            api_call.return_value = {'success':True}
            get_campaign.return_value = {'id':955006,'status':0}
            ok, detail, after = guard.set_status('',955006,0)
            self.assertTrue(ok)
            self.assertEqual(after['status'],0)
            get_campaign.return_value = {'id':955006,'status':10}
            ok, detail, after = guard.set_status('',955006,0)
            self.assertFalse(ok)
            self.assertEqual(after['status'],10)

if __name__ == '__main__':
    unittest.main()
