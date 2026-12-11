<?php

use Elcreator\aFina\Connections\ConfigEquality;

it('matches objects in any key order and keeps list order and scalar types strict', function () {
    expect(ConfigEquality::same(['a' => 1, 'b' => ['x' => true, 'y' => [1, 2]]], ['b' => ['y' => [1, 2], 'x' => true], 'a' => 1]))->toBeTrue()
        ->and(ConfigEquality::same(['list' => [1, 2]], ['list' => [2, 1]]))->toBeFalse()
        ->and(ConfigEquality::same(['timeout' => 30], ['timeout' => '30']))->toBeFalse()
        ->and(ConfigEquality::same(['on' => true], ['on' => 1]))->toBeFalse()
        ->and(ConfigEquality::same(['a' => 1], ['a' => 1, 'b' => 2]))->toBeFalse();
});

it('matches an object with numeric keys whichever order the database returns them in', function () {
    $written = json_decode('{"map":{"1":"one","0":"zero"}}', true);
    $read = json_decode('{"map":{"0":"zero","1":"one"}}', true);

    expect(ConfigEquality::same($written, $read))->toBeTrue()
        ->and(ConfigEquality::same($written, ['map' => ['one', 'zero']]))->toBeFalse();
});
