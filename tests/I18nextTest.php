<?php

declare(strict_types=1);

namespace I18next\Tests;

use I18next\Details;
use I18next\I18next;
use I18next\NestingException;
use PHPUnit\Framework\TestCase;

final class I18nextTest extends TestCase
{
    private const RESOURCES = [
        'en' => [
            'translation' => [
                'welcome' => 'Welcome, {{name}}!',
                'inbox' => [
                    'title' => 'Inbox',
                    'count_one' => '{{count}} message',
                    'count_other' => '{{count}} messages',
                    'count_zero' => 'No messages',
                ],
                'greeting' => 'Hi $t(user.name)',
                'user' => ['name' => '{{first}} {{last}}'],
                'role_admin' => 'Administrator',
                'role' => 'Member',
                'price' => 'Total: {{amount, money}}',
                'price_cached' => 'Total: {{amount, money2(currency: EUR)}}',
                'tags' => ['php', 'laravel'],
                'nested_html' => '<b>{{- html}}</b>',
            ],
            'mail' => ['subject' => 'Hello from {{app}}'],
        ],
        'de' => [
            'translation' => [
                'welcome' => 'Willkommen, {{name}}!',
                'inbox' => ['count_one' => '{{count}} Nachricht', 'count_other' => '{{count}} Nachrichten'],
            ],
        ],
        'ru' => [
            'translation' => [
                'inbox' => [
                    'count_one' => '{{count}} сообщение',
                    'count_few' => '{{count}} сообщения',
                    'count_many' => '{{count}} сообщений',
                    'count_other' => '{{count}} сообщения',
                ],
            ],
        ],
    ];

    private function i18n(): I18next
    {
        return new I18next(['lng' => 'en', 'fallbackLng' => 'en', 'ns' => ['translation', 'mail'], 'resources' => self::RESOURCES]);
    }

    public function testBasicLookupAndInterpolation(): void
    {
        $i18n = $this->i18n();
        $this->assertSame('Welcome, Ada!', $i18n->t('welcome', ['name' => 'Ada']));
        $this->assertSame('Welcome, &lt;b&gt;!', $i18n->t('welcome', ['name' => '<b>']));
        $this->assertSame('<b><i>x</i></b>', $i18n->t('nested_html', ['html' => '<i>x</i>']));
        $this->assertSame('Inbox', $i18n->t('inbox.title'));
        $this->assertSame('Hello from Shop', $i18n->t('mail:subject', ['app' => 'Shop']));
        $this->assertSame('Hello from Shop', $i18n->t('subject', ['ns' => 'mail', 'app' => 'Shop']));
    }

    public function testPluralsAndLanguages(): void
    {
        $i18n = $this->i18n();
        $this->assertSame('No messages', $i18n->t('inbox.count', ['count' => 0]));
        $this->assertSame('1 message', $i18n->t('inbox.count', ['count' => 1]));
        $this->assertSame('4 messages', $i18n->t('inbox.count', ['count' => 4]));
        $this->assertSame('4 Nachrichten', $i18n->t('inbox.count', ['count' => 4, 'lng' => 'de']));
        $this->assertSame('0 Nachrichten', $i18n->t('inbox.count', ['count' => 0, 'lng' => 'de-CH']));
        $this->assertSame('21 сообщение', $i18n->t('inbox.count', ['count' => 21, 'lng' => 'ru']));
        $this->assertSame('5 сообщений', $i18n->t('inbox.count', ['count' => 5, 'lng' => 'ru']));
        $this->assertSame('2.5 messages', $i18n->t('inbox.count', ['count' => 2.5]));
        $this->assertSame('3 messages', $i18n->t('inbox.count', ['count' => 3.0]));
    }

