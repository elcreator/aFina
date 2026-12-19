<?php

use Elcreator\aFina\Support\AdviceNotice;
use Elcreator\aFina\Support\WordingCheck;

it('reads English without a translator and falls back to it for a missing translation', function () {
    $silent = new class () {
        public function get(string $key, array $replace = [], ?string $locale = null): string
        {
            return $locale === 'en' ? 'english ' . $key : $key;
        }
    };

    expect(AdviceNotice::for()->summary())->toStartWith('These examples explain how the software works.')
        ->and(AdviceNotice::for($silent)->summary())->toBe('english aFina::global.advice_notice_summary')
        ->and(AdviceNotice::for()->paragraphs())->toHaveCount(4)
        ->and(AdviceNotice::for()->plain())->toContain('(version ' . AdviceNotice::VERSION . ')')->toContain(AdviceNotice::for()->summary());
});

it('keeps docs/professional-advice.md equal to the shipped text', function () {
    $docs = preg_replace('/\s+/', ' ', (string) file_get_contents(dirname(__DIR__, 2) . '/' . AdviceNotice::DOCS));
    $notice = AdviceNotice::for();

    foreach ([$notice->summary(), ...$notice->paragraphs()] as $text) {
        expect($docs)->toContain($text);
    }

    expect($docs)->toContain('Notice version ' . AdviceNotice::VERSION);
});

it('passes the wording check itself', function () {
    expect(WordingCheck::text(AdviceNotice::for()->plain()))->toBe([]);
});
