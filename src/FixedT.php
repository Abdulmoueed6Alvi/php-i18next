<?php

declare(strict_types=1);

namespace I18next;

/** What I18next::getFixedT() returns: call it like t(). */
final class FixedT
{
    public mixed $lng = null;
    public mixed $lngs = null;

    public function __construct(private I18next $instance, mixed $lng, public mixed $ns, public mixed $keyPrefix)
    {
        if (is_string($lng)) {
            $this->lng = $lng;
        } else {
            $this->lngs = $lng;
        }
    }

    public function __invoke(mixed $key, mixed $options = null, mixed ...$rest): mixed
    {
        $opt = I18next::overloadOptions($options, $rest);
        // Like i18next, these keys are always set (null when there is no value).
        if (!Js::truthy($opt['lng'] ?? null)) {
            $opt['lng'] = $this->lng;
        }
        if (!Js::truthy($opt['lngs'] ?? null)) {
            $opt['lngs'] = $this->lngs;
        }
        if (!Js::truthy($opt['ns'] ?? null)) {
            $opt['ns'] = $this->ns;
        }
        if (($opt['keyPrefix'] ?? null) !== '') {
            $opt['keyPrefix'] = Js::truthy($opt['keyPrefix'] ?? null) ? $opt['keyPrefix']
                : (Js::truthy($this->keyPrefix) ? $this->keyPrefix : $this->keyPrefix);
        }
        $prefix = $opt['keyPrefix'] ?? null;
        $ks = $this->instance->options['keySeparator'] ?? null;
        $sep = Js::truthy($ks) ? Js::rstr($ks) : '.';
        if (Js::truthy($prefix) && is_array($key)) {
            $resultKey = array_map(static fn ($k) => Js::rstr($prefix) . $sep . Js::rstr($k), $key);
        } else {
            $resultKey = Js::truthy($prefix) ? Js::rstr($prefix) . $sep . Js::rstr($key) : $key;
        }
        return $this->instance->t($resultKey, $opt);
    }

    public function t(mixed $key, mixed $options = null, mixed ...$rest): mixed
    {
        return $this(...func_get_args());
    }
}
