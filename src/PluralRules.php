<?php

declare(strict_types=1);

namespace I18next;

/**
 * CLDR plural rules, picked the way Intl.PluralRules picks them in Node.
 *
 *     PluralRules::select('ru', 3);              // "few"
 *     PluralRules::select('en', 2, 'ordinal');   // "two"
 *     PluralRules::categories('ar');             // ["zero", "one", "two", "few", "many", "other"]
 *
 * Throws InvalidLocaleException for a tag Intl.PluralRules would reject.
 */
final class PluralRules
{
    public const ORDER = ['zero', 'one', 'two', 'few', 'many', 'other'];

    /** @var array<string, PluralRules> */
    private static array $cache = [];

    public readonly string $type;
    public readonly string $locale;
    public readonly string $ruleKey;
    /** @var list<array{string, list<list<array{string, ?int, bool, list<array{int, int}>}>>}> */
    private array $rules = [];
    /** @var list<string> */
    private array $categories;

    public function __construct(string $locale, string $type = 'cardinal')
    {
        $this->type = $type === 'ordinal' ? 'ordinal' : 'cardinal';
        $this->locale = Locale::canonicalize($locale);
        $table = Locale::data()[$this->type];
        $this->ruleKey = $this->findRules($table);
        $rules = $table['rules'][$this->ruleKey];
        foreach ($rules as $cat => $expr) {
            if ((string) $cat !== 'other') {
                $this->rules[] = [(string) $cat, self::parse((string) $expr)];
            }
        }
        $this->categories = array_values(array_filter(self::ORDER, static fn ($c) => array_key_exists($c, $rules)));
    }

    public static function forLocale(string $locale, string $type = 'cardinal'): self
    {
        $key = $locale . "\0" . ($type === 'ordinal' ? 'ordinal' : 'cardinal');
        if (!isset(self::$cache[$key])) {
            if (count(self::$cache) >= 1000) {
                self::$cache = [];
            }
            self::$cache[$key] = new self($locale, $type);
        }
        return self::$cache[$key];
    }

    public static function select(string $locale, mixed $number, string $type = 'cardinal'): string
    {
        return self::forLocale($locale, $type)->selectCategory($number);
    }

    /** @return list<string> */
    public static function categories(string $locale, string $type = 'cardinal'): array
    {
        return self::forLocale($locale, $type)->categoryList();
    }

    /** Categories in i18next's suffix order (zero, one, two, few, many, other). @return list<string> */
    public function categoryList(): array
    {
        return $this->categories;
    }

    public function selectCategory(mixed $number): string
    {
        $operands = self::operands($number);
        if ($operands === null) {
            return 'other';
        }
        foreach ($this->rules as [$category, $ors]) {
            foreach ($ors as $ands) {
                $all = true;
                foreach ($ands as $rel) {
                    if (!self::relation($rel, $operands)) {
                        $all = false;
                        break;
                    }
                }
                if ($all) {
                    return $category;
                }
            }
        }
        return 'other';
    }

    /**
     * The CLDR operands of a number as Intl.PluralRules sees it (at most 3
     * fraction digits): n as [whole digits, thousandths], and i, v, w, f, t, e.
     *
     * @return array{whole: string, milli: int, i: int, v: int, w: int, f: int, t: int, e: int}|null
     */
    private static function operands(mixed $number): ?array
    {
        if (is_int($number) && abs($number) > 9007199254740992) {
            $number = (float) $number;
        }
        if (is_int($number)) {
            $intPart = (string) abs($number);
            $frac = '';
        } elseif (is_float($number)) {
            if (!is_finite($number)) {
                return null;
            }
            if ($number == 0.0) {
                return ['whole' => '0', 'milli' => 0, 'i' => 0, 'v' => 0, 'w' => 0, 'f' => 0, 't' => 0, 'e' => 0];
            }
            [$digits, $point] = Js::shortestDigits(abs($number));
            $k = strlen($digits);
            if ($point >= $k) {
                $intPart = $digits . str_repeat('0', $point - $k);
                $frac = '';
            } elseif ($point > 0) {
                $intPart = substr($digits, 0, $point);
                $frac = substr($digits, $point);
            } else {
                $intPart = '0';
                $frac = str_repeat('0', -$point) . $digits;
            }
        } else {
            return null;
        }
        // Round half up to thousandths.
        $padded = str_pad($frac, 4, '0');
        $milli = (int) substr($padded, 0, 3);
        if ((int) $padded[3] >= 5) {
            $milli++;
            if ($milli === 1000) {
                $milli = 0;
                $intPart = self::increment($intPart);
            }
        }
        $whole = ltrim($intPart, '0');
        if ($whole === '') {
            $whole = '0';
        }
        $fracText = $milli === 0 ? '' : rtrim(sprintf('%03d', $milli), '0');
        $i = (int) (strlen($whole) > 18 ? substr($whole, -18) : $whole); // ICU keeps the lowest 18 digits for i
        $f = $fracText === '' ? 0 : (int) $fracText;
        $v = strlen($fracText);
        return ['whole' => $whole, 'milli' => $milli, 'i' => $i, 'v' => $v, 'w' => $v, 'f' => $f, 't' => $f, 'e' => 0];
    }

