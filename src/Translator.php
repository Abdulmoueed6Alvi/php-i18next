<?php

declare(strict_types=1);

namespace I18next;

/**
 * The heart of i18next: key lookup with namespaces, fallbacks, plurals,
 * context, objects, interpolation and nesting.
 *
 * @internal
 */
final class Translator extends EventEmitter
{
    public const MAX_NESTING_DEPTH = 100;
    private const NOT_OBJECT_KEYS = ['defaultValue', 'ordinal', 'context', 'replace', 'lng', 'lngs', 'fallbackLng', 'ns',
        'keySeparator', 'nsSeparator', 'returnObjects', 'returnDetails', 'joinArrays', 'postProcess', 'interpolation'];

    private static int $depth = 0;

    public Logger $logger;
    public mixed $language = null;

    /**
     * @param array<string, mixed> $services
     * @param array<string, mixed> $options
     */
    public function __construct(public array $services, public array &$options)
    {
        if (!array_key_exists('keySeparator', $this->options)) {
            $this->options['keySeparator'] = '.';
        }
        $this->logger = $services['logger']->create('translator');
    }

    private function opt(string $key): mixed
    {
        return $this->options[$key] ?? null;
    }

    private function store(): ResourceStore
    {
        return $this->services['resourceStore'];
    }

    private function lu(): LanguageUtils
    {
        return $this->services['languageUtils'];
    }

    private function plurals(): PluralResolver
    {
        return $this->services['pluralResolver'];
    }

    private function interpolator(): Interpolator
    {
        return $this->services['interpolator'];
    }

    private static function firstTruthy(mixed ...$values): mixed
    {
        foreach ($values as $v) {
            if (Js::truthy($v)) {
                return $v;
            }
        }
        return null;
    }

    private static function isZero(mixed $count): bool
    {
        return Js::isNumber($count) && $count == 0;
    }

    /** i18next's shouldHandleAsObject: anything but a string, boolean or number (null too). */
    private static function handleAsObject(mixed $res): bool
    {
        return !is_string($res) && !is_bool($res) && !Js::isNumber($res);
    }

    /** @param array<string, mixed> $options */
    public static function hasDefaultValue(array $options): bool
    {
        foreach ($options as $k => $v) {
            if (str_starts_with((string) $k, 'defaultValue') && !($v instanceof Undefined)) {
                return true;
            }
        }
        return false;
    }

    public function changeLanguage(mixed $lng): void
    {
        if (Js::truthy($lng)) {
            $this->language = $lng;
        }
    }

    /** @param array<string, mixed> $opt */
    public function exists(mixed $key, array $opt = []): bool
    {
        if ($key === null) {
            return false;
        }
        $resolved = $this->resolve($key, $opt);
        if ($resolved['res'] instanceof Undefined) {
            return false;
        }
        return !(($opt['returnObjects'] ?? null) === false && self::handleAsObject($resolved['res']));
    }

    /**
     * @param array<string, mixed> $opt
     * @return array{string, list<mixed>}
     */
    public function extractFromKey(string $key, array $opt): array
    {
        $nsSeparator = array_key_exists('nsSeparator', $opt) ? $opt['nsSeparator'] : $this->opt('nsSeparator');
        if ($nsSeparator === null) {
            $nsSeparator = ':';
        }
        $keySeparator = array_key_exists('keySeparator', $opt) ? $opt['keySeparator'] : $this->opt('keySeparator');
        $namespaces = self::firstTruthy($opt['ns'] ?? null, $this->opt('defaultNS'));
        if (!Js::pyTruthy($namespaces)) {
            $namespaces = [];
        }
        $wouldCheck = Js::truthy($nsSeparator) && str_contains($key, Js::rstr($nsSeparator));
        $seemsNatural = $wouldCheck
            && !Js::truthy($this->opt('userDefinedKeySeparator'))
            && !Js::truthy($opt['keySeparator'] ?? null)
            && !Js::truthy($this->opt('userDefinedNsSeparator'))
            && !Js::truthy($opt['nsSeparator'] ?? null)
            && !Utils::looksLikeObjectPath($key, $nsSeparator, $keySeparator);
        if ($wouldCheck && !$seemsNatural) {
            if (preg_match($this->interpolator()->nestingRegexp, $key) === 1) {
                return [$key, Js::toList($namespaces)];
            }
            $parts = explode(Js::rstr($nsSeparator), $key);
            if ($nsSeparator !== $keySeparator || in_array($parts[0], $this->opt('ns') ?? [], true)) {
                $namespaces = array_shift($parts);
            }
            $key = implode($keySeparator === false ? Js::rstr($nsSeparator) : Js::rstr($keySeparator), $parts);
        }
        return [$key, is_string($namespaces) ? [$namespaces] : Js::toList($namespaces)];
    }

