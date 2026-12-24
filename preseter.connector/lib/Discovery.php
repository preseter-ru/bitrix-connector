<?php
namespace Preseter\Connector;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

class Discovery
{
    /**
     * Common article/SKU property codes across Bitrix demo, 1C exchange, Aspro, Sotbit, etc.
     */
    public const ARTICLE_PROPERTY_CODES = [
        'ARTNUMBER',
        'CML2_ARTICLE',
        'ARTICLE',
        'VENDOR_CODE',
        'SKU',
        'CODE',
    ];

    /**
     * Builds full site capabilities snapshot for Preseter.
     *
     * @return array<string, mixed>
     */
    public static function collectCapabilities(): array
    {
        $siteName = trim((string) Option::get('main', 'site_name', ''));
        if ($siteName === '') {
            $siteName = (string) ($_SERVER['HTTP_HOST'] ?? (Loc::getMessage('PRESETER_DISC_DEFAULT_SITE') ?: '1C-Bitrix'));
        }

        $hasIblock = Loader::includeModule('iblock');
        $hasCatalog = Loader::includeModule('catalog');
        $hasHighload = Loader::includeModule('highloadblock');

        $iblocks = $hasIblock ? self::discoverIblocks($hasCatalog, true) : [];
        $hlBlocks = ($hasHighload && Config::isHlBlocksAllowed()) ? self::discoverHlBlocks(true) : [];

        $dbType = 'mysql';
        try {
            $dbType = (string) Application::getConnection()->getType();
        } catch (\Throwable $e) {
            $dbType = 'mysql';
        }

        return [
            'protocolVersion' => Config::PROTOCOL_VERSION,
            'moduleId' => Config::MODULE_ID,
            'moduleVersion' => Config::getModuleVersion(),
            'siteName' => $siteName,
            'siteOrigin' => Config::getSiteOrigin(),
            'bitrixVersion' => defined('SM_VERSION') ? (string) SM_VERSION : null,
            'phpVersion' => PHP_VERSION,
            'dbType' => $dbType,
            'charset' => Encoding::getSiteCharset(),
            'supportsWebp' => self::supportsWebp(),
            'maxUploadMb' => (int) round(Config::getMaxUploadBytes() / (1024 * 1024)),
            'hasCatalogModule' => $hasCatalog,
            'hasHighloadModule' => $hasHighload,
            'allowSections' => Config::isSectionsAllowed(),
            'iblocks' => $iblocks,
            'highloadBlocks' => $hlBlocks,
        ];
    }

    public static function supportsWebp(): bool
    {
        if (function_exists('gd_info')) {
            $info = gd_info();
            if (!empty($info['WebP Support'])) {
                return true;
            }
        }
        return extension_loaded('imagick') && class_exists('\Imagick') && in_array('WEBP', \Imagick::queryFormats('WEBP'), true);
    }

