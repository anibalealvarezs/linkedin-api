<?php

declare(strict_types=1);

$localAutoload = __DIR__ . '/../vendor/autoload.php';
if (file_exists($localAutoload)) {
    require_once $localAutoload;
    return;
}

// Workspace fallback when vendor/ has not been installed locally yet
$fallbackAutoloads = [
    __DIR__ . '/../../linkedin-hub-driver/vendor/autoload.php',
    __DIR__ . '/../../api-client-skeleton/vendor/autoload.php',
];

foreach ($fallbackAutoloads as $autoload) {
    if (file_exists($autoload)) {
        $loader = require $autoload;
        $loader->addPsr4('Anibalealvarezs\\LinkedInApi\\', __DIR__ . '/../src/');
        $loader->addPsr4('Anibalealvarezs\\LinkedInApi\\Tests\\', __DIR__ . '/');
        return;
    }
}