    /** @param array<string, mixed> $opt */
    public function translate(mixed $keys, array $opt = [], mixed $lastKey = null): mixed
    {
        if ($keys === null) {
            return '';
        }
        if (!(is_array($keys) && array_is_list($keys))) {
            $keys = [Js::rstr($keys)];
        }
        $keys = array_map([Js::class, 'rstr'], $keys);
        if ($keys === []) {
            throw new \InvalidArgumentException('t() needs a key');
        }
        if (Js::isDict($opt['replace'] ?? null) && \ReflectionReference::fromArrayElement($opt, 'replace') === null) {
            // In i18next the replace object is shared by the nested calls of one
            // t() and changed in place (see Interpolator::nest()). A PHP
            // reference makes the copies of $opt share it the same way.
            // ($box stays alive until this call returns: a reference held only by
            // the array would be copied as a plain value.)
            $box = $opt['replace'];
            $opt['replace'] = &$box;
        }
        $returnDetails = array_key_exists('returnDetails', $opt) ? $opt['returnDetails'] : $this->opt('returnDetails');
        $keySeparator = array_key_exists('keySeparator', $opt) ? $opt['keySeparator'] : $this->opt('keySeparator');
        [$key, $namespaces] = $this->extractFromKey($keys[count($keys) - 1], $opt);
        $namespace = $namespaces === [] ? null : $namespaces[count($namespaces) - 1];
        $nsSeparator = array_key_exists('nsSeparator', $opt) ? $opt['nsSeparator'] : $this->opt('nsSeparator');
        if ($nsSeparator === null) {
            $nsSeparator = ':';
        }
        $lng = Js::truthy($opt['lng'] ?? null) ? $opt['lng'] : $this->language;
        $appendNsCimode = Js::truthy($opt['appendNamespaceToCIMode'] ?? null) || Js::truthy($this->opt('appendNamespaceToCIMode'));
        if (is_string($lng) && strtolower($lng) === 'cimode') {
            $res = $appendNsCimode ? Js::rstr($namespace) . Js::rstr($nsSeparator) . $key : $key;
            if (Js::truthy($returnDetails)) {
                return $this->details($res, $key, $key, $lng, $namespace, $opt);
            }
            return $res;
        }

        $resolved = $this->resolve($keys, $opt);
        $res = $resolved['res'];
        $resUsedKey = Js::truthy($resolved['usedKey']) ? $resolved['usedKey'] : $key;
        $resExactUsedKey = Js::truthy($resolved['exactUsedKey']) ? $resolved['exactUsedKey'] : $key;
        $joinArrays = array_key_exists('joinArrays', $opt) ? $opt['joinArrays'] : $this->opt('joinArrays');
        $needsPlural = array_key_exists('count', $opt) && !is_string($opt['count']);
        $hasDefault = self::hasDefaultValue($opt);
        $sep = Js::rstr($this->opt('pluralSeparator'));
        $ordinal = Js::truthy($opt['ordinal'] ?? null);
        $defaultSuffix = $needsPlural ? $this->plurals()->getSuffix($lng, $opt['count'], $opt) : '';
        $ordinalFallbackSuffix = $ordinal && $needsPlural ? $this->plurals()->getSuffix($lng, $opt['count'], ['ordinal' => false]) : '';
        $needsZero = $needsPlural && !$ordinal && self::isZero($opt['count']);
        $otherDefault = $opt['defaultValue'] ?? null;
        if ($otherDefault instanceof Undefined) {
            $otherDefault = null;
        }
        if ($otherDefault === null && $needsPlural) {
            $otherDefault = $opt['defaultValue' . ($ordinal ? "{$sep}ordinal$sep" : $sep) . 'other'] ?? null;
        }
        $countDefault = $opt["defaultValue$defaultSuffix"] ?? null;
        if ($countDefault === null) {
            $countDefault = $opt["defaultValue$ordinalFallbackSuffix"] ?? null;
        }
        if ($countDefault === null) {
            $countDefault = $otherDefault;
        }
        $defaultValue = $needsZero ? ($opt["defaultValue{$sep}zero"] ?? null) : null;
        if ($defaultValue === null) {
            $defaultValue = $countDefault;
        }

        $resForObj = $res;
        if (!Js::truthy($res) && $hasDefault) {
            $resForObj = $defaultValue;
        }
        $objectHit = Js::truthy($resForObj) && is_array($resForObj)
            && !(is_string($joinArrays) && Js::isList($resForObj));
        $objectNotReturned = $objectHit && !Js::truthy($opt['returnObjects'] ?? null) && !Js::truthy($this->opt('returnObjects'));
        $handler = $this->opt('returnedObjectHandler');
        if ($objectNotReturned && Js::isCallable($handler)) {
            $r = $handler($resUsedKey, $resForObj, array_replace($opt, ['ns' => $namespaces]));
            return Js::truthy($returnDetails) ? $this->detailsFrom($resolved, $r, $opt) : $r;
        }
        if ($objectNotReturned) {
            $this->logger->warn('accessing an object - but returnObjects options is not enabled!');
        }

        if ($objectHit && !$objectNotReturned) {
            if (Js::truthy($keySeparator)) {
                $isArray = Js::isList($resForObj);
                $copy = [];
                $newKey = $isArray ? $resExactUsedKey : $resUsedKey;
                foreach (Js::keys($resForObj) as $m) {
                    $deepKey = Js::rstr($newKey) . Js::rstr($keySeparator) . $m;
                    $subOpt = $opt; // a plain copy keeps the shared replace reference
                    $subOpt['joinArrays'] = false;
                    $subOpt['ns'] = $namespaces;
                    if ($hasDefault && !Js::truthy($res)) {
                        $dv = self::handleAsObject($defaultValue) ? Js::get($defaultValue, $m) : Undefined::value();
                        if ($dv instanceof Undefined) {
                            unset($subOpt['defaultValue']);
                        } else {
                            $subOpt['defaultValue'] = $dv;
                        }
                    }
                    $value = $this->translate($deepKey, $subOpt);
                    if (Js::strictEqual($value, $deepKey)) {
                        $value = Js::get($resForObj, $m);
                    }
                    Js::set($copy, $m, $value);
                }
                $res = $copy;
            }
        } elseif (is_string($joinArrays) && Js::isList($res)) {
            $res = implode($joinArrays, array_map(static fn ($v) => Js::isNullish($v) ? '' : Js::toJsString($v), $res));
            if ($res !== '') {
                $res = $this->extendTranslation($res, $keys, $opt, $resolved, $lastKey);
            }
        } else {
            $usedDefault = false;
            $usedKey = false;
            if ($objectNotReturned) {
                $res = Undefined::value();
            }
            if (!$this->isValidLookup($res) && $hasDefault
                && !($objectNotReturned && self::handleAsObject($defaultValue))) {
                $usedDefault = true;
                $res = $defaultValue === null ? Undefined::value() : $defaultValue;
            }
            if (!$this->isValidLookup($res) && !($usedDefault && Js::strictEqual($res, ''))) {
                $usedKey = true;
                $res = $key;
            }
            $noValueFallback = Js::truthy($opt['missingKeyNoValueFallbackToKey'] ?? null)
                || Js::truthy($this->opt('missingKeyNoValueFallbackToKey'));
            $resForMissing = $noValueFallback && $usedKey ? Undefined::value() : $res;
            $updateMissing = $hasDefault && !Js::strictEqual($defaultValue, $res) && Js::truthy($this->opt('updateMissing'));
            if (!$objectNotReturned && ($usedKey || $usedDefault || $updateMissing)) {
                $missingSuffix = $needsPlural && !$updateMissing ? $this->plurals()->getSuffix($lng, $opt['count'], $opt) : '';
                $this->logger->log(
                    $updateMissing ? 'updateKey' : 'missingKey',
                    $lng,
                    $namespace,
                    $key . $missingSuffix,
                    $updateMissing ? $defaultValue : $res
                );
                $this->handleMissing($opt, $lng, $namespace, $key, $res, $resForMissing, $defaultValue, $countDefault,
                    $otherDefault, $defaultSuffix, $needsPlural, $needsZero, $hasDefault, $updateMissing);
            }
            $res = $this->extendTranslation($res, $keys, $opt, $resolved, $lastKey);
            if ($usedKey && Js::strictEqual($res, $key) && Js::truthy($this->opt('appendNamespaceToMissingKey'))) {
                $res = Js::rstr($namespace) . Js::rstr($nsSeparator) . $key;
            }
            $parseMissing = $this->opt('parseMissingKeyHandler');
            if (($usedKey || $usedDefault) && Js::isCallable($parseMissing)) {
                $shownKey = Js::truthy($this->opt('appendNamespaceToMissingKey'))
                    ? Js::rstr($namespace) . Js::rstr($nsSeparator) . $key
                    : $key;
                $res = $parseMissing($shownKey, $usedDefault ? $res : null, $opt);
            }
        }
        if (Js::truthy($returnDetails)) {
            return $this->detailsFrom($resolved, $res, $opt);
        }
        return $res;
    }

