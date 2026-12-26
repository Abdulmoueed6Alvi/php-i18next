<?php

declare(strict_types=1);

namespace I18next;

/**
 * Holds the translations: $data[lng][ns] = nested array of strings.
 */
final class ResourceStore extends EventEmitter
{
    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $options
     */
    public function __construct(public array $data, public array &$options)
    {
        if (!array_key_exists('keySeparator', $this->options)) {
            $this->options['keySeparator'] = '.';
        }
        if (!array_key_exists('ignoreJSONStructure', $this->options)) {
            $this->options['ignoreJSONStructure'] = true;
        }
    }

    public function addNamespaces(string $ns): void
    {
        if (!in_array($ns, $this->options['ns'], true)) {
            $this->options['ns'][] = $ns;
        }
    }

    public function removeNamespaces(string $ns): void
    {
        $i = array_search($ns, $this->options['ns'], true);
        if ($i !== false) {
            array_splice($this->options['ns'], $i, 1);
        }
    }

    /** @param array<string, mixed> $options */
    public function getResource(mixed $lng, mixed $ns, mixed $key = null, array $options = []): mixed
    {
        $keySeparator = array_key_exists('keySeparator', $options) ? $options['keySeparator'] : $this->options['keySeparator'];
        $ignoreJson = array_key_exists('ignoreJSONStructure', $options) ? $options['ignoreJSONStructure'] : $this->options['ignoreJSONStructure'];
        $path = [Js::rstr($lng), Js::rstr($ns)];
        if (Js::truthy($key)) {
            if (Js::isList($key)) {
                foreach ($key as $k) {
                    $path[] = Js::rstr($k);
                }
            } elseif (is_string($key) && Js::truthy($keySeparator)) {
                array_push($path, ...explode(Js::rstr($keySeparator), $key));
            } else {
                $path[] = Js::rstr($key);
            }
        }
        $result = Utils::getPath($this->data, $path);
        if (!Js::isNullish($result) || !Js::truthy($ignoreJson) || !is_string($key)) {
            return $result;
        }
        $bundle = Js::get(Js::get($this->data, Js::rstr($lng)), Js::rstr($ns));
        return Utils::deepFind($bundle instanceof Undefined ? null : $bundle, $key, $keySeparator);
    }

    /** @param array<string, mixed>|null $options */
    public function addResource(string $lng, string $ns, string $key, mixed $value, ?array $options = null): void
    {
        $options ??= ['silent' => false];
        $keySeparator = array_key_exists('keySeparator', $options) ? $options['keySeparator'] : $this->options['keySeparator'];
        $path = [$lng, $ns];
        if ($key !== '') {
            if (Js::truthy($keySeparator)) {
                array_push($path, ...explode(Js::rstr($keySeparator), $key));
            } else {
                $path[] = $key;
            }
        }
        $this->addNamespaces($ns);
        Utils::setPath($this->data, $path, $value);
        if (!Js::truthy($options['silent'] ?? false)) {
            $this->emit('added', $lng, $ns, $key, $value);
        }
    }

    /**
     * @param array<string, mixed> $resources
     * @param array<string, mixed>|null $options
     */
    public function addResources(string $lng, string $ns, array $resources, ?array $options = null): void
    {
        $options ??= ['silent' => false];
        foreach ($resources as $k => $v) {
            if ((string) $k === '__proto__' || (string) $k === 'constructor') {
                continue;
            }
            $this->addResource($lng, $ns, (string) $k, $v, ['silent' => true]);
        }
        if (!Js::truthy($options['silent'] ?? false)) {
            $this->emit('added', $lng, $ns, $resources);
        }
    }

    /** @param array<string, mixed> $options */
    public function addResourceBundle(string $lng, string $ns, mixed $resources, bool $deep = false, bool $overwrite = false, array $options = []): void
    {
        $path = [$lng, $ns];
        $this->addNamespaces($ns);
        $pack = Utils::getPath($this->data, $path);
        if (!Js::truthy($pack) || !is_array($pack)) {
            $pack = [];
        }
        $resources = is_array($resources) ? $resources : [];
        if ($deep) {
            Utils::deepExtend($pack, $resources, $overwrite);
        } else {
            $pack = array_replace($pack, $resources);
        }
        Utils::setPath($this->data, $path, $pack);
        if (!Js::truthy($options['silent'] ?? false)) {
            $this->emit('added', $lng, $ns, $resources);
        }
    }

    public function removeResourceBundle(string $lng, string $ns): void
    {
        if ($this->hasResourceBundle($lng, $ns) && is_array($this->data[$lng] ?? null)) {
            unset($this->data[$lng][$ns]);
        }
        $this->removeNamespaces($ns);
        $this->emit('removed', $lng, $ns);
    }

    public function hasResourceBundle(string $lng, string $ns): bool
    {
        return !($this->getResource($lng, $ns) instanceof Undefined);
    }

    public function getResourceBundle(string $lng, mixed $ns = null): mixed
    {
        $ns = Js::truthy($ns) ? $ns : ($this->options['defaultNS'] ?? null);
        if (is_array($ns)) {
            $ns = $ns[0] ?? null;
        }
        return $this->getResource($lng, $ns);
    }

    public function getDataByLanguage(mixed $lng): mixed
    {
        $v = Js::get($this->data, Js::rstr($lng));
        return $v instanceof Undefined ? null : $v;
    }

    public function hasLanguageSomeTranslations(mixed $lng): bool
    {
        $data = Js::truthy($lng) ? $this->getDataByLanguage(Js::rstr($lng)) : null;
        if (!Js::isDict($data)) {
            return false;
        }
        foreach ($data as $bundle) {
            if (Js::truthy($bundle) && !(is_array($bundle) && $bundle === []) && !(is_string($bundle) && $bundle === '')) {
                return true;
            }
        }
        return false;
    }
}
