<?php

declare(strict_types=1);

namespace I18next;

/**
 * Replaces {{variables}} and resolves $t(nested) keys, as i18next's
 * Interpolator does.
 *
 * @internal
 */
final class Interpolator
{
    private const ANY = '[^\n\r\x{2028}\x{2029}]';

    public Logger $logger;
    /** @var callable|null fn($value, $format, $lng, $options) */
    public $formatFn = null;
    /** @var callable */
    public $escapeFn;
    public mixed $escapeValue;
    public mixed $useRawValueToEscape;
    public string $prefixRe;
    public string $suffixRe;
    public string $formatSeparator;
    private string $unescapePrefixRe;
    private string $unescapeSuffixRe;
    public string $prefixText;
    public string $nestingPrefixText;
    private string $nestingPrefixRe;
    private string $nestingSuffixRe;
    public string $nestingOptionsSeparator;
    public mixed $maxReplaces;
    public mixed $alwaysFormat;
    public string $regexp;
    public string $regexpUnescape;
    public string $nestingRegexp;

    /** @param array<string, mixed> $options */
    public function __construct(public array $options, Logger $logger)
    {
        $this->logger = $logger->create('interpolator');
        $this->init($this->options);
    }

    /** @param array<string, mixed> $options */
    public function init(array $options): void
    {
        if (!Js::present($options['interpolation'] ?? null)) {
            $options['interpolation'] = ['escapeValue' => true];
        }
        $this->options = $options;
        $io = $options['interpolation'];
        $get = static function (string $k) use ($io): mixed {
            $v = Js::get($io, $k);
            return $v instanceof Undefined ? null : $v;
        };
        $escape = $get('escape');
        $this->escapeFn = is_callable($escape) && !is_string($escape) ? $escape : [Utils::class, 'escape'];
        $this->escapeValue = $get('escapeValue') ?? true;
        $this->useRawValueToEscape = $get('useRawValueToEscape') ?? false;
        $prefix = $get('prefix');
        $suffix = $get('suffix');
        $unescapeSuffix = $get('unescapeSuffix');
        $unescapePrefix = $get('unescapePrefix');
        $this->prefixRe = Js::truthy($prefix) ? Utils::regexEscape(Js::rstr($prefix)) : '\{\{';
        $this->suffixRe = Js::truthy($suffix) ? Utils::regexEscape(Js::rstr($suffix)) : '\}\}';
        $this->formatSeparator = Js::truthy($get('formatSeparator')) ? Js::rstr($get('formatSeparator')) : ',';
        if (Js::truthy($unescapeSuffix)) {
            $this->unescapePrefixRe = '';
        } elseif (Js::truthy($unescapePrefix)) {
            $this->unescapePrefixRe = Utils::regexEscape(Js::rstr($unescapePrefix));
        } else {
            $this->unescapePrefixRe = '-';
        }
        if ($this->unescapePrefixRe !== '') {
            $this->unescapeSuffixRe = '';
        } elseif (Js::truthy($unescapeSuffix)) {
            $this->unescapeSuffixRe = Utils::regexEscape(Js::rstr($unescapeSuffix));
        } else {
            $this->unescapeSuffixRe = '';
        }
        $this->prefixText = Js::truthy($prefix) ? Js::rstr($prefix) : '{{';
        $nestingPrefix = $get('nestingPrefix');
        $nestingSuffix = $get('nestingSuffix');
        $this->nestingPrefixText = Js::truthy($nestingPrefix) ? Js::rstr($nestingPrefix) : '$t(';
        $this->nestingPrefixRe = Utils::regexEscape($this->nestingPrefixText);
        $this->nestingSuffixRe = Utils::regexEscape(Js::truthy($nestingSuffix) ? Js::rstr($nestingSuffix) : ')');
        $sep = $get('nestingOptionsSeparator');
        $this->nestingOptionsSeparator = Js::truthy($sep) ? Js::rstr($sep) : ',';
        $maxReplaces = $get('maxReplaces');
        $this->maxReplaces = Js::truthy($maxReplaces) ? $maxReplaces : 1000;
        $this->alwaysFormat = $get('alwaysFormat') ?? false;
        $any = self::ANY;
        $this->regexp = "/{$this->prefixRe}({$any}+?){$this->suffixRe}/u";
        $this->regexpUnescape = "/{$this->prefixRe}{$this->unescapePrefixRe}({$any}+?){$this->unescapeSuffixRe}{$this->suffixRe}/u";
        $this->nestingRegexp = "/{$this->nestingPrefixRe}((?:[^()\"']|\"[^\"]*\"|'[^']*'|\\((?:[^()\"']|\"[^\"]*\"|'[^']*')*\\))*?){$this->nestingSuffixRe}/u";
    }

