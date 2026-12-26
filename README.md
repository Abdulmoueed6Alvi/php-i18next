# i18next for PHP

[![CI](https://github.com/Abdulmoueed6Alvi/php-i18next/actions/workflows/ci.yml/badge.svg)](https://github.com/Abdulmoueed6Alvi/php-i18next/actions/workflows/ci.yml)

A PHP port of [i18next](https://www.i18next.com), the translation library most React, Vue, Svelte and
Next.js apps use. Your PHP backend reads the **same i18next JSON files** as your frontend and gets the
same answers: keys, namespaces, plurals, context, interpolation, `$t()` nesting and fallback languages.

Typical use: a Laravel, Symfony or plain PHP app with an i18next frontend that also sends emails,
notifications, PDFs or API error messages. Instead of keeping a second copy of every string in
`lang/*.php` or XLIFF files, point this library at `public/locales` and call `t` with the keys the
frontend already uses.

```php
use I18next\I18next;

$i18n = new I18next(['lng' => 'en', 'fallbackLng' => 'en']);
$i18n->loadDirectory(__DIR__ . '/examples/locales');   // <dir>/<lng>/<ns>.json

echo $i18n->t('welcome', ['name' => 'Ada']), "\n";               // "Welcome back, Ada!"
echo $i18n->t('cart.items', ['count' => 0]), "\n";               // "Your cart is empty"     (cart.items_zero)
echo $i18n->t('cart.items', ['count' => 3]), "\n";               // "3 items in your cart"   (cart.items_other)
echo $i18n->t('order.shipped', ['id' => 7, 'context' => 'express']), "\n";
echo $i18n->t('footer'), "\n";                                    // "Thanks for shopping with $t(brand)" is nested
```

- Behaves like **i18next 27.2.15**. The test suite runs every scenario through i18next itself in Node
  and through this library: 212 hand-written calls and thousands of random ones (random translation files,
  options, languages and data) must give the same result. Before the first release, about 380,000 random
  calls matched.
- Plural forms come from **CLDR 48**, picked the way `Intl.PluralRules` picks them in Node, for every CLDR
  locale, cardinal and ordinal (Russian `one/few/many`, Arabic's six forms, `_ordinal_two` for "2nd").
  Checked against Node for over 1,500 locale and type pairs.
- Uses the current i18next JSON format (v4: `key_one`, `key_other`). Older PHP ports of i18next follow
  the format of 2020 and before (`key_plural`, `key_0`), which today's i18next no longer writes.
- No dependencies. PHP 8.1+ with mbstring.

## Install

```sh
composer require abdulmoueed6alvi/i18next
```

## Translation files

Use the files your frontend already has. The default layout is the one `i18next-http-backend` loads:

```
public/locales/
  en/translation.json
  en/common.json
  de/translation.json
```

```php
$i18n = new I18next(['lng' => 'en', 'fallbackLng' => 'en', 'ns' => ['translation', 'common']]);
$i18n->loadDirectory('public/locales');
$i18n->loadDirectory('locales', '{{lng}}.json');       // locales/en.json, one namespace
I18next::readDirectory('public/locales');              // ['en' => ['translation' => [...]]]
```

Or pass the resources directly:

```php
$i18n = new I18next([
    'lng' => 'en',
    'fallbackLng' => 'en',
    'resources' => [
        'en' => ['translation' => ['hello' => 'Hello {{name}}']],
        'de' => ['translation' => ['hello' => 'Hallo {{name}}']],
    ],
]);
echo $i18n->t('hello', ['name' => 'Ada', 'lng' => 'de']), "\n";   // "Hallo Ada"
```

## What works

Options have the names they have in i18next, so a shared JSON config works too:
`new I18next(json_decode($json, true))`. In `t()`, everything that is not an option is interpolation data.

| Feature | Example |
| --- | --- |
| Nested and flat keys | `t('inbox.title')`, `['flat.key' => '...']` |
| Namespaces | `t('common:save')`, `t('save', ['ns' => 'common'])`, `fallbackNS` |
| Interpolation, escaped by default | `"Hi {{name}}"`, `"{{- html}}"`, `"{{user.name}}"`, `interpolation.defaultVariables` |
| Plurals (CLDR) | `key_one`, `key_few`, `key_many`, `key_other`, `key_zero` for 0 |
| Ordinals | `t('place', ['count' => 2, 'ordinal' => true])` → `place_ordinal_two` |
| Context | `t('friend', ['context' => 'female'])`, `friend_female_one` |
| Nesting | `"$t(brand)"`, `"$t(key, {\"count\": {{n}} })"`, `"$t(key, uppercase)"` |
| Defaults | `t('new.key', 'Default text')`, `defaultValue`, `defaultValue_one` |
| Fallbacks | `'fallbackLng' => 'en'`, `['de', 'en']`, `['de-CH' => ['de'], 'default' => ['en']]` |
| Language codes | `de-AT` → `de` → fallbacks, `load`, `supportedLngs`, `lowerCaseLng` |
| Objects and arrays | `returnObjects`, `joinArrays` |
| Several keys | `t(["error.$code", 'error.unknown'])` |
| Missing keys | `saveMissing`, `missingKeyHandler`, `parseMissingKeyHandler` |
| Details | `t('key', ['returnDetails' => true])` → `Details` (`res`, `usedLng`, `exactUsedKey`, ...) |
| Text direction | `$i18n->dir('ar')` → `"rtl"` |

## Languages per request

`changeLanguage` sets the language of the instance. In a web app or a queue worker, where one instance
serves many users, give each request or job its own translator instead:

```php
// at startup (a Laravel service provider, a Symfony service)
$translations = new I18next(['fallbackLng' => 'en', 'ns' => ['translation', 'emails']]);
$translations->loadDirectory(__DIR__ . '/examples/locales');

// in a mailable, job or controller
$t = $translations->getFixedT('de', 'translation');   // language and namespace
echo $t('order.shipped', ['id' => 1042]), "\n";

echo $translations->t('welcome', ['lng' => 'ur', 'name' => 'Ali']), "\n";   // or pass lng on each call
```

`getFixedT($lng, $ns, $keyPrefix)` works like i18next's `getFixedT`.

## Formats

i18next's built-in formats (`number`, `currency`, `datetime`, `relativetime`, `list`) use the browser's
`Intl` API. Register the formats your strings use, for example with PHP's intl extension:

```php
$i18n->addFormatter('money', fn ($value, $lng, $options) => sprintf('%s %.2f', $options['currency'] ?? 'USD', $value));
$i18n->addResource('en', 'translation', 'total', 'Total: {{amount, money(EUR)}}');

// cached: the factory runs once per language and options and returns the formatter
$i18n->addCachedFormatter('number', fn ($lng, $options) => fn ($value) => number_format((float) $value, 2));
```

With ext-intl, `new NumberFormatter($lng, NumberFormatter::CURRENCY)` in a cached formatter gives the
browser's output for most locales. The function gets the value, the language and the options from the
format string, the call's options and `formatParams`. A format that is not registered leaves the value
as it is (i18next logs a warning when `debug` is on).

## Post-processors and events

```php
$i18n->addPostProcessor('shout', fn ($value, $keys, $options, $translator) => strtoupper($value));
echo $i18n->t('hello', ['name' => 'Ada', 'postProcess' => 'shout']), "\n";   // "HELLO ADA"

$i18n->on('missingKey', function ($lngs, $ns, $key, $value) { /* log it */ });
$i18n->on('languageChanged', function ($lng) { /* ... */ });
```

Debug output (`'debug' => true`) goes to the `logger` option (any object with `info`, `warning` and
`error` methods, such as a PSR-3 logger, or a callable `($level, $message)`), or to `error_log()`.

## Plural rules on their own

```php
use I18next\PluralRules;

echo PluralRules::select('ru', 22), "\n";                 // "few"
echo PluralRules::select('en', 3, 'ordinal'), "\n";       // "few"   (3rd)
echo implode(' ', PluralRules::categories('ar')), "\n";   // "zero one two few many other"
```

## Differences from i18next

- No backends, language detectors or `i18nFormat` plugins: load files with `loadDirectory`, pick the
  language from the request yourself. Everything is synchronous.
- The built-in Intl formats are not included (see [Formats](#formats)).
- Selector functions (`t($ => $.key)`) are a TypeScript feature and are not supported; use strings.
- `Intl.getCanonicalLocales` is copied for case and common language and region aliases (`iw` → `he`,
  `DD` → `DE`); a few dozen rare composite aliases (sign languages, old variants) are not applied.
- A `$t()` loop that i18next would end in a stack overflow throws `I18next\NestingException`.
- Interpolation reads arrays only (`{{user.name}}` needs `'user' => ['name' => ...]`), never properties
  or methods of objects, so translators cannot call code.
- PHP arrays cannot tell `{}` from `[]` or keep `{"0": ...}` as an object, so a translation file that
  uses numbers as object keys reads like a list.

## Speed

On PHP 8.3, a simple `t()` with interpolation takes about 30 µs and a plural lookup about 40 µs.

## Development

```sh
composer install
(cd tests/js && npm install)       # i18next and cldr-core for the comparison tests
vendor/bin/phpunit                 # I18NEXT_REQUIRE_JS=1 makes missing Node a failure
I18NEXT_SEEDS=1-50 vendor/bin/phpunit --filter Random     # more random scenarios
node script/generate_plural_data.mjs   # rebuild src/data/plurals.json from CLDR and Node
```

Without Node the comparison tests are skipped and the PHP-only tests still run.

## License

MIT. A port of [i18next](https://github.com/i18next/i18next) (MIT, Copyright (c) 2011-present i18next).
Plural rules and aliases from the Unicode CLDR, under the Unicode License v3. See [LICENSE](LICENSE)
and [NOTICE](NOTICE). Not affiliated with the i18next project.
