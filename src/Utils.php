<?php

declare(strict_types=1);

namespace I18next;

/**
 * Ports of the helpers at the top of i18next's source (getPath, deepFind, ...).
 *
 * @internal
 */
final class Utils
{
    public const ENTITY_MAP = ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;', "'" => '&#39;'];
    private const LOOKS_LIKE_PATH_CHARS = [' ', ',', '?', '!', ';'];
    private const MAX_JOINED_SEGMENTS = 100;

    public static function cleanKey(mixed $key): mixed
    {
        return is_string($key) && str_contains($key, '###') ? str_replace('###', '.', $key) : $key;
    }

    /** @return list<mixed> */
    private static function splitPath(mixed $path): array
    {
        if (is_string($path)) {
            return explode('.', $path);
        }
        return is_array($path) ? array_values($path) : [$path];
    }

    /**
     * A reference to the object that holds the last part of the path, or null
     * when the path runs into a leaf. $key receives the last part.
     */
    private static function &lastOfPath(array &$obj, mixed $path, bool $create, ?string &$key): ?array
    {
        $none = null;
        $stack = self::splitPath($path);
        $n = count($stack);
        $cur = &$obj;
        for ($index = 0; $index < $n - 1; $index++) {
            if (!is_array($cur)) {
                return $none;
            }
            $k = Js::rstr(self::cleanKey($stack[$index]));
            if ($create && !Js::truthy(Js::get($cur, $k)) && Js::isDict($cur)) {
                $cur[$k] = [];
            }
            $value = Js::get($cur, $k);
            if ($value instanceof Undefined || !is_array($value) || ($k === 'length' && Js::isList($cur))) {
                $detached = $value instanceof Undefined ? [] : $value;
                unset($cur);
                $cur = $detached;
                if (!is_array($cur)) {
                    return $none;
                }
                continue;
            }
            if (Js::isList($cur)) {
                $cur = &$cur[(int) $k];
            } else {
                $cur = &$cur[$k];
            }
        }
        if (!is_array($cur) || $n === 0) {
            return $none;
        }
        $key = Js::rstr(self::cleanKey($stack[$n - 1]));
        return $cur;
    }

    /** @param list<string> $path */
    public static function setPath(array &$obj, array $path, mixed $newValue): void
    {
        $key = null;
        $target = &self::lastOfPath($obj, $path, true, $key);
        if (($target !== null && !(Js::isList($target) && $key === 'length')) || count($path) === 1) {
            if ($target !== null) {
                Js::set($target, $key, $newValue);
            }
            return;
        }
        unset($target);
        $lastKey = $path[count($path) - 1];
        $prefix = array_slice($path, 0, -1);
        $lastK = null;
        $lastObj = &self::lastOfPath($obj, $prefix, true, $lastK);
        while ($lastObj === null && $prefix !== []) {
            $lastKey = $prefix[count($prefix) - 1] . '.' . $lastKey;
            $prefix = array_slice($prefix, 0, -1);
            unset($lastObj);
            $lastObj = &self::lastOfPath($obj, $prefix, true, $lastK);
            if (is_array($lastObj) && !(Js::get($lastObj, "$lastK.$lastKey") instanceof Undefined)) {
                unset($lastObj);
                $lastObj = null;
            }
        }
        if ($lastObj !== null) {
            Js::set($lastObj, "$lastK.$lastKey", $newValue);
        }
    }

    public static function getPath(mixed $obj, mixed $path): mixed
    {
        $stack = self::splitPath($path);
        $n = count($stack);
        if ($n === 0) {
            return Undefined::value();
        }
        $cur = $obj;
        for ($index = 0; $index < $n - 1; $index++) {
            if (!is_array($cur)) {
                return Undefined::value();
            }
            $value = Js::get($cur, Js::rstr(self::cleanKey($stack[$index])));
            $cur = $value instanceof Undefined ? [] : $value;
        }
        if (!is_array($cur)) {
            return Undefined::value();
        }
        return Js::get($cur, Js::rstr(self::cleanKey($stack[$n - 1])));
    }

    public static function getPathWithDefaults(mixed $data, mixed $defaultData, mixed $key): mixed
    {
        $value = self::getPath($data, $key);
        if (!($value instanceof Undefined)) {
            return $value;
        }
        return self::getPath($defaultData, $key);
    }

    public static function isLeaf(mixed $value): bool
    {
        return !is_array($value);
    }

    public static function deepExtend(array &$target, mixed $source, bool $overwrite): void
    {
        foreach (Js::keys($source) as $prop) {
            if ($prop === '__proto__' || $prop === 'constructor') {
                continue;
            }
            $sourceValue = Js::get($source, $prop);
            if (Js::own($target, $prop)) {
                $targetValue = Js::get($target, $prop);
                if (self::isLeaf($targetValue) || self::isLeaf($sourceValue)) {
                    if ($overwrite) {
                        Js::set($target, $prop, $sourceValue);
                    }
                } elseif (Js::isList($target)) {
                    self::deepExtend($target[(int) $prop], $sourceValue, $overwrite);
                } else {
                    self::deepExtend($target[$prop], $sourceValue, $overwrite);
                }
            } else {
                Js::set($target, $prop, $sourceValue);
            }
        }
    }