    public function reset(): void
    {
        $this->init($this->options);
    }

    /**
     * A copy with per-call interpolation options.
     *
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): self
    {
        $clone = clone $this;
        $clone->init($options);
        return $clone;
    }

    public function interpolate(mixed $text, mixed $data, mixed $lng, mixed $options, ?callable $escape = null): mixed
    {
        $original = $text;
        $defaultData = Js::get($this->options['interpolation'] ?? [], 'defaultVariables');
        if (!Js::truthy($defaultData)) {
            $defaultData = [];
        }
        $keySeparator = $this->options['keySeparator'] ?? null;
        $ignoreJson = array_key_exists('ignoreJSONStructure', $this->options) ? $this->options['ignoreJSONStructure'] : true;

        $handleFormat = function (string $key) use ($data, $defaultData, $keySeparator, $ignoreJson, $lng, $options): mixed {
            if (!str_contains($key, $this->formatSeparator)) {
                $path = self::deepFindWithDefaults($data, $defaultData, $key, $keySeparator, $ignoreJson);
                if (Js::truthy($this->alwaysFormat)) {
                    return $this->callFormat($path, null, $lng, self::mergeOptions($options, $data, $key));
                }
                return $path;
            }
            $p = explode($this->formatSeparator, $key);
            $k = trim(array_shift($p));
            $f = trim(implode($this->formatSeparator, $p));
            $value = self::deepFindWithDefaults($data, $defaultData, $k, $keySeparator, $ignoreJson);
            return $this->callFormat($value, $f, $lng, self::mergeOptions($options, $data, $k));
        };

        $missingHandler = Js::get(is_array($options) ? $options : [], 'missingInterpolationHandler');
        if (!Js::isCallable($missingHandler)) {
            $missingHandler = $this->options['missingInterpolationHandler'] ?? null;
        }
        $skipOnVariables = $this->optionSkipOnVariables($options);
        if (is_string($text) && !str_contains($text, $this->prefixText)) {
            return $text;
        }

        if ($escape === null) {
            $escape = fn (mixed $val): mixed => Js::truthy($this->escapeValue) ? ($this->escapeFn)($val) : $val;
            if (is_string($text) && str_contains($text, $this->nestingPrefixText)) {
                $optionsRegexp = '/' . Utils::regexEscape($this->nestingOptionsSeparator) . '[ ]*\{/u';
                $out = '';
                $lastEnd = 0;
                $pos = 0;
                while ($pos <= strlen($text) && preg_match($this->nestingRegexp, $text, $nesting, PREG_OFFSET_CAPTURE, $pos) === 1) {
                    $mStart = $nesting[0][1];
                    $mEnd = $mStart + strlen($nesting[0][0]);
                    $pos = $mEnd === $mStart ? $mEnd + 1 : $mEnd;
                    $inner = $mStart + strlen($this->nestingPrefixText);
                    $group = $nesting[1][0];
                    $start = -1;
                    if (preg_match($optionsRegexp, $group, $opts, PREG_OFFSET_CAPTURE) === 1) {
                        $start = $inner + $opts[0][1] + strlen($opts[0][0]) - 1;
                    }
                    $rb = strrpos($group, '}');
                    $endAt = $inner + ($rb === false ? -1 : $rb) + 1;
                    if (!($start !== -1 && $endAt > $start && !str_starts_with(substr($text, $start), $this->prefixText))) {
                        continue;
                    }
                    $out .= Js::makeString($this->interpolate(substr($text, $lastEnd, $start - $lastEnd), $data, $lng, $options, $escape));
                    $out .= substr($text, $start, $endAt - $start);
                    $lastEnd = $endAt;
                }
                if ($lastEnd > 0) {
                    return $out . Js::makeString($this->interpolate(substr($text, $lastEnd), $data, $lng, $options, $escape));
                }
            }
        }
        if (!is_string($text)) {
            return $text;
        }

        $todos = [[$this->regexpUnescape, static fn (mixed $v): mixed => $v, true], [$this->regexp, $escape, false]];
        $unescapedValues = [];
        $shift = 0;
        foreach ($todos as [$regex, $safeValueFn, $isUnescape]) {
            $replaces = 0;
            $lastIndex = 0;
            while (true) {
                if ($lastIndex > strlen($text) || preg_match($regex, $text, $match, PREG_OFFSET_CAPTURE, $lastIndex) !== 1) {
                    break;
                }
                $matchIndex = $match[0][1];
                $whole = $match[0][0];
                $matchEnd = $matchIndex + strlen($whole);
                $at = $matchIndex - $shift;
                $written = null;
                foreach ($unescapedValues as [$s, $e]) {
                    if ($s <= $at && $at < $e) {
                        $written = [$s, $e];
                        break;
                    }
                }
                if ($written !== null) {
                    $lastIndex = $written[1] + $shift;
                    continue;
                }
                $matchedVar = trim($match[1][0]);
                $value = $handleFormat($matchedVar);
                $lastIndex = $matchEnd;
                if ($value instanceof Undefined) {
                    if (Js::isCallable($missingHandler)) {
                        $temp = $missingHandler($text, [$whole, $match[1][0]], $options);
                        $value = is_string($temp) ? $temp : '';
                    } elseif (is_array($options) && Js::own($options, trim(explode($this->formatSeparator, $matchedVar)[0]))) {
                        $value = '';
                    } elseif (Js::truthy($skipOnVariables)) {
                        $this->logger->once(
                            Js::rstr($original) . "\0" . $whole,
                            'warn',
                            "missed to pass in variable $matchedVar for interpolating " . Js::rstr($original)
                        );
                        continue;
                    } else {
                        $this->logger->warn("missed to pass in variable $matchedVar for interpolating $text");
                        $value = '';
                    }
                } elseif (!is_string($value) && !Js::truthy($this->useRawValueToEscape)) {
                    $value = Js::makeString($value);
                }
                $safeValue = Js::makeString($safeValueFn($value));
                $text = substr($text, 0, $matchIndex) . $safeValue . substr($text, $matchEnd);
                if (Js::truthy($skipOnVariables)) {
                    if ($isUnescape) {
                        $unescapedValues[] = [$matchIndex, $matchIndex + strlen($safeValue)];
                    } else {
                        $shift += strlen($safeValue) - strlen($whole);
                    }
                    $lastIndex = $matchEnd + strlen($safeValue) - strlen($whole);
                } else {
                    $lastIndex = 0;
                }
                $replaces++;
                if ($replaces >= $this->maxReplaces) {
                    break;
                }
            }
        }
        return $text;
    }

    /**
     * Resolves $t(key) in $text; $fc($key, $options) returns the nested translation.
     * Like i18next, a replace object in $options is changed in place.
     *
     * @param array<string, mixed> $options
     */
    public function nest(mixed $text, callable $fc, array &$options): mixed
    {
        if (!is_string($text) || !str_contains($text, $this->nestingPrefixText)) {
            return $text;
        }
        $out = '';
        $lastEnd = 0;
        $pos = 0;
        while ($pos <= strlen($text) && preg_match($this->nestingRegexp, $text, $match, PREG_OFFSET_CAPTURE, $pos) === 1) {
            $mStart = $match[0][1];
            $mEnd = $mStart + strlen($match[0][0]);
            $pos = $mEnd === $mStart ? $mEnd + 1 : $mEnd;
            $inner = $match[1][0];
            if (array_key_exists('replace', $options) && Js::isDict($options['replace'])) {
                // i18next changes the replace object itself here, so the change shows
                // wherever that object is used later in this call (usedParams too).
                $options['replace']['applyPostProcessor'] = false;
                unset($options['replace']['defaultValue']);
                $cloned = $options['replace'];
            } else {
                $cloned = $options;
                $cloned['applyPostProcessor'] = false;
                unset($cloned['defaultValue']);
            }
            $formatters = [];
            $hasOptions = preg_match('/\{.*\}/s', $inner) === 1;
            if ($hasOptions) {
                $rb = strrpos($inner, '}');
                $keyEnd = ($rb === false ? -1 : $rb) + 1;
            } else {
                $found = strpos($inner, $this->formatSeparator);
                $keyEnd = $found === false ? -1 : $found;
            }
            if ($keyEnd !== -1) {
                foreach (Utils::splitFormats(substr($inner, $keyEnd), $this->formatSeparator) as $f) {
                    if (trim($f) !== '') {
                        $formatters[] = trim($f);
                    }
                }
                $inner = substr($inner, 0, $keyEnd);
            }
            [$key, $cloned] = $this->handleHasOptions(trim($inner), $cloned, $options);
            $value = $fc($key, $cloned);
            if (Js::truthy($value) && $match[0][0] === $text && !is_string($value)) {
                return $value;
            }
            if (!is_string($value)) {
                $value = Js::makeString($value);
            }
            if ($value === '') {
                $this->logger->warn("missed to resolve $inner for nesting $text");
            }
            if ($formatters !== []) {
                $fmtOptions = array_replace($options, ['interpolationkey' => trim($inner)]);
                $value = self::pyStrip($value);
                foreach ($formatters as $f) {
                    $value = $this->callFormat($value, $f, $options['lng'] ?? null, $fmtOptions);
                }
            }
            $out .= substr($text, $lastEnd, $mStart - $lastEnd) . Js::makeString($value);
            $lastEnd = $mEnd;
        }
        return $lastEnd > 0 ? $out . substr($text, $lastEnd) : $text;
    }

