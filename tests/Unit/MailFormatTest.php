<?php

use Elcreator\aFina\BuyerMail\MailFormat;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\Money;

/** ICU versions put different spaces. */
function afinaFormatted(array $params, string $language): array
{
    return array_map(static fn ($value) => is_string($value) ? preg_replace('/[\p{Zs}\s]+/u', ' ', $value) : $value, MailFormat::params($params, $language));
}

const AFINA_PLAIN_VALUES = ['TOTAL' => '1234.50 EUR', 'ISSUE_DATE' => '2027-01-15', 'DUE_DATE' => '', 'ORDER_NUMBER' => '2027-01-15', 'PAID' => true];

it('writes amounts and dates as the language does, and nothing else', function (string $language, string $total, string $date) {
    expect(afinaFormatted(AFINA_PLAIN_VALUES, $language))->toBe(['TOTAL' => $total, 'ISSUE_DATE' => $date] + AFINA_PLAIN_VALUES);
})->with([
    ['sk', '1 234,50 €', '15. 1. 2027'],
    ['en', '€1,234.50', 'Jan 15, 2027'],
    ['de', '1.234,50 €', '15.01.2027'],
    ['de_AT', '€ 1.234,50', '15.01.2027'],
])->skip(!class_exists(NumberFormatter::class), 'Needs ext-intl.');

it('keeps the value and the decimals of every currency', function (string $language) {
    foreach (array_keys(CurrencyTable::names()) as $code) {
        foreach ([-123456, 5, 0, 999_999_999_999_999] as $minor) {
            $plain = (new Money($minor, $code))->toDecimalString();
            $text = MailFormat::params(['TOTAL' => "{$plain} {$code}"], $language)['TOTAL'];

            expect($text)->not->toBe("{$plain} {$code}")
                ->and(preg_replace('/\D/', '', $text))->toBe(str_replace(['-', '.'], '', $plain))
                ->and(preg_match('/[-\x{2212}]/u', $text))->toBe($minor < 0 ? 1 : 0);

            if (($decimals = CurrencyTable::exponent($code)) > 0) {
                expect(preg_match('/[.,]\d{' . $decimals . '}(?!\d)/', $text))->toBe(1);
            }
        }
    }
})->with(['sk', 'en', 'de'])->skip(!class_exists(NumberFormatter::class), 'Needs ext-intl.');

it('leaves the values as they are when it cannot write them for certain', function (array $params, string $language = 'sk') {
    expect(MailFormat::params($params, $language))->toBe($params);
})->with([
    'a language nobody has' => [AFINA_PLAIN_VALUES, 'xx'],
    'no language' => [AFINA_PLAIN_VALUES, ''],
    'not a language' => [AFINA_PLAIN_VALUES, '../../sk'],
    'more digits than a float holds' => [['TOTAL' => '90071992547409.91 EUR']],
    'not an amount' => [['TOTAL' => '5 euros']],
    'not a date' => [['ISSUE_DATE' => '2027-02-30', 'DUE_DATE' => 'soon']],
]);

it('leaves the values as they are without ext-intl', function () {
    $code = 'if (class_exists("NumberFormatter")) { exit("intl"); } require $argv[1]; echo json_encode(Elcreator\aFina\BuyerMail\MailFormat::params(["TOTAL" => "123.00 EUR", "ISSUE_DATE" => "2027-01-15"], "sk"));';
    $said = (string) shell_exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, '-n', '-r', str_replace('"', "'", $code), '--', afinaPath('src/BuyerMail/MailFormat.php')])));

    if ($said === 'intl') {
        $this->markTestSkipped('ext-intl is built into this PHP.');
    }

    expect(json_decode($said, true))->toBe(['TOTAL' => '123.00 EUR', 'ISSUE_DATE' => '2027-01-15']);
});
