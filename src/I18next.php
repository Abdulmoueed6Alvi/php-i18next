<?php

declare(strict_types=1);

namespace I18next;

/**
 * An i18next instance.
 *
 *     $i18n = new I18next(['lng' => 'de', 'fallbackLng' => 'en', 'resources' => [...]]);
 *     $i18n->t('welcome', ['name' => 'Ada']);
 *
 * Options and behaviour follow i18next 27.2.15.
 */
class I18next extends EventEmitter
{
    /** The i18next version whose behaviour this library follows. */
    public const I18NEXT_VERSION = '27.2.15';

    private const RTL_LANGUAGES = ['ar', 'shu', 'sqr', 'ssh', 'xaa', 'yhd', 'yud', 'aao', 'abh', 'abv', 'acm', 'acq',
        'acw', 'acx', 'acy', 'adf', 'ads', 'aeb', 'aec', 'afb', 'ajp', 'apc', 'apd', 'arb', 'arq', 'ars', 'ary', 'arz',
        'auz', 'avl', 'ayh', 'ayl', 'ayn', 'ayp', 'bbz', 'pga', 'he', 'iw', 'ps', 'pbt', 'pbu', 'pst', 'prp', 'prd', 'ug',
        'ur', 'ydd', 'yds', 'yih', 'ji', 'yi', 'hbo', 'men', 'xmn', 'fa', 'jpr', 'peo', 'pes', 'prs', 'dv', 'sam', 'ckb'];

    /** @var array<string, mixed> */
    public array $options;
    /** @var array<string, mixed> */
    private array $userOptions = [];
    /** @var array<string, callable> */
    private array $postProcessors = [];
    /** @var array<string, mixed> */
    public array $services = [];
    /** @var list<string> */
    private array $configuredLngs = [];
    public mixed $language = null;
    /** @var list<mixed>|null */
    public ?array $languages = null;
    public mixed $resolvedLanguage = null;
    public bool $isInitialized = false;
    public Logger $logger;
    public ResourceStore $store;
    public Formatter $formatter;
    public Translator $translator;

    /** @param array<string, mixed> $options */
    public function __construct(array $options = [])
    {
        $this->options = self::defaults();
        $this->services = ['postProcessors' => &$this->postProcessors];
        $this->init($options);
    }

