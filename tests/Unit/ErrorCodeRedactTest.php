<?php

use Elcreator\aFina\Delivery\ErrorCode;
use Elcreator\aFina\Security\SecretMask;

const AFINA_LONG_CODE = 'SAMPLE_POLICY_CANCEL_WITH_PAYMENTS'; // 34 characters

it('keeps a long code at the head of an error', function (string $error) {
    expect(ErrorCode::redact($error))->toBe($error)
        ->and(ErrorCode::of(ErrorCode::redact($error)))->toBe(AFINA_LONG_CODE);
})->with([
    'before a message' => [AFINA_LONG_CODE . ': the order has payments.'],
    'after the class' => ['SampleException: ' . AFINA_LONG_CODE . ': the order has payments.'],
    'without a message' => [AFINA_LONG_CODE . ':'],
]);

it('masks everything else as any text', function (string $error) {
    expect(ErrorCode::redact($error))->toBe(SecretMask::redact($error))->toContain(SecretMask::MASK);
})->with([
    'no colon' => [AFINA_LONG_CODE],
    'not at the head' => ['Stopped by ' . AFINA_LONG_CODE . ': see there'],
    'glued to a value' => [AFINA_LONG_CODE . ':x9y8'],
    'a digit' => ['SAMPLE_POLICY_CANCEL_WITH_PAYMENTS_2: x'],
    'lower case' => ['sample_policy_cancel_with_payments: x'],
    'one word' => [str_repeat('ABCDEFGH', 5) . ': x'],
    'a double underscore' => ['SAMPLE_POLICY__CANCEL_WITH_PAYMENTS: x'],
    'a longer code than the column holds' => [str_repeat('SAMPLE_', 9) . 'CODE: x'],
]);

it('masks secrets after the code, also one the code names', function () {
    $secret = str_repeat('x9Y8', 10);

    expect(ErrorCode::redact(AFINA_LONG_CODE . ": refused for {$secret}"))->toBe(AFINA_LONG_CODE . ': refused for ' . SecretMask::MASK)
        ->and(ErrorCode::redact(AFINA_LONG_CODE . ': ' . AFINA_LONG_CODE))->toBe(AFINA_LONG_CODE . ': ' . SecretMask::MASK)
        ->and(ErrorCode::redact('THE_PROVIDER_REFUSED_THE_ACCESS_TOKEN: x9y8 again'))->toBe('THE_PROVIDER_REFUSED_THE_ACCESS_TOKEN: ' . SecretMask::MASK . ' again')
        ->and(ErrorCode::redact("SHORT_CODE: {$secret}"))->toBe('SHORT_CODE: ' . SecretMask::MASK);
});

it('keeps to the limit with the code in place', function () {
    $error = AFINA_LONG_CODE . ': ' . str_repeat('word ', 100);

    expect(strlen(ErrorCode::redact($error, 100)))->toBeLessThanOrEqual(100)
        ->and(ErrorCode::redact($error, 100))->toStartWith(AFINA_LONG_CODE . ': word')->toEndWith('...');
});
