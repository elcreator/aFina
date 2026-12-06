<?php

use Elcreator\aFina\Retention\RetentionPolicy;

it('ships a per-category table without a blanket period', function () {
    $config = (require afinaPath('config/aFina.php'))['retention'];
    $policy = RetentionPolicy::fromConfig($config);

    expect(array_keys($policy->all()))->toBe(RetentionPolicy::CATEGORIES)
        ->and($policy->days('financial_evidence'))->toBeNull()
        ->and($policy->days('diagnostic_payloads'))->toBe(7)
        ->and(count(array_unique(array_filter($policy->all()))))->toBeGreaterThan(2)
        ->and($config['auto_delete'])->toBeFalse()
        ->and(json_encode($config))->not->toContain('3650');
});

it('parses overrides and rejects unknown categories and bad durations', function () {
    $policy = RetentionPolicy::fromConfig(['categories' => ['raw_receipts' => ['days' => 14], 'operational_logs' => 30]]);

    expect($policy->days('raw_receipts'))->toBe(14)
        ->and($policy->days('operational_logs'))->toBe(30)
        ->and($policy->days('security_state'))->toBeNull()
        ->and(fn () => RetentionPolicy::fromConfig(['categories' => ['everything' => ['days' => 1]]]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RetentionPolicy::fromConfig(['categories' => ['raw_receipts' => ['days' => 0]]]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RetentionPolicy::fromConfig(['categories' => ['raw_receipts' => ['days' => '7']]]))->toThrow(InvalidArgumentException::class);
});

it('allows deletion only with the switch, a recorded approval and a period', function () {
    $approval = ['approved_by' => 'dpo', 'approved_at' => '2026-12-06', 'policy_version' => '1'];
    $categories = ['raw_receipts' => ['days' => 14]];

    expect(RetentionPolicy::fromConfig(['categories' => $categories])->mayDelete('raw_receipts'))->toBeFalse()
        ->and(RetentionPolicy::fromConfig(['auto_delete' => true, 'categories' => $categories])->mayDelete('raw_receipts'))->toBeFalse()
        ->and(RetentionPolicy::fromConfig(['auto_delete' => true, 'approval' => $approval, 'categories' => $categories])->mayDelete('raw_receipts'))->toBeTrue()
        ->and(RetentionPolicy::fromConfig(['auto_delete' => true, 'approval' => $approval, 'categories' => $categories])->mayDelete('financial_evidence'))->toBeFalse();
});
