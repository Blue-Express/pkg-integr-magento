<?php

$autoloaders = [__DIR__ . '/../vendor/autoload.php', __DIR__ . '/../../../../../vendor/autoload.php'];
foreach ($autoloaders as $autoload) {
    if (is_file($autoload)) {
        require_once $autoload;
        break;
    }
}

if (!interface_exists(\Magento\Framework\App\ProductMetadataInterface::class)) {
    require_once __DIR__ . '/Stubs/magento.php';
}

require_once __DIR__ . '/Support/Support.php';
