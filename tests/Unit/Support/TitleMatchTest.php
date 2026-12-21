<?php

use App\Support\TitleMatch;
use Symfony\Polyfill\Intl\Normalizer\Normalizer as PolyfillNormalizer;

// The same cases run in the browser's twin (resources/js/utils/titleMatch.test.ts).
test('finds a phrase in a title', function (string $title, string $phrase, bool $wholeWord, bool $case, bool $matches) {
    expect(TitleMatch::contains($title, $phrase, $wholeWord, $case))->toBe($matches);
})->with(fn () => array_map('array_values', json_decode(file_get_contents(__DIR__.'/../../Fixtures/title-match.json'), true)));

test('invalid UTF-8 is compared as it is', function () {
    expect(TitleMatch::contains("RERUN \xC3\x28", 'rerun'))->toBeTrue();
});

// The Docker image has no intl extension.
test('the polyfill turns fancy letters into plain ones too', function () {
    expect(PolyfillNormalizer::normalize('𝗥𝗘𝗥𝗨𝗡 ＲＥＲＵＮ', PolyfillNormalizer::FORM_KC))->toBe('RERUN RERUN');
});
