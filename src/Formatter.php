<?php

declare(strict_types=1);

namespace I18next;

/**
 * Runs "{{value, format(options)}}" formats.
 *
 * i18next's built-in formats use the browser's Intl API, which PHP does not
 * have in the same form, so register the ones you use with add() or addCached().
 */
final class Formatter
{
    public Logger $logger;
    public string $formatSeparator;
    /** @var array<string, callable> */
    public array $formats = [];

    /** @param array<string, mixed> $options */
    public function __construct(Logger $logger, array $options = [])
    {
        $this->logger = $logger->create('formatter');
        $sep = Js::get($options['interpolation'] ?? [], 'formatSeparator');
        $this->formatSeparator = is_string($sep) && $sep !== '' ? $sep : ',';
    }

    /** $fn($value, $lng, $options) returns the formatted value. */
    public function add(string $name, callable $fn): void
    {
        $this->formats[strtolower(trim($name))] = $fn;
    }

    /**
     * $factory($lng, $options) returns a function that formats one value; it
     * is cached per language and options.
     */
    public function addCached(string $name, callable $factory): void
    {
        $cache = [];
        $this->formats[strtolower(trim($name))] = static function (mixed $value, mixed $lng, array $options) use (&$cache, $factory): mixed {
            $keyOptions = $options;
            $ikey = $options['interpolationkey'] ?? null;
            if (Js::truthy($ikey) && !(Js::get($options, $ikey) instanceof Undefined)) {
                $keyOptions[Js::rstr($ikey)] = null;
            }
            $plain = array_filter($keyOptions, static fn ($v) => !Js::isCallable($v));
            $key = Js::rstr($lng) . Js::toJson($plain);
            if (!isset($cache[$key])) {
                if (count($cache) >= 1000) {
                    array_shift($cache);
                }
                $cache[$key] = $factory(Utils::cleanedCode($lng), $options);
            }
            return ($cache[$key])($value);
        };
    }

    /** @param array<string, mixed> $options */
    public function format(mixed $value, mixed $fmt, mixed $lng, array $options = []): mixed
    {
        if (!Js::truthy($fmt) || Js::isNullish($value)) {
            return $value;
        }
        $memo = $value;
        foreach (Utils::splitFormats(Js::rstr($fmt), $this->formatSeparator) as $f) {
            [$name, $formatOptions] = $this->parseFormat($f);
            $fn = $this->formats[$name] ?? null;
            if ($fn === null) {
                $this->logger->warn("there was no format function for $name");
                continue;
            }
            try {
                $params = Js::get($options, 'formatParams');
                $valOptions = is_array($params) ? Js::get($params, Js::rstr($options['interpolationkey'] ?? null)) : Undefined::value();
                if (!Js::isDict($valOptions)) {
                    $valOptions = [];
                }
                $lngUsed = null;
                foreach ([$valOptions['locale'] ?? null, $valOptions['lng'] ?? null, $options['locale'] ?? null,
                    $options['lng'] ?? null, $lng] as $candidate) {
                    if (Js::truthy($candidate)) {
                        $lngUsed = $candidate;
                        break;
                    }
                }
                $memo = $fn($memo, $lngUsed, array_replace($formatOptions, $options, $valOptions));
            } catch (\Throwable $e) {
                // A failing format keeps the value, as in i18next.
                $this->logger->warn($e->getMessage());
            }
        }
        return $memo;
    }

    /**
     * "currency(EUR)" -> ["currency", ["currency" => "EUR"]];
     * "number(minimumFractionDigits: 2)".
     *
     * @return array{string, array<string, mixed>}
     */
    public function parseFormat(string $text): array
    {
        $trimmed = trim($text);
        $name = strtolower($trimmed);
        $options = [];
        $openAt = strpos($trimmed, '(');
        if ($openAt !== false) {
            $name = trim(strtolower(substr($trimmed, 0, $openAt)));
            $close = strrpos($trimmed, ')');
            $optStr = $close !== false && $close > $openAt
                ? substr($trimmed, $openAt + 1, $close - $openAt - 1)
                : substr($trimmed, $openAt + 1);
            if ($name === 'currency' && !str_contains($optStr, ':')) {
                $options['currency'] = trim($optStr);
            } elseif ($name === 'relativetime' && !str_contains($optStr, ':')) {
                $options['range'] = trim($optStr);
            } else {
                foreach (explode(';', $optStr) as $opt) {
                    if ($opt === '') {
                        continue;
                    }
                    $pieces = explode(':', $opt);
                    $key = array_shift($pieces);
                    $val = (string) preg_replace("/\\A'+|'+\\z/", '', trim(implode(':', $pieces)));
                    $k = trim($key);
                    if (!Js::truthy($options[$k] ?? null)) {
                        $options[$k] = $val;
                    }
                    if ($val === 'false') {
                        $options[$k] = false;
                    }
                    if ($val === 'true') {
                        $options[$k] = true;
                    }
                    if (Js::toNumber($val) !== null && trim($val) !== '') {
                        $num = Js::parseFloat($val);
                        $options[$k] = $num === null ? NAN : Js::tidyNumber($num);
                    }
                }
            }
        }
        return [$name, $options];
    }
}
