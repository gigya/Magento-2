<?php

use Magento\Framework\Code\Generator\Io;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\TestFramework\Unit\Autoloader\FactoryGenerator;
use Magento\Framework\TestFramework\Unit\Autoloader\GeneratedClassesAutoloader;

$vendorPath = getenv('MAGENTO_VENDOR_PATH') ?: dirname(__DIR__, 2) . '/vendor';
$loader = require $vendorPath . '/autoload.php';
$loader->addPsr4('Gigya\\GigyaIM\\', dirname(__DIR__, 2) . '/');
require_once $vendorPath . '/magento/framework/registration.php';

$generatedAutoloader = new GeneratedClassesAutoloader(
    [new FactoryGenerator()],
    new Io(new File(), sys_get_temp_dir() . '/gigya-im-unit-' . getmypid())
);
spl_autoload_register([$generatedAutoloader, 'load']);