    public static function regexEscape(string $text): string
    {
        return (string) preg_replace('/[\-\[\]\/{}()*+?.\\\\^$|]/', '\\\\$0', $text);
    }

    public static function escape(mixed $data): mixed
    {
        return is_string($data) ? strtr($data, self::ENTITY_MAP) : $data;
    }

    public static function looksLikeObjectPath(string $key, mixed $nsSeparator, mixed $keySeparator): bool
    {
        $nsSep = is_string($nsSeparator) ? $nsSeparator : '';
        $keySep = is_string($keySeparator) ? $keySeparator : '';
        $possible = [];
        foreach (self::LOOKS_LIKE_PATH_CHARS as $c) {
            if (!str_contains($nsSep, $c) && !str_contains($keySep, $c)) {
                $possible[] = $c;
            }
        }
        if ($possible === []) {
            return true;
        }
        $regexp = '/' . implode('|', array_map(static fn ($c) => preg_quote($c, '/'), $possible)) . '/u';
        $matched = preg_match($regexp, $key) !== 1;
        if (!$matched) {
            $ki = $keySep === '' ? 0 : strpos($key, $keySep);
            if ($ki !== false && $ki > 0 && preg_match($regexp, substr($key, 0, $ki)) !== 1) {
                $matched = true;
            }
        }
        return $matched;
    }

    public static function deepFind(mixed $obj, string $path, mixed $keySeparator = '.'): mixed
    {
        if (!Js::truthy($obj)) {
            return Undefined::value();
        }
        $direct = Js::get($obj, $path);
        if (Js::truthy($direct)) {
            return $direct;
        }
        if (!(is_string($keySeparator) && $keySeparator !== '')) {
            return Js::get($obj, $path);
        }
        $tokens = explode($keySeparator, $path);
        $count = count($tokens);
        if ($count > self::MAX_JOINED_SEGMENTS) {
            return Js::get($obj, $path);
        }
        $current = $obj;
        $i = 0;
        while ($i < $count) {
            if (!is_array($current)) {
                return Undefined::value();
            }
            $next = Undefined::value();
            $nextPath = '';
            $j = $i;
            while ($j < $count) {
                if ($j !== $i) {
                    $nextPath .= $keySeparator;
                }
                $nextPath .= $tokens[$j];
                $next = Js::get($current, $nextPath);
                if (!($next instanceof Undefined)) {
                    if ((is_string($next) || Js::isNumber($next) || is_bool($next)) && $j < $count - 1) {
                        $j++;
                        continue;
                    }
                    $i += $j - $i + 1;
                    break;
                }
                $j++;
            }
            $current = $next;
            if ($j >= $count && $next instanceof Undefined) {
                break;
            }
        }
        return $current;
    }

    public static function cleanedCode(mixed $code): mixed
    {
        return is_string($code) ? str_replace('_', '-', $code) : $code;
    }

    private static function isSpace(string $c): bool
    {
        return $c === ' ' || $c === "\t" || $c === "\n" || $c === "\r";
    }

    public static function hasUnclosedParen(string $text): bool
    {
        $depth = 0;
        $quoted = false;
        $prev = '';
        $n = strlen($text);
        for ($i = 0; $i < $n; $i++) {
            $c = $text[$i];
            if ($quoted) {
                if ($c === "'") {
                    $j = $i + 1;
                    while ($j < $n && self::isSpace($text[$j])) {
                        $j++;
                    }
                    if ($j < $n && ($text[$j] === ')' || $text[$j] === ';')) {
                        $quoted = false;
                        $prev = $c;
                    }
                }
            } elseif ($c === "'" && ($prev === '(' || $prev === ':' || $prev === ';')) {
                $quoted = true;
            } else {
                if ($c === '(') {
                    $depth++;
                } elseif ($c === ')' && $depth > 0) {
                    $depth--;
                }
                if (!self::isSpace($c)) {
                    $prev = $c;
                }
            }
        }
        return $depth > 0;
    }

    /** @return list<string> */
    public static function splitFormats(string $text, string $separator): array
    {
        $raw = explode($separator, $text);
        $formats = [];
        $n = count($raw);
        for ($i = 0; $i < $n; $i++) {
            $f = $raw[$i];
            while (self::hasUnclosedParen($f) && $i + 1 < $n) {
                $i++;
                $f = $f . $separator . $raw[$i];
            }
            $formats[] = $f;
        }
        return $formats;
    }

    public static function isSafeLanguageCode(mixed $code): bool
    {
        return is_string($code) && preg_match('/\A[A-Za-z0-9_@.-]{1,128}\z/', $code) === 1
            && !str_contains($code, '..') && !in_array($code, ['__proto__', 'constructor', 'prototype'], true);
    }
}
