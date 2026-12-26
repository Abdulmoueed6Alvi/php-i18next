<?php

declare(strict_types=1);

namespace I18next;

/**
 * Language code handling: formatting, fallbacks and the lookup order
 * ("de-AT" -> "de" -> fallbacks).
 *
 * @internal
 */
final class LanguageUtils
{
    public Logger $logger;
    /** @var array<string, string> */
    private array $formatted = [];
    /** @var array<string, list<mixed>> */
    private array $hierarchyCache = [];
    private mixed $cachedFallback;

    /** @param array<string, mixed> $options */
    public function __construct(public array &$options, Logger $logger)
    {
        $this->logger = $logger->create('languageUtils');
        $this->cachedFallback = Undefined::value();
    }

    private function opt(string $key): mixed
    {
        return $this->options[$key] ?? null;
    }

    public function clearCache(): void
    {
        $this->formatted = [];
        $this->hierarchyCache = [];
    }

    public function getScriptPartFromCode(mixed $code): mixed
    {
        $code = Utils::cleanedCode($code);
        if (!is_string($code) || !str_contains($code, '-')) {
            return null;
        }
        $p = explode('-', $code);
        if (count($p) === 2) {
            return null;
        }
        array_pop($p);
        if (strtolower($p[count($p) - 1]) === 'x') {
            return null;
        }
        return $this->formatLanguageCode(implode('-', $p));
    }

    public function getLanguagePartFromCode(mixed $code): mixed
    {
        $code = Utils::cleanedCode($code);
        if (!is_string($code) || $code === '') {
            return $code;
        }
        if (!str_contains($code, '-')) {
            return $this->formatLanguageCode($code);
        }
        return $this->formatLanguageCode(explode('-', $code)[0]);
    }

    public function formatLanguageCode(mixed $code): mixed
    {
        if (!is_string($code)) {
            return $code;
        }
        if (array_key_exists($code, $this->formatted)) {
            return $this->formatted[$code];
        }
        if (count($this->formatted) >= 1000) {
            $this->formatted = [];
        }
        return $this->formatted[$code] = $this->formatUncached($code);
    }

    public function isSupportedCode(mixed $code): bool
    {
        if ($this->opt('load') === 'languageOnly' || Js::truthy($this->opt('nonExplicitSupportedLngs'))) {
            $code = $this->getLanguagePartFromCode($code);
        }
        $lst = $this->opt('supportedLngs');
        if (!Js::truthy($lst) || $lst === []) {
            return true;
        }
        if (is_string($lst)) {
            return is_string($code) && str_contains($lst, $code);
        }
        if (!is_array($lst)) {
            return false;
        }
        if (Js::isDict($lst)) {
            return is_string($code) && array_key_exists($code, $lst);
        }
        $formatted = $this->formatLanguageCode($code);
        foreach ($lst as $l) {
            if ($this->formatLanguageCode($l) === $formatted) {
                return true;
            }
        }
        return false;
    }

    public function getBestMatchFromCodes(mixed $codes): mixed
    {
        if (!Js::present($codes)) {
            return null;
        }
        $codes = Js::toList($codes);
        $found = null;
        $supported = $this->opt('supportedLngs');
        foreach ($codes as $code) {
            if (Js::truthy($found)) {
                break;
            }
            $cleaned = $this->formatLanguageCode($code);
            if (!Js::present($supported) || $this->isSupportedCode($cleaned)) {
                $found = $cleaned;
            }
        }
        if (!Js::truthy($found) && Js::present($supported)) {
            foreach ($codes as $code) {
                if (Js::truthy($found)) {
                    break;
                }
                $scOnly = $this->getScriptPartFromCode($code);
                if ($this->isSupportedCode($scOnly)) {
                    $found = $scOnly;
                    continue;
                }
                $lngOnly = $this->getLanguagePartFromCode($code);
                if ($this->isSupportedCode($lngOnly)) {
                    $found = $lngOnly;
                    continue;
                }
                $lngText = Js::rstr($lngOnly);
                foreach (Js::toList($supported) as $x) {
                    $l = Js::rstr($this->formatLanguageCode($x));
                    if ($l === $lngOnly) {
                        $found = $l;
                        break;
                    }
                    if (!str_contains($l, '-') && !str_contains($lngText, '-')) {
                        continue;
                    }
                    if (str_contains($l, '-') && !str_contains($lngText, '-') && substr($l, 0, (int) strpos($l, '-')) === $lngOnly) {
                        $found = $l;
                        break;
                    }
                }
            }
        }
        if (!Js::truthy($found)) {
            $fb = Js::seq($this->getFallbackCodes($this->opt('fallbackLng')));
            $found = $fb[0] ?? null;
        }
        return $found;
    }

