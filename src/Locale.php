<?php

declare(strict_types=1);

namespace I18next;

/**
 * What i18next gets from Intl.getCanonicalLocales: a check that a language
 * tag is well formed, canonical letter case, and the common language and
 * region aliases.
 */
final class Locale
{
    /** @var array<string, mixed>|null */
    private static ?array $data = null;

    /**
     * The bundled CLDR plural rules and alias tables.
     *
     * @return array<string, mixed>
     */
    public static function data(): array
    {
        if (self::$data === null) {
            $text = (string) file_get_contents(__DIR__ . '/data/plurals.json');
            self::$data = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        }
        return self::$data;
    }

    /** Intl.getCanonicalLocales(tag)[0]; throws InvalidLocaleException where Intl would throw. */
    public static function canonicalize(mixed $tag): string
    {
        if (!is_string($tag) || $tag === '') {
            throw new InvalidLocaleException('invalid language tag: ' . var_export($tag, true));
        }
        $parts = explode('-', $tag);
        $language = array_shift($parts);
        if (preg_match('/\A(?:[a-z]{2,3}|[a-z]{5,8})\z/i', $language) !== 1) {
            throw new InvalidLocaleException("invalid language tag: '$tag'");
        }
        $language = strtolower($language);
        $script = $region = null;
        if ($parts !== [] && preg_match('/\A[a-z]{4}\z/i', $parts[0]) === 1) {
            $script = ucfirst(strtolower(array_shift($parts)));
        }
        if ($parts !== [] && preg_match('/\A(?:[a-z]{2}|[0-9]{3})\z/i', $parts[0]) === 1) {
            $region = strtoupper(array_shift($parts));
        }
        $variants = [];
        while ($parts !== [] && preg_match('/\A(?:[a-z0-9]{5,8}|[0-9][a-z0-9]{3})\z/i', $parts[0]) === 1) {
            $variants[] = strtolower(array_shift($parts));
        }
        if (count(array_unique($variants)) !== count($variants)) {
            throw new InvalidLocaleException("duplicate variant in '$tag'");
        }
        $extensions = self::parseExtensions($parts, $tag);

        $data = self::data();
        $aliasTo = $data['languageAliases'][$language] ?? null;
        if (is_string($aliasTo) && $aliasTo !== '') {
            $aliasParts = explode('-', $aliasTo);
            $language = array_shift($aliasParts);
            foreach ($aliasParts as $p) {
                if (preg_match('/\A[a-z]{4}\z/i', $p) === 1) {
                    $script = $script ?: $p;
                } elseif (preg_match('/\A(?:[a-z]{2}|[0-9]{3})\z/i', $p) === 1) {
                    $region = $region ?: $p;
                }
            }
        }
        if ($region !== null && $region !== '') {
            $region = $data['regionAliases'][$region] ?? $region;
        }
        sort($variants, SORT_STRING);
        $out = array_filter([$language, $script, $region, ...$variants, ...$extensions], static fn ($p) => $p !== null && $p !== '');
        return implode('-', $out);
    }

    /**
     * @param list<string> $parts
     * @return list<string>
     */
    private static function parseExtensions(array $parts, string $tag): array
    {
        $out = [];
        $seen = [];
        while ($parts !== []) {
            $singleton = array_shift($parts);
            if (strtolower($singleton) === 'x') {
                if ($parts === []) {
                    throw new InvalidLocaleException("invalid private use in '$tag'");
                }
                foreach ($parts as $p) {
                    if (preg_match('/\A[a-z0-9]{1,8}\z/i', $p) !== 1) {
                        throw new InvalidLocaleException("invalid private use in '$tag'");
                    }
                }
                $out[] = 'x';
                $out[] = strtolower(implode('-', $parts));
                break;
            }
            if (preg_match('/\A[0-9a-wy-z]\z/i', $singleton) !== 1) {
                throw new InvalidLocaleException("invalid language tag: '$tag'");
            }
            $singleton = strtolower($singleton);
            if (in_array($singleton, $seen, true)) {
                throw new InvalidLocaleException("duplicate extension in '$tag'");
            }
            $seen[] = $singleton;
            $body = [];
            while ($parts !== [] && preg_match('/\A[a-z0-9]{2,8}\z/i', $parts[0]) === 1) {
                $body[] = strtolower(array_shift($parts));
            }
            if ($body === []) {
                throw new InvalidLocaleException("empty extension in '$tag'");
            }
            $out[] = implode('-', [$singleton, ...$body]);
        }
        return $out;
    }

    public static function isValid(mixed $tag): bool
    {
        try {
            self::canonicalize($tag);
            return true;
        } catch (InvalidLocaleException) {
            return false;
        }
    }
}
