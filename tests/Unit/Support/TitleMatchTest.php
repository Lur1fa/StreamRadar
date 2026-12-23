<?php

use App\Support\TitleMatch;
use App\Support\TitleWords;
use Symfony\Polyfill\Intl\Normalizer\Normalizer as PolyfillNormalizer;

// The same cases run in the browser's twin (resources/js/utils/titleMatch.test.ts).
test('finds a phrase in a title', function (string $title, string $phrase, bool $wholeWord, bool $case, bool $regex, bool $matches) {
    expect(TitleWords::inTitle($title, [['text' => $phrase, 'whole_word' => $wholeWord, 'case' => $case, 'regex' => $regex]]))->toBe($matches);
})->with(fn () => array_map(
    fn (array $c) => [$c['title'], $c['phrase'], $c['whole_word'], $c['case'], $c['regex'] ?? false, $c['matches']],
    json_decode(file_get_contents(__DIR__.'/../../Fixtures/title-match.json'), true),
));

test('a regular expression that takes too long or is broken finds nothing', function () {
    expect(TitleMatch::matches(str_repeat('a', 139).'!', '(a+)+$'))->toBeFalse()
        ->and(TitleMatch::matches('(re', '(re'))->toBeFalse()
        ->and(TitleMatch::validPattern('(re'))->toBeFalse()
        ->and(TitleMatch::validPattern('a/b~#'))->toBeTrue();
});

test('invalid UTF-8 is compared as it is', function () {
    expect(TitleMatch::contains("RERUN \xC3\x28", 'rerun'))->toBeTrue();
});

// The Docker image has no intl extension.
test('the polyfill turns fancy letters into plain ones too', function () {
    expect(PolyfillNormalizer::normalize('𝗥𝗘𝗥𝗨𝗡 ＲＥＲＵＮ', PolyfillNormalizer::FORM_KC))->toBe('RERUN RERUN');
});