    /**
     * Lists iblocks with catalog/SKU metadata, file properties (PROPERTY_TYPE=F),
     * section UF_* file fields, and element/section counts.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function discoverIblocks(bool $hasCatalog, bool $onlyAllowed = true): array
    {
        if (!Loader::includeModule('iblock')) {
            return [];
        }

        $result = [];
        $rsIblocks = \CIBlock::GetList(
            ['SORT' => 'ASC', 'ID' => 'ASC'],
            ['ACTIVE' => 'Y', 'CHECK_PERMISSIONS' => 'N']
        );

        while ($iblock = $rsIblocks->Fetch()) {
            $iblockId = (int) $iblock['ID'];
            if ($onlyAllowed && !Config::isIblockAllowed($iblockId)) {
                continue;
            }

            $catalogType = null;
            $parentCatalogIblockId = null;
            if ($hasCatalog && class_exists('\CCatalog')) {
                $catInfo = \CCatalog::GetByIDExt($iblockId);
                if (is_array($catInfo)) {
                    $catalogType = (string) ($catInfo['CATALOG_TYPE'] ?? '');
                    if (!empty($catInfo['PRODUCT_IBLOCK_ID'])) {
                        $parentCatalogIblockId = (int) $catInfo['PRODUCT_IBLOCK_ID'];
                    }
                }
            }

            $fileProperties = self::getIblockFileProperties($iblockId);
            $sectionUfFields = self::getSectionFileUserFields($iblockId);
            $articlePropCode = self::detectArticlePropertyCode($iblockId);

            $elementImageFilter = self::buildElementHasImageFilter($fileProperties);
            $elementsCount = (int) \CIBlockElement::GetList(
                [],
                array_merge(
                    ['IBLOCK_ID' => $iblockId, 'CHECK_PERMISSIONS' => 'N'],
                    [$elementImageFilter]
                ),
                []
            );

            $sectionsCount = self::countSectionsWithImages($iblockId, $sectionUfFields);

            $isSku = $catalogType === 'O' || ($parentCatalogIblockId !== null && $parentCatalogIblockId !== $iblockId);
            $isCatalog = in_array($catalogType, ['D', 'P', 'X', 'O'], true);

            $result[] = [
                'id' => $iblockId,
                'code' => (string) ($iblock['CODE'] ?? ''),
                'typeId' => (string) ($iblock['IBLOCK_TYPE_ID'] ?? ''),
                'name' => (string) ($iblock['NAME'] ?? (Loc::getMessage('PRESETER_DISC_IBLOCK_FALLBACK', ['#ID#' => $iblockId]) ?: ('Iblock #' . $iblockId))),
                'isCatalog' => $isCatalog,
                'isSku' => $isSku,
                'catalogType' => $catalogType,
                'parentCatalogIblockId' => $parentCatalogIblockId,
                'elementsCount' => $elementsCount,
                'sectionsCount' => $sectionsCount,
                'articlePropertyCode' => $articlePropCode,
                'fileProperties' => $fileProperties,
                'sectionFileFields' => $sectionUfFields,
            ];
        }

        return $result;
    }

    /**
     * Builds an OR filter matching elements that have at least one image
     * (DETAIL_PICTURE, PREVIEW_PICTURE, or any PROPERTY_TYPE=F property).
     *
     * @param array<int, array{id: int, code: string, name: string, multiple: bool}> $fileProperties
     * @return array<int|string, mixed>
     */
    public static function buildElementHasImageFilter(array $fileProperties): array
    {
        $or = [
            'LOGIC' => 'OR',
            ['!DETAIL_PICTURE' => false],
            ['!PREVIEW_PICTURE' => false],
        ];
        foreach ($fileProperties as $prop) {
            $or[] = ['!PROPERTY_' . $prop['code'] => false];
        }
        return $or;
    }