    /** i18next.createInstance(options). @param array<string, mixed> $options */
    public static function createInstance(array $options = []): self
    {
        return new self($options);
    }

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'debug' => false,
            'ns' => ['translation'],
            'defaultNS' => ['translation'],
            'fallbackLng' => false,
            'fallbackNS' => false,
            'supportedLngs' => false,
            'nonExplicitSupportedLngs' => false,
            'load' => 'all',
            'preload' => false,
            'keySeparator' => '.',
            'nsSeparator' => ':',
            'pluralSeparator' => '_',
            'contextSeparator' => '_',
            'partialBundledLanguages' => false,
            'saveMissing' => false,
            'updateMissing' => false,
            'saveMissingTo' => 'fallback',
            'saveMissingPlurals' => true,
            'missingKeyHandler' => false,
            'missingInterpolationHandler' => false,
            'postProcess' => false,
            'postProcessPassResolved' => false,
            'returnNull' => false,
            'returnEmptyString' => false,
            'returnObjects' => false,
            'joinArrays' => false,
            'returnedObjectHandler' => false,
            'parseMissingKeyHandler' => false,
            'appendNamespaceToMissingKey' => false,
            'appendNamespaceToCIMode' => false,
            'interpolation' => [
                'escapeValue' => true,
                'prefix' => '{{',
                'suffix' => '}}',
                'formatSeparator' => ',',
                'unescapePrefix' => '-',
                'nestingPrefix' => '$t(',
                'nestingSuffix' => ')',
                'nestingOptionsSeparator' => ',',
                'maxReplaces' => 1000,
                'skipOnVariables' => true,
            ],
        ];
    }

    /**
     * Reads translation files laid out as <dir>/<lng>/<ns>.json into a
     * resources array. $pattern can also be "{{lng}}.json" (one namespace,
     * "translation") or "{{ns}}/{{lng}}.json".
     *
     * @return array<string, array<string, mixed>>
     */
    public static function readDirectory(string $directory, string $pattern = '{{lng}}/{{ns}}.json'): array
    {
        $regexp = '#\A' . str_replace(
            [preg_quote('{{lng}}', '#'), preg_quote('{{ns}}', '#')],
            ['(?P<lng>[^/]+)', '(?P<ns>[^/]+)'],
            preg_quote($pattern, '#')
        ) . '\z#';
        $root = rtrim(str_replace('\\', '/', $directory), '/');
        $files = [];
        if (is_dir($root)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if ($file->isFile()) {
                    $files[] = substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1);
                }
            }
        }
        sort($files, SORT_STRING);
        $out = [];
        foreach ($files as $rel) {
            if (preg_match($regexp, $rel, $m) !== 1) {
                continue;
            }
            $ns = isset($m['ns']) && $m['ns'] !== '' ? $m['ns'] : 'translation';
            $out[$m['lng']][$ns] = json_decode((string) file_get_contents("$root/$rel"), true, 512, JSON_THROW_ON_ERROR);
        }
        return $out;
    }

    /** @param array<string, mixed> $options */
    public function init(array $options = []): static
    {
        $opts = $options;
        if (($opts['defaultNS'] ?? null) === null && Js::present($opts['ns'] ?? null)) {
            if (is_string($opts['ns'])) {
                $opts['defaultNS'] = $opts['ns'];
            } elseif (is_array($opts['ns']) && !in_array('translation', $opts['ns'], true)) {
                $opts['defaultNS'] = $opts['ns'][0] ?? null;
            }
        }
        self::transformOptions($opts);
        $this->userOptions = array_replace($this->userOptions, $opts);
        $merged = array_replace($this->options, $opts);
        $merged['interpolation'] = array_replace(
            self::defaults()['interpolation'],
            is_array($this->options['interpolation'] ?? null) ? $this->options['interpolation'] : [],
            is_array($opts['interpolation'] ?? null) ? $opts['interpolation'] : []
        );
        $this->options = $merged;
        if (array_key_exists('keySeparator', $this->userOptions)) {
            $this->options['userDefinedKeySeparator'] = $this->userOptions['keySeparator'];
        }
        if (array_key_exists('nsSeparator', $this->userOptions)) {
            $this->options['userDefinedNsSeparator'] = $this->userOptions['nsSeparator'];
        }
        foreach (self::configuredCodes($this->userOptions) as $code) {
            if (!in_array($code, $this->configuredLngs, true)) {
                $this->configuredLngs[] = $code;
            }
        }

        $this->logger = new Logger($this->options['logger'] ?? null, Js::truthy($this->options['debug'] ?? null));
        $lu = new LanguageUtils($this->options, $this->logger);
        $resources = $this->options['resources'] ?? [];
        $this->store = new ResourceStore(is_array($resources) && Js::truthy($resources) ? $resources : [], $this->options);
        unset($this->options['resources']);
        $this->formatter = new Formatter($this->logger, $this->options);
        $this->services['logger'] = $this->logger;
        $this->services['resourceStore'] = $this->store;
        $this->services['languageUtils'] = $lu;
        $this->services['pluralResolver'] = new PluralResolver($lu, ['prepend' => $this->options['pluralSeparator'] ?? null], $this->logger);
        $this->services['formatter'] = $this->formatter;
        $this->services['hasLoadedNamespace'] = fn (mixed $ns): bool => $this->hasLoadedNamespace($ns);
        $interpolator = new Interpolator($this->options, $this->logger);
        $interpolator->formatFn = [$this->formatter, 'format'];
        $this->services['interpolator'] = $interpolator;
        $this->translator = new Translator($this->services, $this->options);
        $this->translator->on('*', fn (string $event, mixed ...$args) => $this->emit($event, ...$args));
        $this->store->on('*', fn (string $event, mixed ...$args) => $this->emit($event, ...$args));

        if (Js::truthy($this->options['fallbackLng'] ?? null) && !Js::truthy($this->options['lng'] ?? null)) {
            $codes = Js::seq($lu->getFallbackCodes($this->options['fallbackLng']));
            if ($codes !== [] && $codes[0] !== 'dev') {
                $this->options['lng'] = $codes[0];
            }
        }
        if (!Js::truthy($this->options['lng'] ?? null)) {
            $this->logger->warn('init: no lng is defined');
        }
        $this->isInitialized = true;
        $this->changeLanguage($this->options['lng'] ?? null);
        $this->emit('initialized', $this->options);
        return $this;
    }

    // --- translating -----------------------------------------------------------------

    /**
     * Translates a key (or the first of a list of keys that exists).
     *
     * $options holds i18next's t() options (count, context, lng, ns,
     * defaultValue, returnObjects, ...) and the interpolation values. A
     * string second argument is the default value.
     */
    public function t(mixed $keys, mixed $options = null, mixed ...$rest): mixed
    {
        return $this->translator->translate($keys, self::overloadOptions($options, $rest));
    }

    /** The same as t(). */
    public function translate(mixed $keys, mixed $options = null, mixed ...$rest): mixed
    {
        return $this->t($keys, $options, ...$rest);
    }

    /** @param array<string, mixed> $options */
    public function exists(mixed $key, array $options = []): bool
    {
        if (!array_key_exists('interpolation', $options)) {
            $options['interpolation'] = [];
        }
        return $this->translator->exists($key, $options);
    }

    public function changeLanguage(mixed $lng = null): static
    {
        $lngs = $lng;
        $supported = $this->options['supportedLngs'] ?? null;
        if (Js::present($lngs) && !Js::present($supported)) {
            $lst = Js::toList($lngs);
            $kept = array_values(array_filter($lst, fn ($c) => !$this->refusedCode($c)));
            if (count($kept) < count($lst)) {
                $lngs = $kept;
            }
        }
        $first = is_string($lngs) ? $lngs : (Js::isList($lngs) ? $lngs[0] : null);
        $lu = $this->services['languageUtils'];
        if ($this->store->hasLanguageSomeTranslations($first)) {
            $l = $first;
        } else {
            $l = $lu->getBestMatchFromCodes(is_string($lngs) ? [$lngs] : $lngs);
        }
        if (Js::present($supported) && $this->refusedCode($l)) {
            $l = $lu->getBestMatchFromCodes([]);
        }
        if (Js::truthy($l)) {
            $this->language = $l;
            $this->languages = $lu->toResolveHierarchy($l);
            $this->resolvedLanguage = null;
            $this->setResolvedLanguage($l);
            $this->translator->changeLanguage($l);
            $this->emit('languageChanged', $l);
            $this->logger->log('languageChanged', $l);
        }
        return $this;
    }

    /**
     * A translate function bound to a language, namespace and/or key prefix:
     * $t = $i18n->getFixedT('de', 'common', 'buttons'); $t('save').
     */
    public function getFixedT(mixed $lng = null, mixed $ns = null, mixed $keyPrefix = null): FixedT
    {
        return new FixedT($this, $lng, $ns, $keyPrefix);
    }

    // --- resources -------------------------------------------------------------------

    /** @param array<string, mixed>|null $options */
    public function addResource(string $lng, string $ns, string $key, mixed $value, ?array $options = null): static
    {
        $this->store->addResource($lng, $ns, $key, $value, array_replace(['silent' => false], $options ?? []));
        return $this;
    }

    /** @param array<string, mixed> $resources */
    public function addResources(string $lng, string $ns, array $resources): static
    {
        $this->store->addResources($lng, $ns, $resources);
        return $this;
    }

    public function addResourceBundle(string $lng, string $ns, mixed $resources, bool $deep = false, bool $overwrite = false): static
    {
        $this->store->addResourceBundle($lng, $ns, $resources, $deep, $overwrite);
        return $this;
    }

    public function removeResourceBundle(string $lng, string $ns): static
    {
        $this->store->removeResourceBundle($lng, $ns);
        return $this;
    }

    /** @param array<string, mixed> $options */
    public function getResource(string $lng, string $ns, string $key, array $options = []): mixed
    {
        $v = $this->store->getResource($lng, $ns, $key, $options);
        return $v instanceof Undefined ? null : $v;
    }

    public function hasResourceBundle(string $lng, string $ns): bool
    {
        return $this->store->hasResourceBundle($lng, $ns);
    }

    public function getResourceBundle(string $lng, ?string $ns = null): mixed
    {
        $v = $this->store->getResourceBundle($lng, $ns);
        return $v instanceof Undefined ? null : $v;
    }

    public function getDataByLanguage(string $lng): mixed
    {
        return $this->store->getDataByLanguage($lng);
    }

    /**
     * Adds bundles from files laid out as <dir>/<lng>/<ns>.json (the
     * i18next-http-backend layout, such as public/locales).
     */
    public function loadDirectory(string $directory, string $pattern = '{{lng}}/{{ns}}.json'): static
    {
        foreach (self::readDirectory($directory, $pattern) as $lng => $namespaces) {
            foreach ($namespaces as $ns => $data) {
                $this->addResourceBundle((string) $lng, (string) $ns, $data, true, true);
            }
        }
        return $this;
    }

    public function loadNamespaces(mixed ...$ns): static
    {
        foreach ($ns as $n) {
            foreach (Js::toList($n) as $item) {
                if (!in_array(Js::rstr($item), $this->options['ns'], true)) {
                    $this->options['ns'][] = Js::rstr($item);
                }
            }
        }
        return $this;
    }

    public function setDefaultNamespace(mixed $ns): static
    {
        $this->options['defaultNS'] = $ns;
        return $this;
    }

    /** @param array<string, mixed> $options */
    public function hasLoadedNamespace(mixed $ns, array $options = []): bool
    {
        return $this->isInitialized && Js::truthy($this->languages);
    }

    /** "rtl" or "ltr" for a language (the current one by default). */
    public function dir(mixed $lng = null): string
    {
        if (!Js::truthy($lng)) {
            $lng = Js::truthy($this->resolvedLanguage) ? $this->resolvedLanguage
                : ($this->languages !== null && $this->languages !== [] ? $this->languages[0] : $this->language);
        }
        if (!Js::truthy($lng) || !is_string($lng)) {
            return 'ltr';
        }
        $lu = $this->services['languageUtils'];
        $down = strtolower($lng);
        $latn = strpos($down, '-latn');
        if ($latn !== false && $latn > 1) {
            return 'ltr';
        }
        $part = strtolower(Js::rstr($lu->getLanguagePartFromCode($lng)));
        $arab = strpos($down, '-arab');
        return in_array($part, self::RTL_LANGUAGES, true) || ($arab !== false && $arab > 1) ? 'rtl' : 'ltr';
    }

    // --- formats and post-processors -------------------------------------------------

    /** Registers a format for "{{value, name}}": $fn($value, $lng, $options) returns the formatted value. */
    public function addFormatter(string $name, callable $fn): static
    {
        $this->formatter->add($name, $fn);
        return $this;
    }

    /** Registers a cached format: $factory($lng, $options) returns fn($value), cached per language and options. */
    public function addCachedFormatter(string $name, callable $factory): static
    {
        $this->formatter->addCached($name, $factory);
        return $this;
    }

    /**
     * Registers a post-processor used with ['postProcess' => 'name']:
     * $fn($value, $keys, $options, $translator) returns the new value (or null to keep it).
     */
    public function addPostProcessor(string $name, callable $fn): static
    {
        $this->postProcessors[$name] = $fn;
        return $this;
    }

    /** Registers an object with a $name property and a process($value, $keys, $options, $translator) method. */
    public function use(object $module): static
    {
        if (!property_exists($module, 'name') || !method_exists($module, 'process')) {
            throw new \InvalidArgumentException('use: pass an object with name and process');
        }
        return $this->addPostProcessor((string) $module->name, [$module, 'process']);
    }

    /**
     * A new instance with these options and the same translations
     * (['forkResourceStore' => true] copies them).
     *
     * @param array<string, mixed> $options
     */
    public function cloneInstance(array $options = []): self
    {
        $fork = Js::truthy($options['forkResourceStore'] ?? null);
        unset($options['forkResourceStore']);
        $base = $this->userOptions;
        unset($base['resources']);
        $clone = new self(array_replace($base, $options, ['resources' => []]));
        if ($fork) {
            $clone->store->data = $this->store->data;
        } else {
            // Share the translations, as i18next does.
            $clone->store = $this->store;
            $clone->services['resourceStore'] = $this->store;
            $clone->translator->services['resourceStore'] = $this->store;
        }
        foreach ($this->postProcessors as $name => $fn) {
            $clone->addPostProcessor($name, $fn);
        }
        foreach ($this->formatter->formats as $name => $fn) {
            $clone->formatter->formats[$name] = $fn;
        }
        $clone->changeLanguage(Js::truthy($options['lng'] ?? null) ? $options['lng'] : $this->language);
        return $clone;
    }

    // --- internals -------------------------------------------------------------------

    /** @param array<string, mixed> $opts */
    private static function transformOptions(array &$opts): void
    {
        foreach (['ns', 'fallbackLng', 'fallbackNS'] as $k) {
            if (is_string($opts[$k] ?? null)) {
                $opts[$k] = [$opts[$k]];
            }
        }
        if (Js::isList($opts['supportedLngs'] ?? null) && !in_array('cimode', $opts['supportedLngs'], true)) {
            $opts['supportedLngs'][] = 'cimode';
        }
    }

    /**
     * @param array<string, mixed> $opts
     * @return list<string>
     */
    private static function configuredCodes(array $opts): array
    {
        $codes = [...Js::toList(Js::pyTruthy($opts['supportedLngs'] ?? null) ? $opts['supportedLngs'] : []),
            ...Js::toList(Js::pyTruthy($opts['preload'] ?? null) ? $opts['preload'] : [])];
        $resources = $opts['resources'] ?? null;
        if (is_array($resources)) {
            foreach (array_keys($resources) as $k) {
                $codes[] = (string) $k;
            }
        }
        $fb = $opts['fallbackLng'] ?? null;
        if (is_string($fb) || Js::isList($fb)) {
            array_push($codes, ...Js::toList($fb));
        } elseif (Js::isDict($fb)) {
            foreach ($fb as $code => $lst) {
                if ((string) $code !== 'default') {
                    $codes[] = (string) $code;
                }
                array_push($codes, ...Js::toList($lst));
            }
        }
        return array_map([Js::class, 'rstr'], $codes);
    }

    private function refusedCode(mixed $code): bool
    {
        if (!is_string($code) || Utils::isSafeLanguageCode($code) || in_array($code, $this->configuredLngs, true)) {
            return false;
        }
        $this->logger->once("lng:$code", 'warn', "refused the language code '" . mb_substr($code, 0, 64) . "'");
        return true;
    }

    private function setResolvedLanguage(mixed $lng): void
    {
        if (!Js::truthy($lng) || $this->languages === null || $lng === 'cimode' || $lng === 'dev') {
            return;
        }
        foreach ($this->languages as $l) {
            if ($l === 'cimode' || $l === 'dev') {
                continue;
            }
            if ($this->store->hasLanguageSomeTranslations($l)) {
                $this->resolvedLanguage = $l;
                break;
            }
        }
        if (!Js::truthy($this->resolvedLanguage) && !in_array($lng, $this->languages, true)
            && $this->store->hasLanguageSomeTranslations($lng)) {
            $this->resolvedLanguage = $lng;
            array_unshift($this->languages, $lng);
        }
    }

    /**
     * @param array<mixed> $rest
     * @return array<string, mixed>
     */
    public static function overloadOptions(mixed $options, array $rest): array
    {
        if (is_array($options)) {
            return $options;
        }
        if ($options === null) {
            foreach ($rest as $r) {
                if (is_array($r)) {
                    return $r;
                }
            }
            return [];
        }
        $ret = ['defaultValue' => Js::rstr($options)];
        if ($rest !== [] && is_string($rest[0])) {
            $ret['tDescription'] = $rest[0];
        }
        foreach ($rest as $r) {
            if (is_array($r)) {
                return array_replace($ret, $r);
            }
        }
        return $ret;
    }
}
