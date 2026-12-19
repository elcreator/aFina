<?php

use Elcreator\aFina\Delivery\ErrorCode;
use Elcreator\aFina\Security\SecretMask;

const AFINA_LONG_CODE = 'SAMPLE_POLICY_CANCEL_WITH_PAYMENTS_2'; // 36 characters

it('keeps a long code that is named apart from the error', function (string $error, string $code) {
    expect(ErrorCode::redact($error, $code))->toBe($error);
})->with([
    'as it is' => [AFINA_LONG_CODE . ': the order has payments.', AFINA_LONG_CODE],
    'in the dotted form' => [AFINA_LONG_CODE . ': the order has payments.', 'sample.policy.cancel_with_payments_2'],
    'after the class' => ['SampleException: ' . AFINA_LONG_CODE . ': the order has payments.', AFINA_LONG_CODE],
]);

it('masks everything else as any text', function (string $error, string $code) {
    expect(ErrorCode::redact($error, $code))->toBe(SecretMask::redact($error))->toContain(SecretMask::MASK);
})->with([
    'no code named' => [AFINA_LONG_CODE . ': x', ''],
    'another code named' => [AFINA_LONG_CODE . ': x', 'permanent'],
    'only a part of it named' => [AFINA_LONG_CODE . ': x', 'SAMPLE_POLICY'],
    'no colon' => [AFINA_LONG_CODE, AFINA_LONG_CODE],
    'not at the head' => ['Stopped by ' . AFINA_LONG_CODE . ': see there', AFINA_LONG_CODE],
    'a longer token' => [AFINA_LONG_CODE . 'X9: x', AFINA_LONG_CODE],
    'twice' => ['x ' . AFINA_LONG_CODE . ': ' . AFINA_LONG_CODE, AFINA_LONG_CODE],
]);

it('masks secrets after the code, also one the code names', function () {
    $secret = str_repeat('x9Y8', 10);
    $token = 'THE_PROVIDER_REFUSED_THE_ACCESS_TOKEN';

    expect(ErrorCode::redact(AFINA_LONG_CODE . ": refused for {$secret}", AFINA_LONG_CODE))->toBe(AFINA_LONG_CODE . ': refused for ' . SecretMask::MASK)
        ->and(ErrorCode::redact(AFINA_LONG_CODE . ': ' . AFINA_LONG_CODE, AFINA_LONG_CODE))->toBe(AFINA_LONG_CODE . ': ' . SecretMask::MASK)
        ->and(ErrorCode::redact("{$token}: x9y8 again", $token))->toBe("{$token}: " . SecretMask::MASK . ' again')
        ->and(ErrorCode::redact("SHORT_CODE: {$secret}", 'SHORT_CODE'))->toBe('SHORT_CODE: ' . SecretMask::MASK);
});

it('keeps to the limit with the code in place', function () {
    $error = AFINA_LONG_CODE . ': ' . str_repeat('word ', 100);

    expect(strlen(ErrorCode::redact($error, AFINA_LONG_CODE, 100)))->toBeLessThanOrEqual(100)
        ->and(ErrorCode::redact($error, AFINA_LONG_CODE, 100))->toStartWith(AFINA_LONG_CODE . ': word')->toEndWith('...');
});
