<?php

declare(strict_types=1);

namespace I18next\Tests\Support;

use I18next\Details;
use I18next\I18next;
use I18next\Js;
use I18next\Undefined;

/**
 * Runs the scenarios of tests/js/compat.mjs with this library, so the results
 * can be compared with what i18next itself returned.
 */
final class CompatRunner
{
    public const JS_DIR = __DIR__ . '/../js';
    private const IGNORED_OPT_KEYS = ['interpolationkey', 'lng', 'lngs', 'ns', 'count', 'context', 'replace',
        'defaultValue', 'formatParams', 'interpolation', 'returnObjects', 'joinArrays', 'keyPrefix', 'nsSeparator',
        'keySeparator', 'ordinal'];

    /** The node binary, or null when node or tests/js/node_modules is missing. */
    public static function node(): ?string
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            $path = $dir . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'node.exe' : 'node');
            if (is_file($path) && is_executable($path) && is_dir(self::JS_DIR . '/node_modules/i18next')) {
                return $path;
            }
        }
        if (getenv('I18NEXT_REQUIRE_JS') === '1') {
            throw new \RuntimeException('node and tests/js/node_modules are needed: cd tests/js && npm install');
        }
        return null;
    }

    /** Runs a script in tests/js and decodes its JSON output. */
    public static function nodeJson(string $script, string ...$args): mixed
    {
        $cmd = escapeshellarg((string) self::node()) . ' ' . escapeshellarg(self::JS_DIR . '/' . $script);
        foreach ($args as $a) {
            $cmd .= ' ' . escapeshellarg($a);
        }
        $out = shell_exec($cmd);
        if (!is_string($out) || $out === '') {
            throw new \RuntimeException("$script failed");
        }
        return json_decode($out, true, 4096, JSON_THROW_ON_ERROR);
    }

    /** @param list<mixed> $log */
    public static function build(array $init, array &$log): I18next
    {
        $opts = $init;
        if (($opts['missingKeyHandler'] ?? null) === '$record') {
            $opts['missingKeyHandler'] = static function ($lngs, $ns, $key, $fallback, $update) use (&$log): void {
                $log[] = [$lngs, $ns, $key, $fallback, $update];
            };
        }
        if (($opts['parseMissingKeyHandler'] ?? null) === '$parse') {
            $opts['parseMissingKeyHandler'] = static fn ($key, $dv) => "PARSED:$key:" . ($dv === null ? 'undefined' : Js::toJsString($dv));
        }
        if (($opts['missingInterpolationHandler'] ?? null) === '$mih') {
            $opts['missingInterpolationHandler'] = static fn ($s, $m) => "MISSING({$m[1]})";
        }
        if (($opts['returnedObjectHandler'] ?? null) === '$roh') {
            $opts['returnedObjectHandler'] = static fn ($key, $value) => "OBJECT:$key:" . count($value);
        }
        if (is_array($opts['interpolation'] ?? null) && ($opts['interpolation']['escape'] ?? null) === '$upper') {
            $opts['interpolation']['escape'] = static fn ($s) => mb_strtoupper(Js::toJsString($s), 'UTF-8');
        }
        $inst = new I18next($opts);
        $inst->addPostProcessor('reverse', static fn ($v) => is_string($v) ? implode('', array_reverse(Js::chars($v))) : $v);
        $inst->addPostProcessor('bracket', static fn ($v) => '[' . Js::makeString($v) . ']');
        $inst->addFormatter('uppercase', static fn ($v) => mb_strtoupper(Js::toJsString($v), 'UTF-8'));
        $inst->addFormatter('wrap', static fn ($v, $l, $o) => Js::toJsString(array_key_exists('left', $o) ? $o['left'] : '(')
            . Js::toJsString($v) . Js::toJsString(array_key_exists('right', $o) ? $o['right'] : ')'));
        $inst->addFormatter('lng', static fn ($v, $l) => Js::toJsString($v) . '@' . Js::makeString($l));
        $inst->addFormatter('fixed', [self::class, 'fixed']);
        $inst->addFormatter('opt', [self::class, 'opt']);
        return $inst;
    }

    /** Number(v).toFixed(digits). @param array<string, mixed> $o */
    public static function fixed(mixed $v, mixed $lng, array $o): string
    {
        if (is_int($v) || is_float($v)) {
            $num = (float) $v;
        } elseif (is_string($v)) {
            $num = Js::toNumber($v);
            $num = $num === null ? NAN : (float) $num;
        } elseif (is_bool($v)) {
            $num = $v ? 1.0 : 0.0;
        } else {
            $num = NAN;
        }
        $digits = (int) ($o['digits'] ?? 2);
        if (is_nan($num)) {
            return 'NaN';
        }
        return sprintf("%.{$digits}f", $num);
    }

    /** @param array<string, mixed> $o */
    public static function opt(mixed $v, mixed $lng, array $o): string
    {
        $pairs = [];
        foreach ($o as $k => $x) {
            $k = (string) $k;
            if (in_array($k, self::IGNORED_OPT_KEYS, true) || is_array($x) || $x === null || $x instanceof \Closure) {
                continue;
            }
            $pairs[$k] = $x;
        }
        ksort($pairs, SORT_STRING);
        $parts = [];
        foreach ($pairs as $k => $x) {
            $parts[] = '[' . self::jsJson((string) $k) . ',' . self::jsJson($x) . ']';
        }
        return Js::toJsString($v) . '|[' . implode(',', $parts) . ']';
    }

    private static function jsJson(mixed $v): string
    {
        if ($v === null || $v instanceof Undefined) {
            return 'null';
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_float($v)) {
            return is_finite($v) ? Js::numberToString($v) : 'null';
        }
        return (string) json_encode(Js::toJsString($v), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param list<mixed> $log
     * @param list<mixed> $args
     */
    private static function call(I18next $inst, array &$log, string $method, array $args): mixed
    {
        switch ($method) {
            case 't':
                return $inst->t(...$args);
            case 'exists':
                return $inst->exists($args[0] ?? null, is_array($args[1] ?? null) ? $args[1] : []);
            case 'changeLanguage':
                $inst->changeLanguage($args[0] ?? null);
                return null;
            case 'fixedT':
                return ($inst->getFixedT(...$args[0]))(...array_slice($args, 1));
            case 'dir':
                return $inst->dir($args[0] ?? null);
            case 'state':
                return ['language' => $inst->language, 'languages' => $inst->languages, 'resolvedLanguage' => $inst->resolvedLanguage];
            case 'missing':
                $out = $log;
                $log = [];
                return $out;
            case 'getResource':
                return $inst->store->getResource(...$args);
            case 'addResourceBundle':
                $inst->addResourceBundle(...$args);
                return null;
            case 'addResource':
                $inst->addResource(...$args);
                return null;
            case 'store':
                return $inst->store->data;
        }
        throw new \InvalidArgumentException("unknown call $method");
    }

    /**
     * @param array<string, mixed> $case
     * @return list<mixed>
     */
    public static function runCase(array $case): array
    {
        $log = [];
        $inst = self::build($case['init'], $log);
        $results = [];
        foreach ($case['calls'] as $call) {
            $method = array_shift($call);
            try {
                $results[] = self::clean(self::call($inst, $log, $method, $call));
            } catch (\Throwable $e) {
                if (getenv('COMPAT_DEBUG')) {
                    fwrite(STDERR, $e . "\n");
                }
                $results[] = ['$error' => true];
            }
        }
        return $results;
    }

    public static function clean(mixed $value): mixed
    {
        if ($value instanceof Undefined) {
            return ['$undefined' => true];
        }
        if ($value instanceof Details) {
            return [
                'res' => self::clean($value->res),
                'usedKey' => $value->usedKey,
                'exactUsedKey' => $value->exactUsedKey,
                'usedLng' => $value->usedLng,
                'usedNS' => $value->usedNS,
                'usedParams' => self::clean($value->usedParams),
            ];
        }
        if (is_array($value)) {
            return array_map([self::class, 'clean'], $value);
        }
        if (is_float($value) && is_finite($value) && $value == floor($value) && abs($value) < 9007199254740992) {
            return (int) $value;
        }
        return $value;
    }

    /** Values compare like JSON: 2 == 2.0. Inside objects, undefined (from JS) and null match. */
    public static function same(mixed $a, mixed $b, bool $nested = false): bool
    {
        $isUndef = static fn ($x) => $x === null || $x === ['$undefined' => true];
        if ($nested && $isUndef($a) && $isUndef($b)) {
            return true;
        }
        if (is_array($a)) {
            if (!is_array($b) || count($a) !== count($b)) {
                return false;
            }
            $ka = array_map('strval', array_keys($a));
            $kb = array_map('strval', array_keys($b));
            sort($ka, SORT_STRING);
            sort($kb, SORT_STRING);
            if ($ka !== $kb) {
                return false;
            }
            foreach ($a as $k => $v) {
                if (!self::same($v, $b[$k], true)) {
                    return false;
                }
            }
            return true;
        }
        if (is_bool($a) || is_bool($b)) {
            return $a === $b;
        }
        if (is_int($a) || is_float($a)) {
            if (!(is_int($b) || is_float($b))) {
                return false;
            }
            return $a == $b || (is_float($a) && is_float($b) && is_nan($a) && is_nan($b));
        }
        return $a === $b;
    }

    /**
     * Compares every call of the cases; returns messages for the differences.
     *
     * @param list<array<string, mixed>> $cases
     * @return array{int, list<string>}
     */
    public static function compare(array $cases): array
    {
        $calls = 0;
        $bad = [];
        foreach ($cases as $case) {
            $mine = self::runCase($case);
            foreach ($case['results'] as $i => $want) {
                $calls++;
                if (!self::same($want, $mine[$i] ?? null)) {
                    $init = $case['init'];
                    unset($init['resources']);
                    $bad[] = ($case['name'] ?? 'random case') . ': ' . json_encode($case['calls'][$i], JSON_UNESCAPED_UNICODE)
                        . "\ninit: " . json_encode($init, JSON_UNESCAPED_UNICODE)
                        . "\ni18next: " . json_encode($want, JSON_UNESCAPED_UNICODE)
                        . "\nphp:     " . json_encode($mine[$i] ?? null, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
                }
            }
        }
        return [$calls, $bad];
    }
}
