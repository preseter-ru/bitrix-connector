<?php
namespace Preseter\Connector;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

use Bitrix\Main\Text\Encoding as BitrixEncoding;

class Encoding
{
    public static function isUtf8Site(): bool
    {
        $charset = defined('SITE_CHARSET') ? strtoupper((string) SITE_CHARSET) : 'UTF-8';
        return $charset === 'UTF-8' || $charset === 'UTF8';
    }

    public static function getSiteCharset(): string
    {
        return defined('SITE_CHARSET') ? (string) SITE_CHARSET : 'UTF-8';
    }

    /**
     * Converts data from SITE_CHARSET to UTF-8 recursively for JSON output.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function toUtf8($value)
    {
        if (self::isUtf8Site()) {
            return $value;
        }
        if (is_string($value)) {
            $converted = BitrixEncoding::convertEncoding($value, self::getSiteCharset(), 'UTF-8');
            return is_string($converted) ? $converted : $value;
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $k => $v) {
                $newKey = is_string($k) ? self::toUtf8($k) : $k;
                $result[$newKey] = self::toUtf8($v);
            }
            return $result;
        }
        return $value;
    }

    /**
     * Converts a UTF-8 string from incoming API requests to SITE_CHARSET.
     */
    public static function fromUtf8(string $value): string
    {
        if (self::isUtf8Site() || $value === '') {
            return $value;
        }
        $converted = BitrixEncoding::convertEncoding($value, 'UTF-8', self::getSiteCharset());
        return is_string($converted) ? $converted : $value;
    }
}
