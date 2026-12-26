<?php

declare(strict_types=1);

namespace I18next;

/**
 * Picks the plural suffix (_one, _few, _ordinal_two, ...) for a language and count.
 *
 * @internal
 */
final class PluralResolver
{
    /** @var array<string, PluralRules|false> false = the dummy rule */
    private array $cache = [];
    public Logger $logger;

    /** @param array<string, mixed> $options */
    public function __construct(private LanguageUtils $languageUtils, private array $options, Logger $logger)
    {
        $this->logger = $logger->create('pluralResolver');
    }

    public function clearCache(): void
    {
        $this->cache = [];
    }

    /** @param array<string, mixed> $options */
    private function rule(mixed $code, array $options = []): PluralRules|false
    {
        // Intl.PluralRules(undefined) uses the default locale (en in Node).
        $code = Js::isNullish($code) ? 'en' : Js::rstr($code);
        $cleaned = Utils::cleanedCode($code === 'dev' ? 'en' : $code);
        $kind = Js::truthy($options['ordinal'] ?? null) ? 'ordinal' : 'cardinal';
        $key = $cleaned . "\0" . $kind;
        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }
        try {
            $found = PluralRules::forLocale($cleaned, $kind);
        } catch (InvalidLocaleException) {
            if (preg_match('/-|_/', $code) !== 1) {
                return false;
            }
            return $this->rule($this->languageUtils->getLanguagePartFromCode($code), $options);
        }
        if (count($this->cache) >= 1000) {
            $this->cache = [];
        }
        return $this->cache[$key] = $found;
    }

    /** @return list<string> */
    private function categoriesOf(PluralRules|false $rule): array
    {
        return $rule === false ? ['one', 'other'] : $rule->categoryList();
    }

    private function select(PluralRules|false $rule, mixed $count): string
    {
        if ($rule === false) {
            return (is_int($count) || is_float($count)) && $count == 1 ? 'one' : 'other';
        }
        return $rule->selectCategory($count);
    }

    /** @param array<string, mixed> $options */
    public function needsPlural(mixed $code, array $options = []): bool
    {
        return count($this->categoriesOf($this->rule($code, $options))) > 1;
    }

    /**
     * @param array<string, mixed> $options
     * @return list<string>
     */
    public function getPluralFormsOfKey(mixed $code, string $key, array $options = []): array
    {
        return array_map(static fn ($s) => $key . $s, $this->getSuffixes($code, $options));
    }

    /**
     * @param array<string, mixed> $options
     * @return list<string>
     */
    public function getSuffixes(mixed $code, array $options = []): array
    {
        $prepend = Js::rstr($this->options['prepend'] ?? null);
        $ordinal = Js::truthy($options['ordinal'] ?? null);
        $cats = $this->categoriesOf($this->rule($code, $options));
        usort($cats, static fn ($a, $b) => array_search($a, PluralRules::ORDER, true) <=> array_search($b, PluralRules::ORDER, true));
        return array_map(static fn ($c) => $prepend . ($ordinal ? "ordinal$prepend" : '') . $c, $cats);
    }

    /** @param array<string, mixed> $options */
    public function getSuffix(mixed $code, mixed $count, array $options = []): string
    {
        $prepend = Js::rstr($this->options['prepend'] ?? null);
        $ordinal = Js::truthy($options['ordinal'] ?? null);
        if ($count === null || $count === false) {
            $count = 0;
        } elseif ($count === true) {
            $count = 1;
        }
        return $prepend . ($ordinal ? "ordinal$prepend" : '') . $this->select($this->rule($code, $options), $count);
    }
}