    /**
     * @param list<string> $keys
     * @param array<string, mixed> $opt
     * @param array<string, mixed> $resolved
     */
    private function extendTranslation(mixed $res, array $keys, array &$opt, array $resolved, mixed $lastKey): mixed
    {
        if (!Js::truthy($opt['skipInterpolation'] ?? null)) {
            $ip = $this->interpolator();
            $perCallInterp = $opt['interpolation'] ?? null;
            if (Js::isDict($perCallInterp)) {
                $merged = $this->options;
                $merged['interpolation'] = array_replace(is_array($this->opt('interpolation')) ? $this->opt('interpolation') : [], $perCallInterp);
                $ip = $ip->withOptions($merged);
            }
            $perCallSkip = Js::isDict($perCallInterp) ? Js::get($perCallInterp, 'skipOnVariables') : Undefined::value();
            if (!is_string($res)) {
                $skipOnVariables = false;
            } elseif ($perCallSkip instanceof Undefined) {
                $skipOnVariables = Js::truthy(Js::get($this->opt('interpolation') ?? [], 'skipOnVariables'));
            } else {
                $skipOnVariables = $perCallSkip;
            }
            $nestBefore = 0;
            if (Js::truthy($skipOnVariables) && str_contains($res, $ip->nestingPrefixText)) {
                $nestBefore = (int) preg_match_all($ip->nestingRegexp, $res);
            }
            $replace = $opt['replace'] ?? null;
            $data = Js::truthy($replace) && !is_string($replace) ? $replace : $opt;
            $defaults = Js::get($this->opt('interpolation') ?? [], 'defaultVariables');
            if (Js::isDict($defaults)) {
                $data = array_replace($defaults, Js::isDict($data) ? $data : []);
            }
            $lng = self::firstTruthy($opt['lng'] ?? null, $this->language, $resolved['usedLng'] ?? null);
            $res = $ip->interpolate($res, $data, $lng, $opt);
            if (Js::truthy($skipOnVariables) && is_string($res)) {
                $nestAfter = str_contains($res, $ip->nestingPrefixText) ? (int) preg_match_all($ip->nestingRegexp, $res) : 0;
                if ($nestBefore < $nestAfter) {
                    $opt['nest'] = false;
                }
            }
            if (!Js::truthy($opt['lng'] ?? null) && Js::truthy($resolved['res'] ?? null)) {
                $opt['lng'] = self::firstTruthy($this->language, $resolved['usedLng'] ?? null);
            }
            if (($opt['nest'] ?? null) !== false) {
                $fc = function (string $k, array $o) use ($lastKey, &$opt, $keys): mixed {
                    if (Js::truthy($lastKey) && ($lastKey[0] ?? null) === $k && !Js::truthy($opt['context'] ?? null)) {
                        $this->logger->warn("It seems you are nesting recursively key: $k in key: {$keys[0]}");
                        return null;
                    }
                    return $this->nestedTranslate($k, $o, $keys);
                };
                $res = $ip->nest($res, $fc, $opt);
            }
        }
        return $this->postProcess($res, $keys, $opt, $resolved);
    }

