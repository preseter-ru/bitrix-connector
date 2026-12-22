<?php
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
define('NO_AGENT_CHECK', true);
define('NO_AGENT_STATISTIC', true);
define('STOP_STATISTICS', true);
define('DisableEventsCheck', true);
define('PUBLIC_AJAX_MODE', true);

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Loader;
use Preseter\Connector\Router;

if (!Loader::includeModule('preseter.connector')) {
    header('Content-Type: application/json; charset=UTF-8');
    http_response_code(503);
    echo json_encode([
        'ok' => false,
        'code' => 'MODULE_NOT_INSTALLED',
        'error' => 'Module preseter.connector is not installed or disabled.',
    ], JSON_UNESCAPED_UNICODE);
    die();
}

Router::handleRequest();
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_after.php';
