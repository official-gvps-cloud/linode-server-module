<?php

namespace Modules\Servers\Linode\Tests;

use Modules\Servers\Linode\LinodeModule;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

require_once dirname(__DIR__).'/LinodeModule.php';

/**
 * The transfer-overage ledger state machine, without a database. These tests
 * drive the pure decision/persistence/description helpers used by the hourly
 * poll: same-month gradual recovery, UTC-month evidence for a genuine period
 * reset, stale counters at a month boundary, consecutive quiet months, pending
 * balances and per-rate buckets, first-confirmed-reading overage, pre-boundary
 * drops, legacy state and mixed-rate descriptions.
 */
class LinodeTransferBillingTest extends TestCase
{
    private const GIB = 1073741824;

    private LinodeModule $module;

    protected function setUp(): void
    {
        parent::setUp();

        $this->module = new LinodeModule();
    }

    public function test_gradual_same_month_recovery_is_absorbed_by_the_floor(): void
    {
        // 2000 GB used, quota 1000 GB at $0.01/GB: the first reading bills
        // $10. The counter then drops (10, 20) and gradually recovers to the
        // old high-water in the same UTC month. Every recovered byte is
        // already paid for, so the whole sequence must still total $10.
        $result = $this->runReadings([], [2000, 10, 20, 1600, 2000], 1000, 0.01, '2026-01');

        $this->assertCount(1, $result['charges']);
        $this->assertSame(1000, $result['charges'][0]['cents']);
        $this->assertSame(1000, $this->totalCents($result['charges']));
        $this->assertSame(1000, $result['data']['linode_transfer_billed_cents']);
        $this->assertSame(0, $result['data']['linode_transfer_pending_cents']);
        $this->assertSame(2000 * self::GIB, $result['data']['linode_transfer_reset_floor_bytes']);
        $this->assertSame(2000 * self::GIB, $result['data']['linode_transfer_seen_bytes']);
        $this->assertSame('2026-01', $result['data']['linode_transfer_high_water_month']);
    }

    public function test_same_month_readings_at_or_below_the_floor_are_not_billed(): void
    {
        // The old lifetime-floor scenario: after resetting from 200 GB, a
        // 150 GB reading is still inside the same month and is absorbed.
        $absorbed = $this->runReadings([], [200, 10, 20, 150], 100, 0.10, '2026-01');

        $this->assertCount(1, $absorbed['charges']);
        $this->assertSame(1000, $absorbed['charges'][0]['cents']);
        $this->assertSame(200 * self::GIB, $absorbed['data']['linode_transfer_reset_floor_bytes']);

        // A reading above the floor is genuine new usage even in the same
        // month: only the 50 GB above the 200 GB floor is billed.
        $above = $this->runReadings([], [200, 10, 20, 150, 250], 100, 0.10, '2026-01');

        $this->assertSame(1500, $this->totalCents($above['charges']));
        $this->assertSame(500, $above['charges'][1]['cents']);
        $this->assertArrayNotHasKey('linode_transfer_reset_floor_bytes', $above['data']);
        $this->assertSame(250 * self::GIB, $above['data']['linode_transfer_seen_bytes']);
    }

    public function test_a_genuine_month_rollover_bills_usage_below_the_old_floor(): void
    {
        // A real monthly crossover and two low samples confirm the reset, so
        // the new period bills from its own baseline even though 150 GB is
        // below the old 200 GB high-water: 50 GB over quota = $5.
        $result = $this->runReadings(
            [],
            [200, 10, 20, 150],
            100,
            0.10,
            ['2026-01', '2026-02', '2026-02', '2026-02']
        );

        $this->assertCount(2, $result['charges']);
        $this->assertSame([1000, 500], array_column($result['charges'], 'cents'));
        $this->assertArrayNotHasKey('linode_transfer_reset_floor_bytes', $result['data']);
        $this->assertSame(150 * self::GIB, $result['data']['linode_transfer_seen_bytes']);
        $this->assertSame('2026-02', $result['data']['linode_transfer_high_water_month']);
        $this->assertSame(1500, $result['data']['linode_transfer_billed_cents']);
    }

