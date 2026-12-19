<?php

use Elcreator\aFina\Security\SecretMask;

const AFINA_LONG_CODE = 'SAMPLE_POLICY_CANCEL_WITH_PAYMENTS'; // 34 characters

it('keeps a long error code readable', function (string $text) {
    expect(SecretMask::redact($text))->toBe($text);
})->with([
    'alone' => [AFINA_LONG_CODE],
    'before a message' => ['SampleException: ' . AFINA_LONG_CODE . ': the order has payments.'],
    'at the end of a sentence' => ['Stopped by ' . AFINA_LONG_CODE . '. Try again, see ' . AFINA_LONG_CODE . '.'],
    'in brackets' => ['Stopped (' . AFINA_LONG_CODE . ') [' . AFINA_LONG_CODE . ']'],
    'in JSON' => ['{"code":"' . AFINA_LONG_CODE . '","order":1}'],
    'two codes' => [AFINA_LONG_CODE . ' ' . AFINA_LONG_CODE . ', ' . AFINA_LONG_CODE],
    'two words' => ['ABCDEFGHIJKLMNOPQRST_ABCDEFGHIJKLMNOPQRST'],
]);

it('still masks what only resembles a code', function (string $token) {
    expect(SecretMask::redact($token))->toBe(SecretMask::MASK)
        ->and(SecretMask::redact("Failed: {$token} was refused"))->toBe('Failed: ' . SecretMask::MASK . ' was refused');
})->with([
    'no underscore' => [str_repeat('ABCDEFGH', 5)],
    'a digit' => ['SAMPLE_POLICY_CANCEL_WITH_PAYMENTS_2'],
    'a digit in a word' => ['SAMPLE_POLICY_CANCEL_W1TH_PAYMENTS'],
    'lower case' => ['sample_policy_cancel_with_payments'],
    'one lower-case letter' => ['SAMPLE_POLICY_CANCEL_WITH_PAYMENTs'],
    'a double underscore' => ['SAMPLE_POLICY__CANCEL_WITH_PAYMENTS'],
    'a leading underscore' => ['_' . AFINA_LONG_CODE],
    'a trailing underscore' => [AFINA_LONG_CODE . '_'],
    'a slash' => ['SAMPLE_POLICY/CANCEL_WITH_PAYMENTS'],
    'a plus' => ['SAMPLE_POLICY+CANCEL_WITH_PAYMENTS'],
    'padding' => [AFINA_LONG_CODE . '=='],
    'a secret glued behind' => [AFINA_LONG_CODE . 'x9y8z7'],
    'a secret glued in front' => ['x9y8z7' . AFINA_LONG_CODE],
    'a secret joined by an underscore' => [AFINA_LONG_CODE . '_x9y8z7'],
]);

it('masks a code that another character makes a part of something longer', function (string $before, string $after) {
    expect(SecretMask::redact($before . AFINA_LONG_CODE . $after))->toBe($before . SecretMask::MASK . $after);
})->with([
    'a hyphen behind' => ['', '-x9y8'],
    'a hyphen in front' => ['x9y8-', ''],
    'a dot inside' => ['', '.x9y8'],
    'a dot in front' => ['x9y8.', ''],
    'a colon inside' => ['', ':x9y8'],
    'a colon in front' => ['x9y8:', ''],
    'an equals sign in front' => ['v=', ''],
    'another symbol' => ['', '$x9y8'],
    'a letter outside ASCII' => ['', "\u{00E9}"],
    'a letter outside ASCII in front' => ["\u{00E0}", ''],
]);

it('masks a secret next to a readable code', function () {
    $secret = str_repeat('x9Y8', 10);

    expect(SecretMask::redact(AFINA_LONG_CODE . ": {$secret}"))->toBe(AFINA_LONG_CODE . ': ' . SecretMask::MASK)
        ->and(SecretMask::redact("{$secret} " . AFINA_LONG_CODE))->toBe(SecretMask::MASK . ' ' . AFINA_LONG_CODE);
});

it('applies the rules for credentials before a code is kept', function () {
    $code = AFINA_LONG_CODE;

    expect(SecretMask::redact("https://user:{$code}@host.test/x"))->toBe('https://' . SecretMask::MASK . '@host.test/x')
        ->and(SecretMask::redact("Bearer {$code}"))->toBe('Bearer ' . SecretMask::MASK)
        ->and(SecretMask::redact("password: {$code}"))->toBe('password: ' . SecretMask::MASK)
        ->and(SecretMask::redact("{\"api_key\":\"{$code}\"}"))->toBe('{"api_key":"' . SecretMask::MASK . '"}');
});

it('masks a code-like start of a token that the input limit cuts', function () {
    // The spaces collapse, so the last 34 bytes of the 8192 that are read get into the answer.
    $padding = str_repeat(' ', 8192 - strlen(AFINA_LONG_CODE) - 1);

    expect(SecretMask::redact('a' . $padding . AFINA_LONG_CODE . 'x9y8z7'))->toBe('a ' . SecretMask::MASK)
        ->and(SecretMask::redact('a' . $padding . AFINA_LONG_CODE))->toBe('a ' . AFINA_LONG_CODE);
});
