<?php

// The same locales/<lng>/translation.json files a React or Vue app loads with
// i18next, read on the PHP side (for example in a Laravel mailable, a queued
// job or a Symfony controller).
//
//   php examples/shared-locales.php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use I18next\I18next;

$i18n = new I18next(['lng' => 'en', 'fallbackLng' => 'en']);
$i18n->loadDirectory(__DIR__ . '/locales');

echo $i18n->t('welcome', ['name' => 'Ada']), "\n";
echo $i18n->t('cart.items', ['count' => 0]), "\n";
echo $i18n->t('cart.items', ['count' => 3]), "\n";
echo $i18n->t('order.shipped', ['id' => 1042, 'context' => 'express']), "\n";
echo $i18n->t('footer'), "\n";

// One translator per request or job keeps the language out of shared state.
$de = $i18n->getFixedT('de');
echo $de('welcome', ['name' => 'Jonas']), "\n";
echo $de('cart.items', ['count' => 1]), "\n";
echo $de('footer'), "\n"; // falls back to English

$ur = $i18n->getFixedT('ur');
echo $ur('cart.items', ['count' => 2]), ' (', $i18n->dir('ur'), ")\n";
