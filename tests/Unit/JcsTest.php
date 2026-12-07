<?php

use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\JcsException;

function afinaFixture(string $name): array
{
    return Jcs::decode(file_get_contents(afinaPath("tests/fixtures/protocol/{$name}.json")));
}

it('reproduces the frozen JCS vectors byte for byte', function () {
    foreach (afinaFixture('jcs')['cases'] as $case) {
        expect(Jcs::encode(Jcs::decode($case['input'])))->toBe($case['expected'], $case['name']);
    }
});

it('reproduces the frozen commitment vectors', function () {
    $doc = afinaFixture('commitment');

    foreach ($doc['cases'] as $case) {
        $jcs = Jcs::encode($case['content']);
        $commitment = 'sha256:' . hash('sha256', $doc['domain'] . "\x00" . hex2bin($case['salt_hex']) . $jcs);

        expect($jcs)->toBe($case['jcs'])->and($commitment)->toBe($case['commitment'], $case['name']);
    }
});

it('hashes the payload as sha256 over its JCS form', function () {
    $doc = afinaFixture('event-record');

    expect(Jcs::hash(Jcs::decode($doc['payload_hash_of']['jcs'])))->toBe($doc['payload_hash_of']['payload_hash']);
});

it('keeps unicode verbatim and orders keys by UTF-16 code units', function () {
    expect(Jcs::encode(['é' => 'ü€😀', 'a' => "\u{2028}\x7f"]))->toBe("{\"a\":\"\u{2028}\x7f\",\"é\":\"ü€😀\"}")
        ->and(Jcs::encode(['😀' => 1, 'ﬁ' => 2, 'a' => 3]))->toBe('{"a":3,"😀":1,"ﬁ":2}')
        ->and(Jcs::encode("\x00\x08\x1f\"\\/"))->toBe('"\u0000\b\u001f\"\\\\/"');
});

it('rejects invalid UTF-8, NaN, unsafe integers and non-JSON values', function (mixed $value) {
    Jcs::encode($value);
})->throws(JcsException::class)->with([
    'bad utf-8' => ["\xff"],
    'bad utf-8 key' => [["\xff" => 1]],
    'nan' => [NAN],
    'infinity' => [INF],
    'big int' => [9007199254740992],
    'object' => [new DateTimeImmutable()],
    'nested closure' => [[fn () => 1]],
]);

it('formats floats like ECMAScript', function () {
    expect(Jcs::encode([1.5, -0.0, 1e21, 1e-7, 0.000001, 123456789012345680000.0, 100.0, 1.0E+25]))
        ->toBe('[1.5,0,1e+21,1e-7,0.000001,123456789012345680000,100,1e+25]');
});

it('distinguishes empty object from empty array and numeric-key objects', function () {
    $v = Jcs::decode('{"a":{},"b":[],"c":{"0":1},"d":{"1":2}}');

    expect(Jcs::encode($v))->toBe('{"a":{},"b":[],"c":{"0":1},"d":{"1":2}}');
});

it('rejects malformed JSON and excessive nesting', function () {
    expect(fn () => Jcs::decode('{'))->toThrow(JcsException::class)
        ->and(fn () => Jcs::encode(json_decode(str_repeat('[', 600) . str_repeat(']', 600), true, 1000)))->toThrow(JcsException::class);
});