    /**
     * The fallback codes for a code. Like i18next, with no code and a
     * {"default": "en"} table this is the string itself (callers then read
     * its characters, as JavaScript would).
     */
    public function getFallbackCodes(mixed $fallbacks, mixed $code = null): mixed
    {
        if (!Js::truthy($fallbacks)) {
            return [];
        }
        if (Js::isCallable($fallbacks)) {
            $fallbacks = $fallbacks($code);
        }
        if (is_string($fallbacks)) {
            $fallbacks = [$fallbacks];
        }
        if (Js::isList($fallbacks)) {
            return $fallbacks;
        }
        if (!Js::isDict($fallbacks)) {
            return [];
        }
        $own = static fn (mixed $k): mixed => is_string($k) && array_key_exists($k, $fallbacks) ? $fallbacks[$k] : null;
        if ($code === null || $code === false) {
            $d = $own('default');
            return Js::pyTruthy($d) ? $d : [];
        }
        $found = $own($code);
        if (!Js::truthy($found)) {
            $found = $own($this->getScriptPartFromCode($code));
        }
        if (!Js::truthy($found)) {
            $found = $own($this->formatLanguageCode($code));
        }
        if (!Js::truthy($found)) {
            $found = $own($this->getLanguagePartFromCode($code));
        }
        if (!Js::truthy($found)) {
            $found = $own('default');
        }
        if (is_string($found)) {
            $found = [$found];
        }
        return Js::truthy($found) && is_array($found) ? array_values($found) : [];
    }

    /** @return list<mixed> */
    public function toResolveHierarchy(mixed $code, mixed $fallbackCode = null): array
    {
        if (func_num_args() < 2) {
            $fallbackCode = Undefined::value();
        }
        $fallback = $this->opt('fallbackLng');
        $fallbackKey = Js::isList($fallback) ? implode('|', array_map([Js::class, 'rstr'], $fallback)) : $fallback;
        if (!Js::strictEqual($fallbackKey, $this->cachedFallback) || Js::isCallable($fallback)) {
            $this->hierarchyCache = [];
            $this->cachedFallback = $fallbackKey;
        }
        $cacheable = is_string($code)
            && ($fallbackCode instanceof Undefined || $fallbackCode === false || is_string($fallbackCode))
            && !($fallbackCode instanceof Undefined && Js::isCallable($fallback))
            && !Js::isDict($fallbackKey);
        $cacheKey = $cacheable
            ? $code . "\0" . ($fallbackCode instanceof Undefined ? "\0undefined" : Js::toJson($fallbackCode))
            : null;
        if ($cacheKey !== null && array_key_exists($cacheKey, $this->hierarchyCache)) {
            return $this->hierarchyCache[$cacheKey];
        }
        $source = $fallbackCode === false ? [] : $fallbackCode;
        if (!Js::truthy($source)) {
            $source = $this->opt('fallbackLng') ?: [];
        }
        $fallbacks = Js::seq($this->getFallbackCodes($source, $code));
        $codes = [];
        $add = function (mixed $c) use (&$codes): void {
            if (!Js::truthy($c)) {
                return;
            }
            if ($this->isSupportedCode($c)) {
                $codes[] = $c;
            } else {
                $this->logger->warn('rejecting language code not found in supportedLngs: ' . Js::rstr($c));
            }
        };
        $load = $this->opt('load');
        if (is_string($code) && (str_contains($code, '-') || str_contains($code, '_'))) {
            if ($load !== 'languageOnly') {
                $add($this->formatLanguageCode($code));
            }
            if ($load !== 'languageOnly' && $load !== 'currentOnly') {
                $add($this->getScriptPartFromCode($code));
            }
            if ($load !== 'currentOnly') {
                $add($this->getLanguagePartFromCode($code));
            }
        } elseif (is_string($code)) {
            $add($this->formatLanguageCode($code));
        }
        foreach ($fallbacks as $fc) {
            $formatted = $this->formatLanguageCode($fc);
            if (!in_array($formatted, $codes, true)) {
                $add($formatted);
            }
        }
        if ($cacheKey !== null) {
            if (count($this->hierarchyCache) >= 1000) {
                $this->hierarchyCache = [];
            }
            $this->hierarchyCache[$cacheKey] = $codes;
        }
        return $codes;
    }

    private function formatUncached(string $code): string
    {
        $hasSubtags = str_contains($code, '-');
        if ($hasSubtags || $this->opt('cleanCode') !== false) {
            try {
                $canonical = Locale::canonicalize($code);
            } catch (InvalidLocaleException) {
                $canonical = null;
            }
            if ($canonical !== null && $canonical !== '' && ($hasSubtags || strtolower($canonical) === strtolower($code))) {
                return Js::truthy($this->opt('lowerCaseLng')) ? strtolower($canonical) : $canonical;
            }
            if ($canonical !== null && $canonical !== '') {
                return strtolower($code);
            }
        }
        if (Js::truthy($this->opt('lowerCaseLng')) || (Js::truthy($this->opt('cleanCode')) && !$hasSubtags)) {
            return strtolower($code);
        }
        return $code;
    }
}