    public function test_stale_unchanged_data_at_a_month_boundary_does_not_advance_the_evidence(): void
    {
        // The same old counter is reported after the UTC month changes. It
        // must not bill or move the stored high-water month; otherwise the
        // later genuine reset would lose its calendar evidence.
        $result = $this->runReadings(
            [],
            [2000, 2000, 10, 20],
            1000,
            0.01,
            ['2026-01', '2026-02', '2026-02', '2026-02']
        );

        $this->assertCount(1, $result['charges']);
        $this->assertSame(1000, $result['charges'][0]['cents']);
        $this->assertArrayNotHasKey('linode_transfer_reset_floor_bytes', $result['data']);
        $this->assertSame(20 * self::GIB, $result['data']['linode_transfer_seen_bytes']);
        $this->assertSame('2026-02', $result['data']['linode_transfer_high_water_month']);
    }

    public function test_consecutive_quiet_months_below_the_old_peak_are_billed_separately(): void
    {
        // The old lifetime floor would absorb both February and March
        // forever because neither reaches January's 2000 GB. Month evidence
        // plus two low samples starts a fresh period each time.
        $result = $this->runReadings(
            [],
            [2000, 10, 20, 1600, 10, 20, 1500],
            1000,
            0.01,
            ['2026-01', '2026-02', '2026-02', '2026-02', '2026-03', '2026-03', '2026-03']
        );

        $this->assertSame([1000, 600, 500], array_column($result['charges'], 'cents'));
        $this->assertSame(2100, $result['data']['linode_transfer_billed_cents']);
        $this->assertSame(1500 * self::GIB, $result['data']['linode_transfer_seen_bytes']);
        $this->assertSame('2026-03', $result['data']['linode_transfer_high_water_month']);
    }

    public function test_first_confirmed_reading_over_quota_is_billed_from_the_new_period(): void
    {
        // Both low samples are below the old 2000 GB high-water, but the
        // confirming reading is already 1600 GB against a 1000 GB allowance.
        // The new period must bill that 600 GB ($6), not baseline it away.
        $result = $this->runReadings(
            [],
            [2000, 1500, 1600],
            1000,
            0.01,
            ['2026-01', '2026-02', '2026-02']
        );

        $this->assertSame([1000, 600], array_column($result['charges'], 'cents'));
        $this->assertSame(1600, $result['data']['linode_transfer_billed_cents']);
        $this->assertSame(1600 * self::GIB, $result['data']['linode_transfer_seen_bytes']);
        $this->assertSame('2026-02', $result['data']['linode_transfer_high_water_month']);
        $this->assertArrayNotHasKey('linode_transfer_reset_floor_bytes', $result['data']);
        $this->assertStringContainsString('600 GB @ $0.01/GB', $result['charges'][1]['description']);
    }

    public function test_a_drop_started_before_the_boundary_stays_conservative(): void
    {
        // The first low sample is from January, the confirmation from
        // February. The reset is ambiguous, so the old high-water floor is
        // kept and February usage below it is absorbed.
        $result = $this->runReadings(
            [],
            [200, 10, 20, 150],
            100,
            0.10,
            ['2026-01', '2026-01', '2026-02', '2026-02']
        );

        $this->assertCount(1, $result['charges']);
        $this->assertSame(200 * self::GIB, $result['data']['linode_transfer_reset_floor_bytes']);
        $this->assertSame('2026-01', $result['data']['linode_transfer_high_water_month']);

        // A later month with two fresh low samples resolves the ambiguity:
        // March is billed from its own baseline (50 GB over = $5).
        $result = $this->runReadings(
            $result['data'],
            [10, 20, 150],
            100,
            0.10,
            ['2026-03', '2026-03', '2026-03']
        );

        $this->assertCount(1, $result['charges']);
        $this->assertSame(500, $result['charges'][0]['cents']);
        $this->assertArrayNotHasKey('linode_transfer_reset_floor_bytes', $result['data']);
        $this->assertSame('2026-03', $result['data']['linode_transfer_high_water_month']);
    }

    public function test_pending_balances_and_rate_buckets_survive_a_period_transition(): void
    {
        // January leaves 300 cents pending at $0.01. After the February
        // crossover the old remainder is settled at its own rate, while the
        // new period's 100 GB at $0.02 stays pending. March usage at $0.03
        // forms a mixed-rate charge without re-rating either bucket.
        $result = $this->runReadings(
            [],
            [1300, 10, 1100, 1400],
            1000,
            [0.01, 0.02, 0.02, 0.03],
            ['2026-01', '2026-02', '2026-02', '2026-03']
        );

        $this->assertSame([300, 1100], array_column($result['charges'], 'cents'));
        $this->assertSame(['0.01' => 300], $result['charges'][0]['rates']);
        $this->assertSame(['0.02' => 200, '0.03' => 900], $result['charges'][1]['rates']);
        $this->assertStringContainsString('100 GB @ $0.02/GB', $result['charges'][1]['description']);
        $this->assertStringContainsString('300 GB @ $0.03/GB', $result['charges'][1]['description']);
        $this->assertStringContainsString('mixed rates', $result['charges'][1]['description']);
        $this->assertSame(1400, $result['data']['linode_transfer_billed_cents']);
        $this->assertSame(0, $result['data']['linode_transfer_pending_cents']);
    }

