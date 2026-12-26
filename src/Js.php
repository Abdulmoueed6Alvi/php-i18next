<?php

declare(strict_types=1);

namespace I18next;

/**
 * Small helpers that copy JavaScript's rules where i18next depends on them.
 *
 * A JavaScript object is a PHP array that is not a list (or []); a JavaScript
 * array is a non-empty PHP list.
 *
 * @internal
 */
final class Js
{
    private const INDEX = '/\A(?:0|[1-9][0-9]*)\z/';
    public const SPACE = "\t\n\v\f\r \u{00a0}\u{1680}\u{2000}\u{2001}\u{2002}\u{2003}\u{2004}\u{2005}\u{2006}\u{2007}"
        . "\u{2008}\u{2009}\u{200a}\u{2028}\u{2029}\u{202f}\u{205f}\u{3000}\u{feff}";

    public static function undef(): Undefined
    {
        return Undefined::value();
    }

    public static function isUndefined(mixed $v): bool
    {
        return $v instanceof Undefined;
    }

    public static function isNullish(mixed $v): bool
    {
        return $v === null || $v instanceof Undefined;
    }

    /** typeof v === "object" && v !== null (arrays and objects). */
    public static function isObject(mixed $v): bool
    {
        return is_array($v);
    }

    /** A JavaScript array: a non-empty list. */
    public static function isList(mixed $v): bool
    {
        return is_array($v) && $v !== [] && array_is_list($v);
    }

    /** A JavaScript plain object: an array that is not a list, or []. */
    public static function isDict(mixed $v): bool
    {
        return is_array($v) && ($v === [] || !array_is_list($v));
    }

    public static function isNumber(mixed $v): bool
    {
        return is_int($v) || is_float($v);
    }

    public static function isCallable(mixed $v): bool
    {
        return $v instanceof \Closure || (is_object($v) && is_callable($v));
    }

    public static function truthy(mixed $v): bool
    {
        if ($v === null || $v === false || $v instanceof Undefined) {
            return false;
        }
        if (is_string($v)) {
            return $v !== '';
        }
        if (is_float($v)) {
            return !($v == 0.0 || is_nan($v));
        }
        if (is_int($v)) {
            return $v !== 0;
        }
        return true;
    }

    /** a === b for the plain data i18next works with (arrays compare by value). */
    public static function strictEqual(mixed $a, mixed $b): bool
    {
        if (is_bool($a) || is_bool($b)) {
            return $a === $b;
        }
        if (self::isNumber($a) && self::isNumber($b)) {
            return $a == $b;
        }
        if ($a instanceof Undefined || $b instanceof Undefined) {
            return $a === $b;
        }
        if (gettype($a) !== gettype($b)) {
            return false;
        }
        return $a == $b;
    }

    /** obj[key] for an object or array; Undefined when absent. */
    public static function get(mixed $obj, mixed $key): mixed
    {
        $key = is_string($key) ? $key : self::rstr($key);
        if (!is_array($obj)) {
            return Undefined::value();
        }
        if ($obj !== [] && array_is_list($obj)) {
            if ($key === 'length') {
                return count($obj);
            }
            if (preg_match(self::INDEX, $key) === 1 && (int) $key < count($obj)) {
                return $obj[(int) $key];
            }
            return Undefined::value();
        }
        return array_key_exists($key, $obj) ? $obj[$key] : Undefined::value();
    }

    public static function own(mixed $obj, mixed $key): bool
    {
        return !(self::get($obj, $key) instanceof Undefined);
    }

    /** obj[key] = value. */
    public static function set(array &$obj, mixed $key, mixed $value): mixed
    {
        $key = self::rstr($key);
        if ($obj !== [] && array_is_list($obj)) {
            if (preg_match(self::INDEX, $key) === 1) {
                $i = (int) $key;
                while (count($obj) < $i) {
                    $obj[] = Undefined::value();
                }
                $obj[$i] = $value;
            }
            return $value;
        }
        $obj[$key] = $value;
        return $value;
    }

    /** @return list<string> */
    public static function keys(mixed $obj): array
    {
        if (!is_array($obj)) {
            return [];
        }
        return array_map('strval', array_keys($obj));
    }

    /** String(value), with null and undefined as "" (i18next's makeString). */
    public static function makeString(mixed $v): string
    {
        return self::isNullish($v) ? '' : self::toJsString($v);
    }

