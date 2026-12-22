<?php
namespace Preseter\Connector;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

class Router
{
    public static function handleRequest(): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('X-Content-Type-Options: nosniff');
        header('X-Preseter-Connector: ' . Config::PROTOCOL_VERSION);

        $auth = Auth::verify();
        if (!$auth['ok']) {
            self::sendJson([
                'ok' => false,
                'code' => $auth['code'] ?? 'UNAUTHORIZED',
                'error' => $auth['error'] ?? (Loc::getMessage('PRESETER_ROUTER_AUTH_ERROR') ?: 'Authorization failed.'),
            ], (int) ($auth['status'] ?? 401));
            return;
        }

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $action = trim((string) ($_GET['action'] ?? $_POST['action'] ?? 'capabilities'));

        try {
            if ($action === 'capabilities' || $action === 'ping') {
                if ($method !== 'GET' && $method !== 'POST') {
                    self::sendJson(['ok' => false, 'code' => 'METHOD_NOT_ALLOWED', 'error' => Loc::getMessage('PRESETER_ROUTER_METHOD_NOT_ALLOWED') ?: 'Method not allowed.'], 405);
                    return;
                }
                $caps = Discovery::collectCapabilities();
                self::sendJson([
                    'ok' => true,
                    'capabilities' => $caps,
                ], 200);
                return;
            }

            if ($action === 'items') {
                if ($method !== 'GET') {
                    self::sendJson(['ok' => false, 'code' => 'METHOD_NOT_ALLOWED', 'error' => Loc::getMessage('PRESETER_ROUTER_ITEMS_GET_ONLY') ?: 'GET required for action=items.'], 405);
                    return;
                }
                $res = CatalogReader::listItems($_GET);
                $status = (int) ($res['status'] ?? ($res['ok'] ? 200 : 400));
                unset($res['status']);
                self::sendJson($res, $status);
                return;
            }

            if ($action === 'upload') {
                if ($method !== 'POST') {
                    self::sendJson(['ok' => false, 'code' => 'METHOD_NOT_ALLOWED', 'error' => Loc::getMessage('PRESETER_ROUTER_UPLOAD_POST_ONLY') ?: 'POST required for action=upload.'], 405);
                    return;
                }

                $params = $_POST;
                $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
                if (strpos($contentType, 'application/json') !== false) {
                    $maxJsonBody = (int) ceil(Config::getMaxUploadBytes() * 1.4) + 65536;
                    $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
                    if ($contentLength > $maxJsonBody) {
                        self::sendJson(['ok' => false, 'code' => 'PAYLOAD_TOO_LARGE', 'error' => Loc::getMessage('PRESETER_ROUTER_PAYLOAD_TOO_LARGE') ?: 'Payload too large.'], 413);
                        return;
                    }
                    $rawBody = file_get_contents('php://input', false, null, 0, $maxJsonBody + 1);
                    if (is_string($rawBody) && strlen($rawBody) > $maxJsonBody) {
                        self::sendJson(['ok' => false, 'code' => 'PAYLOAD_TOO_LARGE', 'error' => Loc::getMessage('PRESETER_ROUTER_PAYLOAD_TOO_LARGE') ?: 'Payload too large.'], 413);
                        return;
                    }
                    if (is_string($rawBody) && trim($rawBody) !== '') {
                        $decoded = json_decode($rawBody, true);
                        if (is_array($decoded)) {
                            $params = array_merge($params, $decoded);
                        }
                    }
                }

                $fileEntry = isset($_FILES['file']) && is_array($_FILES['file']) ? $_FILES['file'] : null;
                $res = ImageWriter::handleUpload($params, $fileEntry);
                $status = (int) ($res['status'] ?? ($res['ok'] ? 200 : 400));
                unset($res['status']);
                self::sendJson($res, $status);
                return;
            }

            self::sendJson([
                'ok' => false,
                'code' => 'UNKNOWN_ACTION',
                'error' => Loc::getMessage('PRESETER_ROUTER_UNKNOWN_ACTION', ['#ACTION#' => $action]) ?: ('Unknown action: ' . $action),
            ], 404);
        } catch (\Throwable $e) {
            self::sendJson([
                'ok' => false,
                'code' => 'INTERNAL_ERROR',
                'error' => Loc::getMessage('PRESETER_ROUTER_INTERNAL_ERROR') ?: 'Internal connector error.',
            ], 500);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function sendJson(array $payload, int $statusCode): void
    {
        http_response_code($statusCode);
        $utf8Payload = Encoding::toUtf8($payload);
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
            $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
        }
        $encoded = json_encode($utf8Payload, $flags);
        echo is_string($encoded) ? $encoded : '{"ok":false,"code":"JSON_ENCODE_ERROR","error":"Failed to encode response."}';
    }
}