    public function test_floor_absorption_keeps_pending_and_prices_only_new_excess_above_the_floor(): void
    {
        $quotaBytes = 1000 * self::GIB;
        $data = [
            'linode_transfer_seen_bytes' => 20 * self::GIB,
            'linode_transfer_pending_cents' => 300,
            'linode_transfer_pending_rates' => ['0.01' => 300],
            'linode_transfer_billed_cents' => 1000,
            'linode_transfer_reset_floor_bytes' => 2000 * self::GIB,
            'linode_transfer_high_water_month' => '2026-01',
        ];

        $at1600 = $this->invoke('transferBillingDecision', $data, 1600 * self::GIB, $quotaBytes, 0.01, '2026-01');
        $this->assertSame([], $at1600['charges']);
        $this->assertSame(300, $at1600['state']['pending']);
        $this->assertSame(300, $at1600['state']['pending_rates']['0.01']);
        $this->assertSame(2000 * self::GIB, $at1600['state']['floor']);
        $this->assertSame('2026-01', $at1600['state']['high_water_month']);

        $data = $this->invoke('transferStateData', $data, $at1600['state']);
        $at2000 = $this->invoke('transferBillingDecision', $data, 2000 * self::GIB, $quotaBytes, 0.01, '2026-01');
        $this->assertSame([], $at2000['charges']);
        $this->assertSame(300, $at2000['state']['pending']);
        $this->assertSame(2000 * self::GIB, $at2000['state']['floor']);

        // 100 GB above the floor at $0.01 = 100 cents; the existing 300
        // cents stay due, so the total pending is 400, below the $5 threshold.
        $data = $this->invoke('transferStateData', $data, $at2000['state']);
        $at2100 = $this->invoke('transferBillingDecision', $data, 2100 * self::GIB, $quotaBytes, 0.01, '2026-01');
        $this->assertSame([], $at2100['charges']);
        $this->assertSame(400, $at2100['state']['pending']);
        $this->assertSame(0, $at2100['state']['floor']);

        // Another 100 GB reaches $5 and settles the preserved pending too.
        $data = $this->invoke('transferStateData', $data, $at2100['state']);
        $at2200 = $this->invoke('transferBillingDecision', $data, 2200 * self::GIB, $quotaBytes, 0.01, '2026-01');
        $this->assertCount(1, $at2200['charges']);
        $this->assertSame(500, $at2200['charges'][0]['cents']);
        $this->assertSame(['0.01' => 500], $at2200['charges'][0]['rates']);
        $this->assertSame(1500, $at2200['state']['billed']);
        $this->assertSame(0, $at2200['state']['pending']);
    }

    public function test_legacy_gb_state_reconstructs_pending_from_seen_minus_billed_and_quota(): void
    {
        // The old version stored seen/billed GB and no due cents. 130 GB
        // used, quota 100 GB, $0.10/GB: 30 GB = 300 cents is pending, even
        // though a stale due-cents key says zero.
        $quotaBytes = 100 * self::GIB;
        [$seen, $pending, $billed, $rates] = $this->invoke('legacyTransferState', [
            'linode_transfer_seen_gb' => 130.0,
            'linode_transfer_billed_gb' => 0.0,
            'linode_transfer_rate' => 0.10,
            'linode_transfer_due_cents' => 0,
            'linode_transfer_period' => '2026-11',
        ], $quotaBytes, 0.01);

        $this->assertSame(130 * self::GIB, $seen);
        $this->assertSame(300, $pending);
        $this->assertSame(0, $billed);
        $this->assertSame(['0.1' => 300], $rates);

        // A partly billed legacy period keeps only the genuinely unbilled
        // overage; a larger stale due-cents total is ignored.
        [$seen, $pending, $billed, $rates] = $this->invoke('legacyTransferState', [
            'linode_transfer_seen_gb' => 200.0,
            'linode_transfer_billed_gb' => 100.0,
            'linode_transfer_rate' => 0.10,
            'linode_transfer_due_cents' => 9999,
        ], $quotaBytes, 0.10);

        $this->assertSame(200 * self::GIB, $seen);
        $this->assertSame(0, $pending);
        $this->assertSame(1000, $billed);
        $this->assertSame([], $rates);
    }