    public function testContextNestingAndDefaults(): void
    {
        $i18n = $this->i18n();
        $this->assertSame('Administrator', $i18n->t('role', ['context' => 'admin']));
        $this->assertSame('Member', $i18n->t('role', ['context' => 'guest']));
        $this->assertSame('Hi Ada Lovelace', $i18n->t('greeting', ['first' => 'Ada', 'last' => 'Lovelace']));
        $this->assertSame('Fallback text', $i18n->t('missing.key', 'Fallback text'));
        $this->assertSame('Hi Bo', $i18n->t('missing.key', ['defaultValue' => 'Hi {{name}}', 'name' => 'Bo']));
        $this->assertSame('missing.key', $i18n->t('missing.key'));
        $this->assertSame('Welcome, Ada!', $i18n->t(['nope', 'welcome'], ['name' => 'Ada']));
    }

    public function testObjectsAndArrays(): void
    {
        $i18n = $this->i18n();
        $this->assertSame(['php', 'laravel'], $i18n->t('tags', ['returnObjects' => true]));
        $this->assertSame('php, laravel', $i18n->t('tags', ['joinArrays' => ', ']));
        $this->assertSame('Inbox', $i18n->t('inbox', ['returnObjects' => true])['title']);
        $this->assertSame('inbox', $i18n->t('inbox'));
    }

    public function testChangeLanguageAndFallbacks(): void
    {
        $i18n = $this->i18n();
        $this->assertSame($i18n, $i18n->changeLanguage('de-AT'));
        $this->assertSame('de-AT', $i18n->language);
        $this->assertSame(['de-AT', 'de', 'en'], $i18n->languages);
        $this->assertSame('de', $i18n->resolvedLanguage);
        $this->assertSame('Willkommen, Ada!', $i18n->t('welcome', ['name' => 'Ada']));
        $this->assertSame('Inbox', $i18n->t('inbox.title'));
    }

    public function testFixedT(): void
    {
        $i18n = $this->i18n();
        $de = $i18n->getFixedT('de');
        $this->assertSame('Willkommen, Bo!', $de('welcome', ['name' => 'Bo']));
        $inbox = $i18n->getFixedT('ru', null, 'inbox');
        $this->assertSame('3 сообщения', $inbox('count', ['count' => 3]));
        $mail = $i18n->getFixedT(null, 'mail');
        $this->assertSame('Hello from X', $mail->t('subject', ['app' => 'X']));
    }

    public function testExists(): void
    {
        $i18n = $this->i18n();
        $this->assertTrue($i18n->exists('welcome'));
        $this->assertTrue($i18n->exists('mail:subject'));
        $this->assertFalse($i18n->exists('nope'));
        $this->assertTrue($i18n->exists('inbox.count', ['count' => 3]));
    }

    public function testFormatters(): void
    {
        $i18n = $this->i18n();
        $i18n->addFormatter('money', fn ($value, $lng, $o) => sprintf('$%.2f (%s, %s)', $value, $lng, $o['interpolationkey']));
        $this->assertSame('Total: $5.00 (en, amount)', $i18n->t('price', ['amount' => 5]));
        $factories = [];
        $i18n->addCachedFormatter('money2', function ($lng, $options) use (&$factories) {
            $factories[] = $lng;
            return fn ($value) => "{$options['currency']} $value $lng";
        });
        $this->assertSame('Total: EUR 3 en', $i18n->t('price_cached', ['amount' => 3]));
        $this->assertSame('Total: EUR 4 en', $i18n->t('price_cached', ['amount' => 4]));
        $this->assertSame(['en'], $factories);
    }

    public function testUnknownFormatterLeavesValue(): void
    {
        $this->assertSame('Total: 7', $this->i18n()->t('price', ['amount' => 7]));
    }

    public function testPostProcessors(): void
    {
        $i18n = $this->i18n();
        $i18n->addPostProcessor('shout', fn ($value) => strtoupper($value));
        $this->assertSame('WELCOME, ADA!', $i18n->t('welcome', ['name' => 'Ada', 'postProcess' => 'shout']));
        $i18n->use(new class () {
            public string $name = 'brackets';

            public function process(mixed $value): string
            {
                return "[$value]";
            }
        });
        $this->assertSame('[Inbox]', $i18n->t('inbox.title', ['postProcess' => ['brackets']]));
    }