    /**
     * Counts sections in an iblock that have at least one image
     * (PICTURE, DETAIL_PICTURE, or any UF_* file field).
     * Note: CIBlockSection::GetList/GetCount does NOT support LOGIC => OR.
     *
     * @param array<int, array{code: string, name: string, multiple: bool}> $sectionUfFields
     */
    public static function countSectionsWithImages(int $iblockId, array $sectionUfFields): int
    {
        $select = ['ID', 'IBLOCK_ID', 'PICTURE', 'DETAIL_PICTURE'];
        foreach ($sectionUfFields as $uf) {
            $select[] = $uf['code'];
        }
        $rs = \CIBlockSection::GetList(
            ['ID' => 'ASC'],
            ['IBLOCK_ID' => $iblockId, 'CHECK_PERMISSIONS' => 'N'],
            false,
            $select
        );
        $count = 0;
        while ($sec = $rs->Fetch()) {
            if (self::sectionRowHasImage($sec, $sectionUfFields)) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * @param array<string, mixed> $sec
     * @param array<int, array{code: string, name: string, multiple: bool}> $sectionUfFields
     */
    public static function sectionRowHasImage(array $sec, array $sectionUfFields): bool
    {
        if ((int) ($sec['PICTURE'] ?? 0) > 0 || (int) ($sec['DETAIL_PICTURE'] ?? 0) > 0) {
            return true;
        }
        foreach ($sectionUfFields as $uf) {
            $val = $sec[$uf['code']] ?? null;
            if (is_array($val)) {
                foreach ($val as $fid) {
                    if ((int) $fid > 0) {
                        return true;
                    }
                }
            } elseif ((int) $val > 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Finds all active PROPERTY_TYPE = 'F' properties for an iblock.
     *
     * @return array<int, array{id: int, code: string, name: string, multiple: bool}>
     */
    public static function getIblockFileProperties(int $iblockId): array
    {
        $props = [];
        $rsProps = \CIBlockProperty::GetList(
            ['SORT' => 'ASC', 'ID' => 'ASC'],
            [
                'IBLOCK_ID' => $iblockId,
                'ACTIVE' => 'Y',
                'PROPERTY_TYPE' => 'F',
            ]
        );
        while ($prop = $rsProps->Fetch()) {
            $code = trim((string) ($prop['CODE'] ?? ''));
            if ($code === '') {
                $code = (string) $prop['ID'];
            }
            $props[] = [
                'id' => (int) $prop['ID'],
                'code' => $code,
                'name' => (string) ($prop['NAME'] ?? $code),
                'multiple' => ($prop['MULTIPLE'] ?? 'N') === 'Y',
            ];
        }
        return $props;
    }

    /**
     * Detects an article/SKU string property code on an iblock (ARTNUMBER, CML2_ARTICLE, etc.).
     */
    public static function detectArticlePropertyCode(int $iblockId): ?string
    {
        $rsProps = \CIBlockProperty::GetList(
            ['SORT' => 'ASC', 'ID' => 'ASC'],
            [
                'IBLOCK_ID' => $iblockId,
                'ACTIVE' => 'Y',
                'PROPERTY_TYPE' => 'S',
            ]
        );
        $available = [];
        while ($prop = $rsProps->Fetch()) {
            $code = strtoupper(trim((string) ($prop['CODE'] ?? '')));
            if ($code !== '') {
                $available[$code] = (string) $prop['CODE'];
            }
        }
        foreach (self::ARTICLE_PROPERTY_CODES as $candidate) {
            if (isset($available[$candidate])) {
                return $available[$candidate];
            }
        }
        return null;
    }

    /**
     * Finds all USER_TYPE_ID = 'file' user fields on sections of an iblock.
     *
     * @return array<int, array{code: string, name: string, multiple: bool}>
     */
    public static function getSectionFileUserFields(int $iblockId): array
    {
        return self::getUserFileFieldsByEntity('IBLOCK_' . $iblockId . '_SECTION');
    }

    /**
     * Discovers Highload-blocks that have at least one USER_TYPE_ID = 'file' field.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function discoverHlBlocks(bool $onlyAllowed = true): array
    {
        if (!Loader::includeModule('highloadblock')) {
            return [];
        }

        $result = [];
        $rsHl = \Bitrix\Highloadblock\HighloadBlockTable::getList([
            'order' => ['ID' => 'ASC'],
        ]);

        while ($hl = $rsHl->fetch()) {
            $hlId = (int) $hl['ID'];
            if ($onlyAllowed && !Config::isHlBlockAllowed($hlId)) {
                continue;
            }

            $fileFields = self::getUserFileFieldsByEntity('HLBLOCK_' . $hlId);
            if (empty($fileFields)) {
                continue;
            }

            $itemsCount = 0;
            try {
                $entity = \Bitrix\Highloadblock\HighloadBlockTable::compileEntity($hl);
                $dataClass = $entity->getDataClass();
                $hlOr = self::buildHlHasImageFilter($fileFields);
                $itemsCount = (int) $dataClass::getCount([$hlOr]);
            } catch (\Throwable $e) {
                $itemsCount = 0;
            }

            $result[] = [
                'id' => $hlId,
                'name' => (string) ($hl['NAME'] ?? ('HL #' . $hlId)),
                'tableName' => (string) ($hl['TABLE_NAME'] ?? ''),
                'itemsCount' => $itemsCount,
                'fileFields' => $fileFields,
            ];
        }

        return $result;
    }

    /**
     * Builds a MySQL & PostgreSQL compatible D7 ORM OR-filter for Highload-block file fields.
     * Single file fields are integer columns (must compare with > 0, never != false/empty string in pgsql);
     * multiple file fields are serialized text columns (compare with != null and != '').
     *
     * @param array<int, array{code: string, name: string, multiple: bool}> $fileFields
     * @return array<int|string, mixed>
     */
    public static function buildHlHasImageFilter(array $fileFields): array
    {
        $or = ['LOGIC' => 'OR'];
        foreach ($fileFields as $ff) {
            if (!empty($ff['multiple'])) {
                $or[] = [
                    'LOGIC' => 'AND',
                    ['!=' . $ff['code'] => null],
                    ['!=' . $ff['code'] => ''],
                ];
            } else {
                $or[] = ['>' . $ff['code'] => 0];
            }
        }
        return $or;
    }

    /**
     * @return array<int, array{code: string, name: string, multiple: bool}>
     */
    public static function getUserFileFieldsByEntity(string $entityId): array
    {
        $fields = [];
        $rsFields = \CUserTypeEntity::GetList(
            ['SORT' => 'ASC', 'ID' => 'ASC'],
            [
                'ENTITY_ID' => $entityId,
                'USER_TYPE_ID' => 'file',
                'LANG' => 'ru',
            ]
        );
        while ($field = $rsFields->Fetch()) {
            $code = trim((string) ($field['FIELD_NAME'] ?? ''));
            if ($code === '') {
                continue;
            }
            $label = trim((string) ($field['EDIT_FORM_LABEL'] ?? $field['LIST_COLUMN_LABEL'] ?? ''));
            $fields[] = [
                'code' => $code,
                'name' => $label !== '' ? $label : $code,
                'multiple' => ($field['MULTIPLE'] ?? 'N') === 'Y',
            ];
        }
        return $fields;
    }
}