    public function test_legacy_state_without_a_month_stays_conservative_until_a_month_has_evidence(): void
    {
        // Legacy seen/billed GB has no observation month. The first decision
        // anchors it to February, so February's two low samples cannot claim
        // a new period and the old high-water floor is kept.
        $quotaBytes = 100 * self::GIB;
        $data = [
            'linode_transfer_seen_gb' => 200.0,
            'linode_transfer_billed_gb' => 100.0,
            'linode_transfer_rate' => 0.10,
        ];

        $first = $this->invoke('transferBillingDecision', $data, 10 * self::GIB, $quotaBytes, 0.10, '2026-02');
        $this->assertSame([], $first['charges']);
        $this->assertSame('2026-02', $first['state']['high_water_month']);
        $this->assertSame(10 * self::GIB, $first['state']['candidate']);
        $this->assertSame('2026-02', $first['state']['candidate_month']);

        $data = $this->invoke('transferStateData', $data, $first['state']);
        $second = $this->invoke('transferBillingDecision', $data, 20 * self::GIB, $quotaBytes, 0.10, '2026-02');
        $this->assertSame([], $second['charges']);
        $this->assertSame(200 * self::GIB, $second['state']['floor']);
        $this->assertSame('2026-02', $second['state']['high_water_month']);
        $this->assertSame(20 * self::GIB, $second['state']['seen']);
        $this->assertSame(0, $second['state']['pending']);
    }

    public function test_legacy_pending_is_carried_forward_and_billed_when_it_reaches_the_threshold(): void
    {
        $quotaBytes = 100 * self::GIB;
        $data = [
            'linode_transfer_seen_gb' => 130.0,
            'linode_transfer_billed_gb' => 0.0,
            'linode_transfer_rate' => 0.10,
            'linode_transfer_due_cents' => 0,
        ];

        // The same reading migrates the state without losing the 300 cents.
        $decision = $this->invoke('transferBillingDecision', $data, 130 * self::GIB, $quotaBytes, 0.10, '2026-02');
        $this->assertSame([], $decision['charges']);
        $this->assertSame(300, $decision['state']['pending']);
        $this->assertSame('2026-02', $decision['state']['high_water_month']);
        $data = $this->invoke('transferStateData', $data, $decision['state']);

        $this->assertArrayNotHasKey('linode_transfer_seen_gb', $data);
        $this->assertArrayNotHasKey('linode_transfer_billed_gb', $data);
        $this->assertArrayNotHasKey('linode_transfer_rate', $data);
        $this->assertArrayNotHasKey('linode_transfer_due_cents', $data);
        $this->assertSame(300, $data['linode_transfer_pending_cents']);
        $this->assertSame(['0.1' => 300], $data['linode_transfer_pending_rates']);

        // 30 more GB at $0.10 adds 300 cents; 600 cents reaches the $5 mark.
        $decision = $this->invoke('transferBillingDecision', $data, 160 * self::GIB, $quotaBytes, 0.10, '2026-02');
        $this->assertCount(1, $decision['charges']);
        $this->assertSame(600, $decision['charges'][0]['cents']);
        $this->assertSame(['0.1' => 600], $decision['charges'][0]['rates']);
        $this->assertSame(600, $decision['state']['billed']);
        $this->assertSame(0, $decision['state']['pending']);
    }

    public function test_a_mixed_rate_charge_lists_each_rate_bucket_accurately(): void
    {
        // 300 GB over at $0.01 stays pending (300 cents), then 200 more GB
        // at $0.02 adds 400 cents. The $7 charge spans two rates.
        $result = $this->runReadings([], [1300, 1500], 1000, [0.01, 0.02], '2026-01');

        $this->assertCount(1, $result['charges']);
        $charge = $result['charges'][0];
        $this->assertSame(700, $charge['cents']);
        $this->assertSame(['0.01' => 300, '0.02' => 400], $charge['rates']);
        $this->assertStringContainsString('Transfer overage', $charge['description']);
        $this->assertStringContainsString('$7.00', $charge['description']);
        $this->assertStringContainsString('mixed rates', $charge['description']);
        $this->assertStringContainsString('300 GB @ $0.01/GB', $charge['description']);
        $this->assertStringContainsString('200 GB @ $0.02/GB', $charge['description']);
        $this->assertStringContainsString('example.test', $charge['description']);
        // Not the old misleading "350 GB @ $0.02/GB".
        $this->assertStringNotContainsString('350 GB', $charge['description']);
    }