    public function testMissingKeyHandlerAndEvents(): void
    {
        $seen = [];
        $events = [];
        $i18n = new I18next([
            'lng' => 'de',
            'fallbackLng' => 'en',
            'resources' => self::RESOURCES,
            'saveMissing' => true,
            'missingKeyHandler' => function ($lngs, $ns, $key, $fallback) use (&$seen) {
                $seen[] = [$lngs, $ns, $key, $fallback];
            },
        ]);
        $i18n->on('missingKey', function ($lngs, $ns, $key) use (&$events) {
            $events[] = [$lngs, $key];
        });
        $i18n->on('languageChanged', function ($lng) use (&$events) {
            $events[] = ['lng', $lng];
        });
        $i18n->t('new.key', ['defaultValue' => 'New']);
        $i18n->changeLanguage('en');
        $this->assertSame([[['en'], 'translation', 'new.key', 'New']], $seen);
        $this->assertSame([[['en'], 'new.key'], ['lng', 'en']], $events);
    }

    public function testSaveMissingWithoutHandlerAddsToStore(): void
    {
        $i18n = new I18next(['lng' => 'en', 'resources' => ['en' => ['translation' => ['x' => 'y']]], 'saveMissing' => true]);
        $this->assertSame('Fresh', $i18n->t('fresh', ['defaultValue' => 'Fresh']));
        $this->assertSame('Fresh', $i18n->getResource('en', 'translation', 'fresh'));
    }

    public function testReturnDetails(): void
    {
        $details = $this->i18n()->t('inbox.count', ['count' => 2, 'lng' => 'de', 'returnDetails' => true]);
        $this->assertInstanceOf(Details::class, $details);
        $this->assertSame('2 Nachrichten', $details->res);
        $this->assertSame('de', $details->usedLng);
        $this->assertSame('inbox.count_other', $details->exactUsedKey);
        $this->assertSame(['count' => 2], $details->usedParams);
    }

    public function testResourcesApi(): void
    {
        $i18n = $this->i18n();
        $i18n->addResource('en', 'translation', 'added.key', 'Added');
        $i18n->addResources('en', 'translation', ['bulk' => 'Bulk {{x}}']);
        $i18n->addResourceBundle('fr', 'translation', ['welcome' => 'Bienvenue, {{name}} !'], true, true);
        $this->assertSame('Added', $i18n->t('added.key'));
        $this->assertSame('Bulk 1', $i18n->t('bulk', ['x' => 1]));
        $this->assertSame('Bienvenue, Zoé !', $i18n->t('welcome', ['lng' => 'fr', 'name' => 'Zoé']));
        $this->assertTrue($i18n->hasResourceBundle('fr', 'translation'));
        $this->assertSame(['welcome' => 'Bienvenue, {{name}} !'], $i18n->getResourceBundle('fr', 'translation'));
        $i18n->removeResourceBundle('fr', 'translation');
        $this->assertFalse($i18n->hasResourceBundle('fr', 'translation'));
    }

    public function testLoadDirectory(): void
    {
        $dir = sys_get_temp_dir() . '/i18next-php-' . bin2hex(random_bytes(4));
        mkdir("$dir/es", 0777, true);
        file_put_contents("$dir/es/translation.json", json_encode(['welcome' => '¡Hola, {{name}}!']));
        file_put_contents("$dir/es/common.json", json_encode(['ok' => 'Vale']));
        file_put_contents("$dir/en.json", '{"a":"A"}');
        try {
            $i18n = (new I18next(['lng' => 'es', 'fallbackLng' => 'en', 'resources' => self::RESOURCES]))->loadDirectory($dir);
            $this->assertSame('¡Hola, Eva!', $i18n->t('welcome', ['name' => 'Eva']));
            $this->assertSame('Vale', $i18n->t('common:ok'));
            $this->assertSame('Inbox', $i18n->t('inbox.title'));
            $this->assertSame(['es' => ['common' => ['ok' => 'Vale'], 'translation' => ['welcome' => '¡Hola, {{name}}!']]], I18next::readDirectory($dir));
            $this->assertSame(['en' => ['translation' => ['a' => 'A']]], I18next::readDirectory($dir, '{{lng}}.json'));
        } finally {
            unlink("$dir/es/translation.json");
            unlink("$dir/es/common.json");
            unlink("$dir/en.json");
            rmdir("$dir/es");
            rmdir($dir);
        }
    }

