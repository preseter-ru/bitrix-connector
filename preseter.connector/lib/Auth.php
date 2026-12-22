<?php
namespace Preseter\Connector;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

class Auth
{
    public static function extractTokenFromRequest(): string
    {
        // 1. Dedicated header (never stripped by Apache/FastCGI/LSAPI shared hostings)
        if (!empty($_SERVER['HTTP_X_PRESETER_KEY'])) {
            return trim((string) $_SERVER['HTTP_X_PRESETER_KEY']);
        }

        // 2. Standard Authorization: Bearer <token>
        $authHeader = '';
        if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
            $authHeader = (string) $_SERVER['HTTP_AUTHORIZATION'];
        } elseif (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $authHeader = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        } elseif (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (is_array($headers)) {
                foreach ($headers as $name => $val) {
                    $lower = strtolower((string) $name);
                    if ($lower === 'x-preseter-key' && trim((string) $val) !== '') {
                        return trim((string) $val);
                    }
                    if ($lower === 'authorization') {
                        $authHeader = (string) $val;
                    }
                }
            }
        }

        if ($authHeader !== '' && preg_match('/^\s*Bearer\s+(.+)\s*$/i', $authHeader, $m)) {
            return trim($m[1]);
        }

        return '';
    }

    /**
     * @return array{ok: bool, status: int, code?: string, error?: string}
     */
    public static function verify(): array
    {
        if (!Config::isEnabled()) {
            return [
                'ok' => false,
                'status' => 503,
                'code' => 'CONNECTOR_DISABLED',
                'error' => 'API коннектора отключено в настройках модуля 1С-Битрикс.',
            ];
        }

        $expected = Config::getApiKey();
        if ($expected === '') {
            return [
                'ok' => false,
                'status' => 503,
                'code' => 'API_KEY_NOT_CONFIGURED',
                'error' => 'API-ключ не настроен в модуле preseter.connector.',
            ];
        }

        $provided = self::extractTokenFromRequest();
        if ($provided === '') {
            return [
                'ok' => false,
                'status' => 401,
                'code' => 'UNAUTHORIZED',
                'error' => 'Не передан API-ключ (заголовок X-Preseter-Key или Authorization: Bearer).',
            ];
        }

        if (!hash_equals($expected, $provided)) {
            return [
                'ok' => false,
                'status' => 401,
                'code' => 'INVALID_API_KEY',
                'error' => 'Неверный API-ключ коннектора 1С-Битрикс.',
            ];
        }

        return ['ok' => true, 'status' => 200];
    }
}