    public static function toJsString(mixed $v): string
    {
        if (is_string($v)) {
            return $v;
        }
        if ($v === null) {
            return 'null';
        }
        if ($v instanceof Undefined) {
            return 'undefined';
        }
        if ($v === true) {
            return 'true';
        }
        if ($v === false) {
            return 'false';
        }
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_float($v)) {
            return self::numberToString($v);
        }
        if (is_array($v)) {
            if ($v !== [] && !array_is_list($v)) {
                return '[object Object]';
            }
            return implode(',', array_map(static fn ($x) => self::isNullish($x) ? '' : self::toJsString($x), $v));
        }
        if ($v instanceof Details) {
            return '[object Object]';
        }
        if ($v instanceof \Stringable) {
            return (string) $v;
        }
        return '[object Object]';
    }

    /**
     * Shortest round-trip digits of a positive float and the decimal point
     * position (value = 0.digits * 10**point).
     *
     * @return array{string, int}
     */
    public static function shortestDigits(float $num): array
    {
        $repr = '';
        for ($p = 1; $p <= 17; $p++) {
            $repr = sprintf('%.' . ($p - 1) . 'e', $num);
            if ((float) $repr === $num) {
                break;
            }
        }
        [$mantissa, $exp] = explode('e', $repr);
        $digits = rtrim(str_replace('.', '', $mantissa), '0');
        if ($digits === '') {
            return ['0', 1];
        }
        return [$digits, (int) $exp + 1];
    }

    /** Number.prototype.toString() for a float. */
    public static function numberToString(float $num): string
    {
        if (is_nan($num)) {
            return 'NaN';
        }
        if (is_infinite($num)) {
            return $num > 0 ? 'Infinity' : '-Infinity';
        }
        if ($num == 0.0) {
            return '0';
        }
        [$digits, $point] = self::shortestDigits(abs($num));
        $k = strlen($digits);
        if ($k <= $point && $point <= 21) {
            $body = $digits . str_repeat('0', $point - $k);
        } elseif ($point > 0 && $point <= 21) {
            $body = substr($digits, 0, $point) . '.' . substr($digits, $point);
        } elseif ($point > -6 && $point <= 0) {
            $body = '0.' . str_repeat('0', -$point) . $digits;
        } else {
            $e = $point - 1;
            $mantissa = $k === 1 ? $digits : $digits[0] . '.' . substr($digits, 1);
            $body = $mantissa . 'e' . ($e < 0 ? '-' : '+') . abs($e);
        }
        return $num < 0 ? '-' . $body : $body;
    }

    /** JSON text for cache keys. */
    public static function toJson(mixed $v): string
    {
        $text = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return $text === false ? serialize($v) : $text;
    }

    public static function trimSpace(string $s, bool $left = true, bool $right = true): string
    {
        $class = '[' . preg_quote(self::SPACE, '/') . ']+';
        if ($left) {
            $s = (string) preg_replace('/\A' . $class . '/u', '', $s);
        }
        if ($right) {
            $s = (string) preg_replace('/' . $class . '\z/u', '', $s);
        }
        return $s;
    }

    /** Number(string); null when the result would be NaN. */
    public static function toNumber(string $text): int|float|null
    {
        $s = self::trimSpace($text);
        if ($s === '') {
            return 0;
        }
        if (preg_match('/\A[+-]?Infinity\z/', $s) === 1) {
            return $s[0] === '-' ? -INF : INF;
        }
        if (preg_match('/\A0[xX]([0-9a-fA-F]+)\z/', $s, $m) === 1) {
            return hexdec($m[1]);
        }
        if (preg_match('/\A0[oO]([0-7]+)\z/', $s, $m) === 1) {
            return octdec($m[1]);
        }
        if (preg_match('/\A0[bB]([01]+)\z/', $s, $m) === 1) {
            return bindec($m[1]);
        }
        if (preg_match('/\A[+-]?(?:[0-9]+\.?[0-9]*|\.[0-9]+)(?:[eE][+-]?[0-9]+)?\z/', $s) === 1) {
            return (float) $s;
        }
        return null;
    }

    /** parseFloat(string); null for NaN. */
    public static function parseFloat(string $text): ?float
    {
        $s = self::trimSpace($text, true, false);
        if (preg_match('/\A[+-]?Infinity/', $s) === 1) {
            return $s[0] === '-' ? -INF : INF;
        }
        if (preg_match('/\A[+-]?(?:[0-9]+\.?[0-9]*|\.[0-9]+)(?:[eE][+-]?[0-9]+)?/', $s, $m) === 1
            || preg_match('/\A[+-]?(?:[0-9]+\.?[0-9]*|\.[0-9]+)/', $s, $m) === 1) {
            return (float) $m[0];
        }
        return null;
    }

    /** A float that is a whole number becomes an int (2 rather than 2.0). */
    public static function tidyNumber(mixed $num): mixed
    {
        if (is_float($num) && is_finite($num) && $num == floor($num) && abs($num) < 9007199254740992) {
            return (int) $num;
        }
        return $num;
    }

    /** Only null, false and undefined are false. */
    public static function present(mixed $v): bool
    {
        return $v !== null && $v !== false && !($v instanceof Undefined);
    }

    /** Text for building keys: null and undefined give "", booleans "true"/"false". */
    public static function rstr(mixed $v): string
    {
        if ($v === null || $v instanceof Undefined) {
            return '';
        }
        return self::toJsString($v);
    }

    /** @return list<mixed> */
    public static function toList(mixed $v): array
    {
        if ($v === null || $v instanceof Undefined) {
            return [];
        }
        if (is_array($v) && array_is_list($v)) {
            return $v;
        }
        return [$v];
    }

    /** Python truthiness (empty strings, arrays and zero are false), where the Python port relied on it. */
    public static function pyTruthy(mixed $v): bool
    {
        if ($v === [] || $v === '' || $v === 0 || $v === 0.0) {
            return false;
        }
        return self::truthy($v) || (is_float($v) && is_nan($v));
    }

    /**
     * Iterating a value as the Python port did: a string gives its characters.
     *
     * @return list<mixed>
     */
    public static function seq(mixed $v): array
    {
        if (is_string($v)) {
            return self::chars($v);
        }
        if (is_array($v)) {
            return array_values($v);
        }
        return [];
    }

    /** The UTF-8 characters of a string (code points). @return list<string> */
    public static function chars(string $s): array
    {
        return preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
