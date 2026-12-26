<?php

use Isolated\Symfony\Component\Finder\Finder;

return [
    'prefix' => 'OpotopoSellerApiVendor',
    'finders' => [
        Finder::create()->files()->in(__DIR__.'/vendor')->notPath(['#^opotopo/seller-api/vendor/#', '#(^|/)tests/#'])->name(['*.php', 'composer.json', 'installed.json', 'LICENSE']),
        Finder::create()->files()->in(__DIR__.'/vendor/opotopo/seller-api/assets'),
        Finder::create()->files()->in(__DIR__)->depth(0)->name('composer.json'),
    ],
];
