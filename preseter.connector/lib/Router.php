<?php
namespace Preseter\Connector;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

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
                'error' => $auth['error'] ?? 'Ошибка авторизации.',
            ], (int) ($auth['status'] ?? 401));
            return;
        }

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $action = trim((string) ($_GET['action'] ?? $_POST['action'] ?? 'capabilities'));

        try {
            if ($action === 'capabilities' || $action === 'ping') {
                if ($method !== 'GET' && $method !== 'POST') {
                    self::sendJson(['ok' => false, 'code' => 'METHOD_NOT_ALLOWED', 'error' => 'Метод не поддерживается.'], 405);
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
                    self::sendJson(['ok' => false, 'code' => 'METHOD_NOT_ALLOWED', 'error' => 'Для action=items требуется GET.'], 405);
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
                    self::sendJson(['ok' => false, 'code' => 'METHOD_NOT_ALLOWED', 'error' => 'Для action=upload требуется POST.'], 405);
                    return;
                }

                $params = $_POST;
                $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
                if (strpos($contentType, 'application/json') !== false) {
                    $maxJsonBody = (int) ceil(Config::getMaxUploadBytes() * 1.4) + 65536;
                    $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
                    if ($contentLength > $maxJsonBody) {
                        self::sendJson(['ok' => false, 'code' => 'PAYLOAD_TOO_LARGE', 'error' => 'Размер запроса превышает допустимый лимит.'], 413);
                        return;
                    }
                    $rawBody = file_get_contents('php://input', false, null, 0, $maxJsonBody + 1);
                    if (is_string($rawBody) && strlen($rawBody) > $maxJsonBody) {
                        self::sendJson(['ok' => false, 'code' => 'PAYLOAD_TOO_LARGE', 'error' => 'Размер запроса превышает допустимый лимит.'], 413);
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
                'error' => 'Неизвестное действие: ' . $action,
            ], 404);
        } catch (\Throwable $e) {
            self::sendJson([
                'ok' => false,
                'code' => 'INTERNAL_ERROR',
                'error' => 'Внутренняя ошибка коннектора при обработке запроса.',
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
        echo json_encode($utf8Payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