    /**
     * @param array<string, mixed> $opt
     * @return array{res: mixed, usedKey: mixed, exactUsedKey: mixed, usedLng: mixed, usedNS: mixed}
     */
    public function resolve(mixed $keys, array $opt = []): array
    {
        $found = Undefined::value();
        $usedKey = $exactUsedKey = $usedLng = $usedNs = null;
        if (is_string($keys)) {
            $keys = [$keys];
        }
        $sep = Js::rstr($this->opt('pluralSeparator'));
        $contextSep = Js::truthy($this->opt('contextSeparator')) ? Js::rstr($this->opt('contextSeparator')) : '_';
        $ordinal = Js::truthy($opt['ordinal'] ?? null);
        foreach (Js::seq($keys) as $k) {
            if ($this->isValidLookup($found)) {
                break;
            }
            [$key, $namespaces] = $this->extractFromKey(Js::rstr($k), $opt);
            $usedKey = $key;
            if (Js::truthy($this->opt('fallbackNS'))) {
                $namespaces = [...$namespaces, ...Js::toList($this->opt('fallbackNS'))];
            }
            $needsPlural = array_key_exists('count', $opt) && !is_string($opt['count']);
            $needsZero = $needsPlural && !$ordinal && self::isZero($opt['count']);
            $context = $opt['context'] ?? null;
            $needsContext = array_key_exists('context', $opt) && (is_string($context) || Js::isNumber($context))
                && !Js::strictEqual($context, '');
            $contextText = Js::makeString($context);
            if (Js::truthy($opt['lngs'] ?? null)) {
                $codes = Js::seq($opt['lngs']);
            } else {
                $codes = $this->lu()->toResolveHierarchy(
                    Js::truthy($opt['lng'] ?? null) ? $opt['lng'] : $this->language,
                    array_key_exists('fallbackLng', $opt) ? $opt['fallbackLng'] : Undefined::value()
                );
            }
            foreach ($namespaces as $ns) {
                if ($this->isValidLookup($found)) {
                    break;
                }
                $usedNs = $ns;
                foreach ($codes as $code) {
                    if ($this->isValidLookup($found)) {
                        break;
                    }
                    $usedLng = $code;
                    $finalKeys = [$key];
                    $pluralSuffix = $needsPlural ? $this->plurals()->getSuffix($code, $opt['count'], $opt) : '';
                    $zeroSuffix = "{$sep}zero";
                    $ordinalPrefix = "{$sep}ordinal$sep";
                    $replaceOrdinal = static fn (string $s): string => $sep . substr($s, strlen($ordinalPrefix));
                    if ($needsPlural) {
                        if ($ordinal && str_starts_with($pluralSuffix, $ordinalPrefix)) {
                            $finalKeys[] = $key . $replaceOrdinal($pluralSuffix);
                        }
                        $finalKeys[] = $key . $pluralSuffix;
                        if ($needsZero) {
                            $finalKeys[] = $key . $zeroSuffix;
                        }
                    }
                    if ($needsContext) {
                        $contextKey = $key . $contextSep . $contextText;
                        $finalKeys[] = $contextKey;
                        if ($needsPlural) {
                            if ($ordinal && str_starts_with($pluralSuffix, $ordinalPrefix)) {
                                $finalKeys[] = $contextKey . $replaceOrdinal($pluralSuffix);
                            }
                            $finalKeys[] = $contextKey . $pluralSuffix;
                            if ($needsZero) {
                                $finalKeys[] = $contextKey . $zeroSuffix;
                            }
                        }
                    }
                    if ($needsPlural) {
                        $otherSuffix = ($ordinal ? $ordinalPrefix : $sep) . 'other';
                        if ($pluralSuffix !== $otherSuffix) {
                            if ($needsContext) {
                                array_unshift($finalKeys, $key . $contextSep . $contextText . $otherSuffix);
                            }
                            array_unshift($finalKeys, $key . $otherSuffix);
                        }
                    }
                    while ($finalKeys !== []) {
                        $possible = array_pop($finalKeys);
                        if ($possible === '') {
                            break;
                        }
                        if ($this->isValidLookup($found)) {
                            continue;
                        }
                        $exactUsedKey = $possible;
                        $found = $this->getResource($code, $ns, $possible, $opt);
                    }
                }
            }
        }
        return ['res' => $found, 'usedKey' => $usedKey, 'exactUsedKey' => $exactUsedKey, 'usedLng' => $usedLng, 'usedNS' => $usedNs];
    }