    /** Python's str.strip(): Unicode whitespace from both ends. */
    private static function pyStrip(mixed $s): mixed
    {
        if (!is_string($s)) {
            return $s;
        }
        return (string) preg_replace('/\A[\s\x{1c}-\x{1f}\x{85}\x{a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}]+|[\s\x{1c}-\x{1f}\x{85}\x{a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}]+\z/u', '', $s);
    }

    public static function escapeNestingOptionsValue(mixed $value): string
    {
        return (string) preg_replace_callback(
            "/[\"'\\\\&<>\\x00-\\x1f]/",
            static fn (array $m): string => sprintf('\\u%04x', ord($m[0])),
            Js::makeString($value)
        );
    }

    private function optionSkipOnVariables(mixed $options): mixed
    {
        if (is_array($options)) {
            $interp = Js::get($options, 'interpolation');
            $perCall = Js::get(Js::isDict($interp) ? $interp : [], 'skipOnVariables');
        } else {
            $perCall = Undefined::value();
        }
        if (!($perCall instanceof Undefined)) {
            return $perCall;
        }
        $v = Js::get($this->options['interpolation'] ?? [], 'skipOnVariables');
        return $v instanceof Undefined ? null : $v;
    }

    /** @return array<string, mixed> */
    private static function mergeOptions(mixed $options, mixed $data, string $key): array
    {
        $merged = is_array($options) ? $options : [];
        if (Js::isDict($data)) {
            $merged = array_replace($merged, $data);
        }
        $merged['interpolationkey'] = $key;
        return $merged;
    }

