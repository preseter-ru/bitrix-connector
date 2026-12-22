<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

use Bitrix\Main\Loader;

Loader::registerAutoLoadClasses(
    'preseter.connector',
    [
        'Preseter\\Connector\\Config' => 'lib/Config.php',
        'Preseter\\Connector\\Encoding' => 'lib/Encoding.php',
        'Preseter\\Connector\\Auth' => 'lib/Auth.php',
        'Preseter\\Connector\\Discovery' => 'lib/Discovery.php',
        'Preseter\\Connector\\CatalogReader' => 'lib/CatalogReader.php',
        'Preseter\\Connector\\ImageWriter' => 'lib/ImageWriter.php',
        'Preseter\\Connector\\Router' => 'lib/Router.php',
    ]
);