    public function test_a_single_rate_charge_keeps_the_compact_description(): void
    {
        $description = $this->invoke(
            'overageChargeDescription',
            600,
            0.01,
            ['0.01' => 600],
            'example.test'
        );

        $this->assertSame('Transfer overage: 600 GB @ $0.01/GB - example.test', $description);
    }

    public function test_pending_from_an_earlier_rate_is_settled_at_that_rate_after_a_same_month_reset(): void
    {
        // 300 cents accrue at $0.01, then the rate changes twice without new
        // usage in the same month. The confirmed drop settles the remainder
        // using its own bucket, not the current $0.05 rate.
        $result = $this->runReadings([], [1300, 10, 20], 1000, [0.01, 0.02, 0.05], '2026-01');

        $this->assertCount(1, $result['charges']);
        $this->assertSame(300, $result['charges'][0]['cents']);
        $this->assertSame(['0.01' => 300], $result['charges'][0]['rates']);
        $this->assertStringContainsString('300 GB @ $0.01/GB', $result['charges'][0]['description']);
        $this->assertStringNotContainsString('$0.05/GB', $result['charges'][0]['description']);
    }

    public function test_the_state_round_trip_removes_legacy_keys_and_persists_month_evidence(): void
    {
        $data = [
            'linode_transfer_seen_gb' => 130.0,
            'linode_transfer_billed_gb' => 0.0,
            'linode_transfer_period' => '2026-11',
            'linode_transfer_rate' => 0.10,
            'linode_transfer_due_cents' => 300,
            'linode_other' => 'kept',
        ];

        $clean = $this->invoke('transferStateData', $data, [
            'seen' => 130 * self::GIB,
            'pending' => 0,
            'billed' => 0,
            'floor' => 0,
            'candidate' => null,
            'pending_rates' => [],
            'high_water_month' => '2026-02',
            'candidate_month' => null,
        ]);

        foreach (['linode_transfer_seen_gb', 'linode_transfer_billed_gb', 'linode_transfer_period', 'linode_transfer_rate', 'linode_transfer_due_cents', 'linode_transfer_reset_floor_bytes', 'linode_transfer_reset_candidate_bytes', 'linode_transfer_pending_rates', 'linode_transfer_reset_candidate_month'] as $legacyKey) {
            $this->assertArrayNotHasKey($legacyKey, $clean);
        }
        $this->assertSame(130 * self::GIB, $clean['linode_transfer_seen_bytes']);
        $this->assertSame(0, $clean['linode_transfer_pending_cents']);
        $this->assertSame(0, $clean['linode_transfer_billed_cents']);
        $this->assertSame('2026-02', $clean['linode_transfer_high_water_month']);
        $this->assertSame('kept', $clean['linode_other']);

        $withPending = $this->invoke('transferStateData', $data, [
            'seen' => 2000 * self::GIB,
            'pending' => 300,
            'billed' => 1000,
            'floor' => 2000 * self::GIB,
            'candidate' => 10 * self::GIB,
            'pending_rates' => ['0.01' => 300],
            'high_water_month' => '2026-01',
            'candidate_month' => '2026-02',
        ]);

        $this->assertSame(300, $withPending['linode_transfer_pending_cents']);
        $this->assertSame(['0.01' => 300], $withPending['linode_transfer_pending_rates']);
        $this->assertSame(2000 * self::GIB, $withPending['linode_transfer_reset_floor_bytes']);
        $this->assertSame(10 * self::GIB, $withPending['linode_transfer_reset_candidate_bytes']);
        $this->assertSame('2026-01', $withPending['linode_transfer_high_water_month']);
        $this->assertSame('2026-02', $withPending['linode_transfer_reset_candidate_month']);
    }

    public function test_a_confirmed_rollover_reports_reset_inferred(): void
    {
        $quotaBytes = 100 * self::GIB;
        $decision = $this->invoke('transferBillingDecision', [], 200 * self::GIB, $quotaBytes, 0.10, '2026-01');
        $data = $this->invoke('transferStateData', [], $decision['state']);

        $first = $this->invoke('transferBillingDecision', $data, 10 * self::GIB, $quotaBytes, 0.10, '2026-02');
        $this->assertFalse($first['reset_inferred']);
        $data = $this->invoke('transferStateData', $data, $first['state']);

        $second = $this->invoke('transferBillingDecision', $data, 20 * self::GIB, $quotaBytes, 0.10, '2026-02');
        $this->assertTrue($second['reset_inferred']);
    }

