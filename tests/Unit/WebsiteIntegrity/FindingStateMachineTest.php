<?php

use App\Core\Services\WebsiteIntegrity\CheckResult;
use App\Core\Services\WebsiteIntegrity\FindingStateMachine as Machine;

function fsmResult(string $outcome, ?string $token = null, int $required = 1): CheckResult
{
    return new CheckResult('development', 'meadow-view', 'Meadow View', 'rule', null, $outcome, 'meadow-view', null, verificationToken: $token, requiredDistinctTokens: $required);
}

function fsmApply(array $outcomes): array
{
    $state = ['state' => null, 'failure_streak' => 0, 'pass_streak' => 0, 'tokens' => [], 'recurring' => false];
    $trail = [];
    foreach ($outcomes as $outcome) {
        $state = Machine::next($state, is_array($outcome) ? fsmResult(...$outcome) : fsmResult($outcome));
        $trail[] = $state['state'] ?? 'none';
    }

    return $trail;
}

it('walks the finding lifecycle', function (array $outcomes, array $states) {
    expect(fsmApply($outcomes))->toBe($states);
})->with([
    'confirmed after two failures' => [['fail', 'fail'], ['unverified', 'active']],
    'transient when not repeated' => [['fail', 'pass'], ['unverified', 'transient']],
    'inconclusive changes nothing' => [['fail', 'inconclusive', 'inconclusive', 'fail'], ['unverified', 'unverified', 'unverified', 'active']],
    'recovery needs two passes' => [['fail', 'fail', 'pass', 'pass'], ['unverified', 'active', 'recovering', 'resolved']],
    'relapse during recovery' => [['fail', 'fail', 'pass', 'fail'], ['unverified', 'active', 'recovering', 'active']],
    'recurrence after recovery' => [['fail', 'fail', 'pass', 'pass', 'fail', 'fail'], ['unverified', 'active', 'recovering', 'resolved', 'unverified', 'active']],
    'failed pages never recover' => [['fail', 'fail', 'inconclusive', 'inconclusive'], ['unverified', 'active', 'active', 'active']],
    'pass without a finding records nothing' => [['pass', 'inconclusive'], ['none', 'none']],
]);

it('needs failures against distinct evidence when the result depends on it', function () {
    expect(fsmApply([['fail', 'snap:1', 2], ['fail', 'snap:1', 2], ['fail', 'snap:2', 2]]))
        ->toBe(['unverified', 'unverified', 'active']);
});

it('flags recurrences and asks for a recheck only when it would advance the finding', function () {
    $state = ['state' => 'resolved', 'failure_streak' => 0, 'pass_streak' => 2, 'tokens' => [], 'recurring' => false];
    $state = Machine::next($state, fsmResult('fail'));
    expect($state['transition'])->toBe('reappeared')
        ->and(Machine::recheckWouldAdvance($state, fsmResult('fail')))->toBeTrue();

    $state = Machine::next($state, fsmResult('fail'));
    expect($state['transition'])->toBe('recurred')
        ->and($state['recurred_now'])->toBeTrue()
        ->and(Machine::recheckWouldAdvance($state, fsmResult('fail')))->toBeFalse();

    $feed = Machine::next(['state' => null, 'failure_streak' => 0, 'pass_streak' => 0, 'tokens' => [], 'recurring' => false], fsmResult('fail', 'snap:1', 2));
    expect(Machine::recheckWouldAdvance($feed, fsmResult('fail', 'snap:1', 2)))->toBeFalse();
});