    public function testInterpolationOptions(): void
    {
        $a = new I18next(['lng' => 'en', 'keySeparator' => false, 'resources' => ['en' => ['translation' => ['a.b' => 'flat']]]]);
        $this->assertSame('flat', $a->t('a.b'));
        $c = new I18next([
            'lng' => 'en',
            'interpolation' => ['escapeValue' => false, 'defaultVariables' => ['app' => 'Shop']],
            'resources' => ['en' => ['translation' => ['x' => '{{name}} @ {{app}}']]],
        ]);
        $this->assertSame('<b> @ Shop', $c->t('x', ['name' => '<b>']));
        $d = new I18next(['lng' => 'en', 'resources' => ['en' => ['translation' => ['x' => '{{user_name}} / {{order.total_price}}']]]]);
        $this->assertSame('Ann / 9', $d->t('x', ['user_name' => 'Ann', 'order' => ['total_price' => 9]]));
    }

    public function testDir(): void
    {
        $i18n = $this->i18n();
        $this->assertSame('rtl', $i18n->dir('ar'));
        $this->assertSame('rtl', $i18n->dir('he-IL'));
        $this->assertSame('ltr', $i18n->dir('de'));
        $this->assertSame('ltr', $i18n->dir('uz-Latn'));
        $this->assertSame('rtl', $i18n->dir('ur'));
        $this->assertSame('ltr', $i18n->dir());
    }

    public function testCloneInstance(): void
    {
        $i18n = $this->i18n();
        $clone = $i18n->cloneInstance(['lng' => 'de']);
        $this->assertSame('de', $clone->language);
        $this->assertSame('en', $i18n->language);
        $this->assertSame('Willkommen, A!', $clone->t('welcome', ['name' => 'A']));
        $clone->addResource('de', 'translation', 'shared', 'shared store');
        $this->assertSame('shared store', $i18n->t('shared', ['lng' => 'de']));
        $forked = $i18n->cloneInstance(['forkResourceStore' => true]);
        $forked->addResource('en', 'translation', 'only_fork', 'fork');
        $this->assertSame('only_fork', $i18n->t('only_fork'));
        $this->assertSame('fork', $forked->t('only_fork'));
    }

    public function testCimode(): void
    {
        $i18n = new I18next(['lng' => 'cimode', 'resources' => self::RESOURCES]);
        $this->assertSame('welcome', $i18n->t('welcome', ['name' => 'x']));
    }

    public function testNestingLoop(): void
    {
        $i18n = new I18next(['lng' => 'en', 'resources' => ['en' => ['translation' => ['a' => '$t(b)', 'b' => '$t(a)']]]]);
        $this->assertSame('', $i18n->t('a')); // i18next stops a direct loop and inserts nothing
        $this->expectException(NestingException::class);
        $i18n->t('a', ['context' => 'x']);
    }

    public function testDebugLogging(): void
    {
        $lines = [];
        $i18n = new I18next([
            'lng' => 'en',
            'debug' => true,
            'logger' => function (string $level, string $message) use (&$lines): void {
                $lines[] = "$level $message";
            },
            'resources' => ['en' => ['translation' => ['x' => 'Hi']]],
        ]);
        $i18n->t('nope');
        $this->assertNotEmpty(array_filter($lines, fn ($l) => str_contains($l, 'missingKey')));
    }

    public function testVersionAndCreateInstance(): void
    {
        $this->assertSame('27.2.15', I18next::I18NEXT_VERSION);
        $this->assertSame('en', I18next::createInstance(['lng' => 'en'])->language);
    }
}