    /** @param array<string, mixed> $options */
    private function callFormat(mixed $value, mixed $fmt, mixed $lng, array $options): mixed
    {
        if ($this->formatFn === null) {
            return $value;
        }
        return ($this->formatFn)($value, $fmt, $lng, $options);
    }

    private static function deepFindWithDefaults(mixed $data, mixed $defaultData, string $key, mixed $keySeparator, mixed $ignoreJson): mixed
    {
        $path = Utils::getPathWithDefaults($data, $defaultData, $key);
        if (Js::isNullish($path) && Js::truthy($ignoreJson)) {
            $sep = $keySeparator === null ? '.' : $keySeparator;
            $path = Utils::deepFind($data, $key, $sep);
            if ($path instanceof Undefined) {
                $path = Utils::deepFind($defaultData, $key, $sep);
            }
        }
        return $path;
    }

    /**
     * @param array<string, mixed> $inherited
     * @param array<string, mixed> $options
     * @return array{string, array<string, mixed>}
     */
    private function handleHasOptions(string $key, array $inherited, array $options): array
    {
        $sep = $this->nestingOptionsSeparator;
        if (!str_contains($key, $sep)) {
            return [$key, $inherited];
        }
        $pieces = preg_split('/' . Utils::regexEscape($sep) . '[ ]*\{/u', $key) ?: [$key];
        $template = '{' . (count($pieces) > 1 ? $pieces[1] : 'undefined');
        $key = $pieces[0];
        $optionsString = '';
        $parse = function (callable $escape) use ($template, $inherited, $options, &$optionsString): mixed {
            $s = Js::makeString($this->interpolate($template, $inherited, $options['lng'] ?? null, $options, $escape));
            $singles = substr_count($s, "'");
            $doubles = substr_count($s, '"');
            if (($singles % 2 === 0 && $doubles === 0) || $doubles % 2 === 1) {
                $s = str_replace("'", '"', $s);
            }
            $optionsString = $s;
            return json_decode($s, true, 512, JSON_THROW_ON_ERROR);
        };
        try {
            $parsed = $parse([self::class, 'escapeNestingOptionsValue']);
            if (!Js::isDict($parsed)) {
                throw new \ValueError('not an object');
            }
            $verbatim = [];
            if (Js::truthy($this->escapeValue)) {
                foreach (Js::keys($parsed) as $k) {
                    if (str_starts_with($k, 'defaultValue') || $k === 'joinArrays') {
                        $verbatim[] = $k;
                    }
                }
            }
            if ($verbatim !== []) {
                $escaped = $parse(fn (mixed $v): string => self::escapeNestingOptionsValue(($this->escapeFn)($v)));
                foreach ($verbatim as $k) {
                    $parsed[$k] = $escaped[$k];
                }
            }
            $cloned = array_replace($inherited, $parsed);
        } catch (\JsonException|\ValueError $e) {
            $this->logger->warn("failed parsing options string in nesting for key $key", $e->getMessage());
            return [$key . $sep . $optionsString, $inherited];
        }
        $dv = $cloned['defaultValue'] ?? null;
        if (is_string($dv) && str_contains($dv, $this->prefixRe)) {
            unset($cloned['defaultValue']);
        }
        return [$key, $cloned];
    }
}