    public function test_no_reset_is_inferred_for_same_month_or_pre_boundary_drops(): void
    {
        $quotaBytes = 100 * self::GIB;
        $decision = $this->invoke('transferBillingDecision', [], 200 * self::GIB, $quotaBytes, 0.10, '2026-01');
        $data = $this->invoke('transferStateData', [], $decision['state']);

        // Two low readings in the same month keep the floor: no reset.
        $decision = $this->invoke('transferBillingDecision', $data, 10 * self::GIB, $quotaBytes, 0.10, '2026-01');
        $this->assertFalse($decision['reset_inferred']);
        $data = $this->invoke('transferStateData', $data, $decision['state']);

        $decision = $this->invoke('transferBillingDecision', $data, 20 * self::GIB, $quotaBytes, 0.10, '2026-01');
        $this->assertFalse($decision['reset_inferred']);

        // The confirming reading arrived before the month boundary: still
        // conservative, so no reset is inferred.
        $decision = $this->invoke('transferBillingDecision', $data, 20 * self::GIB, $quotaBytes, 0.10, '2026-02');
        $this->assertFalse($decision['reset_inferred']);
    }

    public function test_legacy_rate_is_recovered_from_unanimous_charge_descriptions(): void
    {
        $rate = $this->invoke('parseOverageRateFromDescriptions', [
            'Transfer overage: 300 GB @ $0.01/GB - example.test',
            'Transfer overage: 120 GB @ $0.01/GB - example.test',
        ], 0.05);

        $this->assertSame(0.01, $rate);
    }

    public function test_mixed_or_disagreeing_descriptions_fall_back_to_the_current_rate(): void
    {
        $mixed = $this->invoke('parseOverageRateFromDescriptions', [
            'Transfer overage: $7.00 across mixed rates (300 GB @ $0.01/GB + 200 GB @ $0.02/GB) - example.test',
        ], 0.05);
        $this->assertSame(0.05, $mixed);

        $disagreeing = $this->invoke('parseOverageRateFromDescriptions', [
            'Transfer overage: 100 GB @ $0.01/GB - example.test',
            'Transfer overage: 200 GB @ $0.02/GB - example.test',
        ], 0.05);
        $this->assertSame(0.05, $disagreeing);
    }

    public function test_descriptions_without_a_rate_keep_the_current_rate(): void
    {
        $fallback = $this->invoke('parseOverageRateFromDescriptions', [
            'Transfer overage: 100 GB @ ?/GB - example.test',
            'Some other charge',
        ], 0.09);

        $this->assertSame(0.09, $fallback);
    }

    /**
     * Feed a sequence of GB readings through the pure decision and state
     * helpers. Every rate and every UTC month can change per reading.
     *
     * @param  array<string, mixed>  $data
     * @param  list<int|float>  $readingsGb
     * @param  float|list<float>  $rates
     * @param  string|list<string>  $months
     * @return array{charges: list<array{cents: int, rates: array<string, int>, description: string}>, data: array<string, mixed>}
     */
    private function runReadings(array $data, array $readingsGb, int $quotaGb, float|array $rates, string|array $months): array
    {
        $quotaBytes = $quotaGb * self::GIB;
        $charges = [];

        foreach ($readingsGb as $index => $usedGb) {
            $rate = is_array($rates) ? (float) $rates[$index] : $rates;
            $month = is_array($months) ? (string) $months[$index] : $months;
            $decision = $this->invoke(
                'transferBillingDecision',
                $data,
                (int) round($usedGb * self::GIB),
                $quotaBytes,
                $rate,
                $month
            );

            foreach ($decision['charges'] as $charge) {
                $charge['description'] = $this->invoke(
                    'overageChargeDescription',
                    $charge['cents'],
                    $rate,
                    $charge['rates'],
                    'example.test'
                );
                $charges[] = $charge;
            }

            $data = $this->invoke('transferStateData', $data, $decision['state']);
        }

        return ['charges' => $charges, 'data' => $data];
    }

    /**
     * @param  list<array{cents: int}>  $charges
     */
    private function totalCents(array $charges): int
    {
        return array_sum(array_column($charges, 'cents'));
    }

    private function invoke(string $method, mixed ...$arguments): mixed
    {
        $reflection = new ReflectionMethod(LinodeModule::class, $method);
        $reflection->setAccessible(true);

        return $reflection->invoke($this->module, ...$arguments);
    }
}
