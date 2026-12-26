<?php

declare(strict_types=1);

namespace I18next\Tests;

use I18next\InvalidLocaleException;
use I18next\Locale;
use I18next\PluralRules;
use I18next\Tests\Support\CompatRunner;
use PHPUnit\Framework\TestCase;

final class PluralRulesTest extends TestCase
{
    public function testEnglish(): void
    {
        $this->assertSame('one', PluralRules::select('en', 1));
        $this->assertSame('other', PluralRules::select('en', 0));
        $this->assertSame('other', PluralRules::select('en', 1.5));
        $this->assertSame(['one', 'other'], PluralRules::categories('en'));
        $expected = [1 => 'one', 2 => 'two', 3 => 'few', 4 => 'other', 11 => 'other', 12 => 'other', 13 => 'other',
            21 => 'one', 22 => 'two', 23 => 'few', 101 => 'one', 111 => 'other'];
        foreach ($expected as $n => $cat) {
            $this->assertSame($cat, PluralRules::select('en', $n, 'ordinal'), (string) $n);
        }
    }

    public function testSlavicArabicAndRegions(): void
    {
        $this->assertSame(['one', 'few', 'many', 'other'], PluralRules::categories('ru'));
        $this->assertSame('one', PluralRules::select('ru', 21));
        $this->assertSame('few', PluralRules::select('ru', 22));
        $this->assertSame('many', PluralRules::select('ru', 11));
        $this->assertSame('other', PluralRules::select('ru', 1.5));
        $this->assertSame(['zero', 'one', 'two', 'few', 'many', 'other'], PluralRules::categories('ar'));
        $this->assertSame('zero', PluralRules::select('ar', 0));
        $this->assertSame('many', PluralRules::select('ar-EG', 11));
        $this->assertSame('one', PluralRules::select('pt-BR', 0));
        $this->assertSame('other', PluralRules::select('pt-PT', 0));
        $this->assertSame(['other'], PluralRules::categories('ja-JP'));
        $this->assertSame(['one', 'other'], PluralRules::categories('xx'));
        $this->assertSame('one', PluralRules::select('en', 1.0004));
        $this->assertSame('other', PluralRules::select('en', 1.0005));
    }

    public function testRejectsMalformedTags(): void
    {
        foreach (['e', 'en--US', 'abcd', 'en-a', '1234', 'en-US-x'] as $tag) {
            try {
                Locale::canonicalize($tag);
                $this->fail("$tag should be rejected");
            } catch (InvalidLocaleException) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame('en-US', Locale::canonicalize('EN-us'));
        $this->assertSame('zh-Hant-TW', Locale::canonicalize('zh-hant-tw'));
        $this->assertSame('he-IL', Locale::canonicalize('iw-IL'));
        $this->assertSame('de-DE', Locale::canonicalize('de-DD'));
    }

    public function testMatchesIntlForEveryCldrLocale(): void
    {
        if (CompatRunner::node() === null) {
            $this->markTestSkipped('needs node and `npm install` in tests/js');
        }
        $data = CompatRunner::nodeJson('plurals.mjs');
        foreach ($data['out'] as $row) {
            [$locale, $kind, $categories] = $row;
            if ($categories === 'ERR') {
                try {
                    new PluralRules($locale, $kind);
                    $this->fail("$locale should be rejected");
                } catch (InvalidLocaleException) {
                    continue;
                }
            }
            $rules = new PluralRules($locale, $kind);
            $cats = $rules->categoryList();
            sort($cats);
            $this->assertSame($categories, implode(' ', $cats), "$locale $kind categories");
            $mine = array_map(fn ($n) => $rules->selectCategory($n), $data['nums']);
            $this->assertSame($row[3], implode(',', $mine), "$locale $kind");
        }
    }

    public function testCanonicalLocalesMatchIntl(): void
    {
        if (CompatRunner::node() === null) {
            $this->markTestSkipped('needs node and `npm install` in tests/js');
        }
        // A few dozen rare composite aliases (sign languages, old variants) are not applied.
        $pairs = CompatRunner::nodeJson('locales.mjs');
        $same = 0;
        foreach ($pairs as [$tag, $want]) {
            try {
                $got = Locale::canonicalize($tag);
            } catch (InvalidLocaleException) {
                $got = null;
            }
            $same += $got === $want ? 1 : 0;
        }
        $this->assertGreaterThan(0.98, $same / count($pairs), "$same of " . count($pairs));
    }
}