    private static function increment(string $digits): string
    {
        $i = strlen($digits) - 1;
        while ($i >= 0) {
            if ($digits[$i] !== '9') {
                $digits[$i] = (string) ((int) $digits[$i] + 1);
                return $digits;
            }
            $digits[$i] = '0';
            $i--;
        }
        return '1' . $digits;
    }

    private static function modDigits(string $digits, int $mod): int
    {
        $r = 0;
        $n = strlen($digits);
        for ($i = 0; $i < $n; $i++) {
            $r = ($r * 10 + (int) $digits[$i]) % $mod;
        }
        return $r;
    }

    /**
     * @param array{string, ?int, bool, list<array{int, int}>} $rel
     * @param array{whole: string, milli: int, i: int, v: int, w: int, f: int, t: int, e: int} $o
     */
    private static function relation(array $rel, array $o): bool
    {
        [$operand, $mod, $negate, $ranges] = $rel;
        if ($operand === 'n') {
            if ($o['milli'] !== 0) {
                $hit = false;
            } else {
                if ($mod) {
                    $value = self::modDigits($o['whole'], $mod);
                } elseif (strlen($o['whole']) > 18) {
                    $value = null;
                } else {
                    $value = (int) $o['whole'];
                }
                $hit = false;
                if ($value !== null) {
                    foreach ($ranges as [$lo, $hi]) {
                        if ($lo <= $value && $value <= $hi) {
                            $hit = true;
                            break;
                        }
                    }
                }
            }
        } else {
            $value = $o[$operand];
            if ($mod) {
                $value %= $mod;
            }
            $hit = false;
            foreach ($ranges as [$lo, $hi]) {
                if ($lo <= $value && $value <= $hi) {
                    $hit = true;
                    break;
                }
            }
        }
        return $negate ? !$hit : $hit;
    }

    /** @return list<list<array{string, ?int, bool, list<array{int, int}>}>> */
    private static function parse(string $expr): array
    {
        $ors = [];
        foreach (preg_split('/\s+or\s+/', $expr) ?: [] as $andPart) {
            $ands = [];
            foreach (preg_split('/\s+and\s+/', $andPart) ?: [] as $rel) {
                if (preg_match('/\A([niftvwce])\s*(?:%\s*([0-9]+))?\s*(!=|=)\s*(.+)\z/', trim($rel), $m) !== 1) {
                    throw new \InvalidArgumentException("unsupported plural rule: $rel");
                }
                $ranges = [];
                foreach (explode(',', $m[4]) as $item) {
                    $bounds = explode('..', trim($item), 2);
                    $ranges[] = [(int) $bounds[0], (int) ($bounds[1] ?? $bounds[0])];
                }
                $operand = $m[1] === 'c' ? 'e' : $m[1];
                $ands[] = [$operand, $m[2] !== '' ? (int) $m[2] : null, $m[3] === '!=', $ranges];
            }
            $ors[] = $ands;
        }
        return $ors;
    }

    /** @param array<string, mixed> $table */
    private function findRules(array $table): string
    {
        $base = preg_split('/-[a-wyz0-9]-|-x-/i', $this->locale)[0];
        if (array_key_exists($base, $table['overrides'])) {
            return (string) $table['overrides'][$base];
        }
        $parts = explode('-', $base);
        for ($n = count($parts); $n > 0; $n--) {
            $candidate = implode('-', array_slice($parts, 0, $n));
            if (array_key_exists($candidate, $table['overrides'])) {
                return (string) $table['overrides'][$candidate];
            }
            if ($candidate !== 'und' && array_key_exists($candidate, $table['rules'])) {
                return $candidate;
            }
        }
        return 'en';
    }
}