    public function isValidLookup(mixed $res): bool
    {
        return !($res instanceof Undefined)
            && !(!Js::truthy($this->opt('returnNull')) && $res === null)
            && !(!Js::truthy($this->opt('returnEmptyString')) && Js::strictEqual($res, ''));
    }

    /** @param array<string, mixed> $options */
    public function getResource(mixed $code, mixed $ns, mixed $key, array $options = []): mixed
    {
        return $this->store()->getResource($code, $ns, $key, $options);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function usedParams(array $options): array
    {
        $replace = $options['replace'] ?? null;
        $useReplace = Js::truthy($replace) && !is_string($replace);
        // Like i18next, this is the replace object itself when nothing is added to it.
        $data = $useReplace && Js::isDict($replace) ? $replace : $options;
        if ($useReplace && !Js::isDict($replace)) {
            $data = [];
        }
        if ($useReplace && array_key_exists('count', $options)) {
            $data['count'] = $options['count'];
        }
        $defaults = Js::get($this->opt('interpolation') ?? [], 'defaultVariables');
        if (Js::isDict($defaults)) {
            $data = array_replace($defaults, $data);
        }
        if (!$useReplace) {
            foreach (self::NOT_OBJECT_KEYS as $k) {
                unset($data[$k]);
            }
        }
        return $data;
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string> $keys
     */
    private function nestedTranslate(string $key, array $options, array $keys): mixed
    {
        if (self::$depth + 1 > self::MAX_NESTING_DEPTH) {
            throw new NestingException('nesting is more than ' . self::MAX_NESTING_DEPTH . " levels deep at key $key");
        }
        self::$depth++;
        try {
            return $this->translate($key, $options, $keys);
        } finally {
            self::$depth--;
        }
    }

    /**
     * @param array<string, mixed> $resolved
     * @param array<string, mixed> $opt
     */
    private function detailsFrom(array $resolved, mixed $res, array $opt): Details
    {
        return $this->details($res, $resolved['usedKey'], $resolved['exactUsedKey'], $resolved['usedLng'], $resolved['usedNS'], $opt);
    }

    /** @param array<string, mixed> $opt */
    private function details(mixed $res, mixed $usedKey, mixed $exactUsedKey, mixed $usedLng, mixed $usedNs, array $opt): Details
    {
        $details = new Details($res, $usedKey, $exactUsedKey, $usedLng, $usedNs, $this->usedParams($opt));
        if ($this->usedParamsIsReplace($opt)) {
            // Like i18next, usedParams is then the replace object itself, so later
            // changes to it (by nesting in the same t() call) show here too.
            $details->usedParams = &$opt['replace'];
        }
        return $details;
    }

    /** @param array<string, mixed> $options */
    private function usedParamsIsReplace(array $options): bool
    {
        $replace = $options['replace'] ?? null;
        return Js::truthy($replace) && Js::isDict($replace) && !array_key_exists('count', $options)
            && !Js::isDict(Js::get($this->opt('interpolation') ?? [], 'defaultVariables'));
    }

    /**
     * @param list<string> $keys
     * @param array<string, mixed> $opt
     * @param array<string, mixed> $resolved
     */
    private function postProcess(mixed $res, array $keys, array $opt, array $resolved): mixed
    {
        $names = array_key_exists('postProcess', $opt) && Js::truthy($opt['postProcess']) ? $opt['postProcess'] : $this->opt('postProcess');
        if (is_string($names)) {
            $names = [$names];
        }
        if (Js::isNullish($res) || !Js::isList($names) || ($opt['applyPostProcessor'] ?? null) === false) {
            return $res;
        }
        $ppOptions = $opt;
        if (Js::truthy($this->opt('postProcessPassResolved'))) {
            $ppOptions = array_replace(['i18nResolved' => array_replace($resolved, ['usedParams' => $this->usedParams($opt)])], $opt);
        }
        foreach ($names as $name) {
            $processor = $this->services['postProcessors'][Js::rstr($name)] ?? null;
            if ($processor === null) {
                $this->logger->once('postProcess:' . Js::rstr($name), 'warn', "postProcess: '" . Js::rstr($name) . "' is not registered on this i18next instance");
                continue;
            }
            $out = $processor($res, $keys, $ppOptions, $this);
            if ($out !== null) {
                $res = $out;
            }
        }
        return $res;
    }

    /** @param array<string, mixed> $opt */
    private function handleMissing(
        array $opt, mixed $lng, mixed $namespace, string $key, mixed $res, mixed $resForMissing, mixed $defaultValue,
        mixed $countDefault, mixed $otherDefault, string $defaultSuffix, bool $needsPlural, bool $needsZero,
        bool $hasDefault, bool $updateMissing,
    ): void {
        if (!Js::truthy($this->opt('saveMissing'))) {
            return;
        }
        $sep = Js::rstr($this->opt('pluralSeparator'));
        $lngs = [];
        $current = Js::truthy($opt['lng'] ?? null) ? $opt['lng'] : $this->language;
        $fallbackLngs = Js::seq($this->lu()->getFallbackCodes($this->opt('fallbackLng'), $current));
        $saveTo = $this->opt('saveMissingTo');
        if ($saveTo === 'fallback' && $fallbackLngs !== [] && Js::truthy($fallbackLngs[0])) {
            $lngs = $fallbackLngs;
        } elseif ($saveTo === 'all') {
            $lngs = $this->lu()->toResolveHierarchy($current);
        } else {
            $lngs[] = $current;
        }
        $deliver = function (array $l, string $k, mixed $specificDefault) use ($hasDefault, $res, $resForMissing, $namespace, $updateMissing, $opt): void {
            if ($hasDefault && !Js::strictEqual($specificDefault, $res)) {
                $defaultForMissing = $specificDefault;
            } else {
                $defaultForMissing = $resForMissing;
            }
            if ($defaultForMissing instanceof Undefined) {
                $defaultForMissing = null;
            }
            $handler = $this->opt('missingKeyHandler');
            if (Js::isCallable($handler)) {
                $handler($l, $namespace, $k, $defaultForMissing, $updateMissing, $opt);
            } elseif ($l !== [] && Js::truthy($l[0]) && $k !== '' && isset($this->services['hasLoadedNamespace'])
                && ($this->services['hasLoadedNamespace'])($namespace)) {
                $this->store()->addResource(Js::rstr($l[0]), Js::rstr($namespace), $k, $defaultForMissing);
            }
            $this->emit('missingKey', $l, $namespace, $k, $res);
        };
        if (Js::truthy($this->opt('saveMissingPlurals')) && $needsPlural) {
            foreach ($lngs as $language) {
                $suffixes = $this->plurals()->getSuffixes($language, $opt);
                $zeroDefault = $opt["defaultValue{$sep}zero"] ?? null;
                if ($needsZero && $zeroDefault !== null && !in_array("{$sep}zero", $suffixes, true)) {
                    $suffixes[] = "{$sep}zero";
                }
                foreach ($suffixes as $suffix) {
                    $value = $opt["defaultValue$suffix"] ?? null;
                    if ($value === null) {
                        $value = $suffix === $defaultSuffix ? $countDefault : $otherDefault;
                    }
                    if ($value === null) {
                        $value = $defaultValue;
                    }
                    $deliver([$language], $key . $suffix, $value);
                }
            }
        } else {
            $deliver($lngs, $key, $defaultValue);
        }
    }
}
