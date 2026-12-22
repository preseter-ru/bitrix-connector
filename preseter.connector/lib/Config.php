<?php
namespace Preseter\Connector;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

use Bitrix\Main\Config\Option;

class Config
{
    public const MODULE_ID = 'preseter.connector';
    public const PROTOCOL_VERSION = '1.0';

    public static function getModuleVersion(): string
    {
        $arModuleVersion = [];
        $versionFile = dirname(__DIR__) . '/install/version.php';
        if (is_file($versionFile)) {
            include $versionFile;
        }
        return (string) ($arModuleVersion['VERSION'] ?? '1.0.0');
    }

    public static function isEnabled(): bool
    {
        return Option::get(self::MODULE_ID, 'enabled', 'Y') === 'Y';
    }

    public static function getApiKey(): string
    {
        return trim((string) Option::get(self::MODULE_ID, 'api_key', ''));
    }

    public static function regenerateApiKey(): string
    {
        try {
            $key = 'psbx_' . bin2hex(random_bytes(24));
        } catch (\Throwable $e) {
            $key = 'psbx_' . hash('sha256', uniqid('', true) . microtime(true) . mt_rand());
        }
        Option::set(self::MODULE_ID, 'api_key', $key);
        return $key;
    }

    public static function isAllowAllIblocks(): bool
    {
        return Option::get(self::MODULE_ID, 'allow_all_iblocks', 'Y') === 'Y';
    }

    /**
     * @return int[]
     */
    public static function getAllowedIblockIds(): array
    {
        $raw = trim((string) Option::get(self::MODULE_ID, 'allowed_iblocks', ''));
        if ($raw === '') {
            return [];
        }
        $ids = [];
        foreach (explode(',', $raw) as $part) {
            $id = (int) trim($part);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return array_values(array_unique($ids));
    }

    public static function isIblockAllowed(int $iblockId): bool
    {
        if ($iblockId <= 0) {
            return false;
        }
        if (self::isAllowAllIblocks()) {
            return true;
        }
        return in_array($iblockId, self::getAllowedIblockIds(), true);
    }

    public static function isSectionsAllowed(): bool
    {
        return Option::get(self::MODULE_ID, 'allow_sections', 'Y') === 'Y';
    }

    public static function isHlBlocksAllowed(): bool
    {
        return Option::get(self::MODULE_ID, 'allow_hlblocks', 'Y') === 'Y';
    }

    /**
     * @return int[]
     */
    public static function getAllowedHlBlockIds(): array
    {
        $raw = trim((string) Option::get(self::MODULE_ID, 'allowed_hlblocks', ''));
        if ($raw === '') {
            return [];
        }
        $ids = [];
        foreach (explode(',', $raw) as $part) {
            $id = (int) trim($part);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return array_values(array_unique($ids));
    }

    public static function isHlBlockAllowed(int $hlBlockId): bool
    {
        if ($hlBlockId <= 0 || !self::isHlBlocksAllowed()) {
            return false;
        }
        $allowed = self::getAllowedHlBlockIds();
        if (empty($allowed)) {
            return true;
        }
        return in_array($hlBlockId, $allowed, true);
    }

    public static function getMaxUploadBytes(): int
    {
        $mb = (int) Option::get(self::MODULE_ID, 'max_upload_mb', '25');
        if ($mb < 1) {
            $mb = 1;
        } elseif ($mb > 100) {
            $mb = 100;
        }
        return $mb * 1024 * 1024;
    }

    public static function getSiteOrigin(): string
    {
        $isHttps = (
            (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
            || (!empty($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443)
        );
        $scheme = $isHttps ? 'https' : 'http';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost');
        $host = preg_replace('/[^a-zA-Z0-9.\-:\[\]]/', '', $host);
        return $scheme . '://' . $host;
    }

    public static function buildAbsoluteUrl(?string $path): ?string
    {
        if ($path === null) {
            return null;
        }
        $trimmed = trim($path);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $trimmed)) {
            return self::encodeUrlPath($trimmed);
        }
        if ($trimmed[0] !== '/') {
            $trimmed = '/' . $trimmed;
        }
        return self::encodeUrlPath(self::getSiteOrigin() . $trimmed);
    }

    private static function encodeUrlPath(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return $url;
        }
        $path = $parts['path'] ?? '';
        if ($path !== '') {
            $segments = explode('/', $path);
            $encoded = [];
            foreach ($segments as $seg) {
                $encoded[] = rawurlencode(rawurldecode($seg));
            }
            $path = implode('/', $encoded);
        }
        $result = $parts['scheme'] . '://' . $parts['host'];
        if (!empty($parts['port'])) {
            $result .= ':' . $parts['port'];
        }
        $result .= $path;
        if (isset($parts['query']) && $parts['query'] !== '') {
            $result .= '?' . $parts['query'];
        }
        return $result;
    }
}
