<?php
namespace Preseter\Connector;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

class CatalogReader
{
    /**
     * Dispatches reading items for elements, sections, or Highload-blocks.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function listItems(array $params): array
    {
        $sourceType = trim((string) ($params['sourceType'] ?? 'bx_iblock_elements'));
        $restBase = trim((string) ($params['restBase'] ?? ''));
        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = max(1, min(50, (int) ($params['perPage'] ?? 12)));
        $search = trim(Encoding::fromUtf8((string) ($params['search'] ?? '')));
        $status = trim((string) ($params['status'] ?? 'all'));
        $sort = trim((string) ($params['sort'] ?? 'newest'));

        if ($sourceType === 'bx_iblock_elements') {
            $iblockId = self::parseRestBaseId($restBase, 'iblock');
            return self::listIblockElements($iblockId, $page, $perPage, $search, $status, $sort);
        }

        if ($sourceType === 'bx_iblock_sections') {
            if (!Config::isSectionsAllowed()) {
                return ['ok' => false, 'status' => 403, 'code' => 'SECTIONS_DISABLED', 'error' => Loc::getMessage('PRESETER_CR_SECTIONS_DISABLED') ?: 'Sections disabled.'];
            }
            $iblockId = self::parseRestBaseId($restBase, 'section');
            return self::listIblockSections($iblockId, $page, $perPage, $search, $status, $sort);
        }

        if ($sourceType === 'bx_hlblock') {
            if (!Config::isHlBlocksAllowed()) {
                return ['ok' => false, 'status' => 403, 'code' => 'HLBLOCKS_DISABLED', 'error' => Loc::getMessage('PRESETER_CR_HLBLOCKS_DISABLED') ?: 'Highload-blocks disabled.'];
            }
            $hlId = self::parseRestBaseId($restBase, 'hlblock');
            return self::listHlBlockItems($hlId, $page, $perPage, $search, $sort);
        }

        return [
            'ok' => false,
            'status' => 400,
            'code' => 'INVALID_SOURCE_TYPE',
            'error' => Loc::getMessage('PRESETER_CR_INVALID_SOURCE_TYPE', ['#TYPE#' => $sourceType]) ?: ('Unknown sourceType: ' . $sourceType),
        ];
    }

    public static function parseRestBaseId(string $restBase, string $expectedPrefix): int
    {
        if (preg_match('/^' . preg_quote($expectedPrefix, '/') . ':(\d+)$/', $restBase, $m)) {
            return (int) $m[1];
        }
        if (ctype_digit($restBase)) {
            return (int) $restBase;
        }
        return 0;
    }

    /**
     * @return array<string, mixed>
     */
    private static function listIblockElements(
        int $iblockId,
        int $page,
        int $perPage,
        string $search,
        string $status,
        string $sort
    ): array {
        if (!Loader::includeModule('iblock')) {
            return ['ok' => false, 'status' => 500, 'code' => 'NO_IBLOCK', 'error' => Loc::getMessage('PRESETER_CR_NO_IBLOCK') ?: 'Module iblock unavailable.'];
        }
        if ($iblockId <= 0 || !Config::isIblockAllowed($iblockId)) {
            return ['ok' => false, 'status' => 403, 'code' => 'IBLOCK_FORBIDDEN', 'error' => Loc::getMessage('PRESETER_CR_IBLOCK_FORBIDDEN', ['#ID#' => $iblockId]) ?: ('Iblock #' . $iblockId . ' forbidden.')];
        }

        $iblock = \CIBlock::GetByID($iblockId)->Fetch();
        if (!is_array($iblock)) {
            return ['ok' => false, 'status' => 404, 'code' => 'IBLOCK_NOT_FOUND', 'error' => Loc::getMessage('PRESETER_CR_IBLOCK_NOT_FOUND', ['#ID#' => $iblockId]) ?: ('Iblock #' . $iblockId . ' not found.')];
        }

        $fileProps = Discovery::getIblockFileProperties($iblockId);
        $articleCode = Discovery::detectArticlePropertyCode($iblockId);

        $filter = [
            'IBLOCK_ID' => $iblockId,
            'CHECK_PERMISSIONS' => 'N',
            Discovery::buildElementHasImageFilter($fileProps),
        ];
        if ($status === 'active' || $status === 'publish') {
            $filter['ACTIVE'] = 'Y';
        } elseif ($status === 'inactive' || $status === 'draft') {
            $filter['ACTIVE'] = 'N';
        }

        if ($search !== '') {
            $orFilter = [
                'LOGIC' => 'OR',
                ['%NAME' => $search],
                ['%XML_ID' => $search],
            ];
            if (ctype_digit($search)) {
                $orFilter[] = ['=ID' => (int) $search];
            }
            if ($articleCode !== null) {
                $orFilter[] = ['%PROPERTY_' . $articleCode => $search];
            }
            $filter[] = $orFilter;
        }

        $order = ['ID' => 'DESC'];
        if ($sort === 'oldest_modified') {
            $order = ['TIMESTAMP_X' => 'ASC', 'ID' => 'ASC'];
        } elseif ($sort === 'title_asc') {
            $order = ['NAME' => 'ASC', 'ID' => 'ASC'];
        }

        $select = [
            'ID',
            'IBLOCK_ID',
            'NAME',
            'ACTIVE',
            'XML_ID',
            'CODE',
            'DETAIL_PAGE_URL',
            'PREVIEW_PICTURE',
            'DETAIL_PICTURE',
            'TIMESTAMP_X',
        ];
        if ($articleCode !== null) {
            $select[] = 'PROPERTY_' . $articleCode;
        }

        $rsElements = \CIBlockElement::GetList(
            $order,
            $filter,
            false,
            ['nPageSize' => $perPage, 'iNumPage' => $page, 'checkOutOfRange' => true],
            $select
        );

        $total = (int) $rsElements->NavRecordCount;
        $totalPages = max(1, (int) $rsElements->NavPageCount);
        $items = [];
        $iblockName = (string) ($iblock['NAME'] ?? (Loc::getMessage('PRESETER_CR_IBLOCK_FALLBACK', ['#ID#' => $iblockId]) ?: ('Iblock #' . $iblockId)));

        while ($el = $rsElements->GetNext()) {
            $elementId = (int) $el['ID'];
            $images = [];
            $position = 0;

            $detailPicId = (int) ($el['DETAIL_PICTURE'] ?? 0);
            if ($detailPicId > 0) {
                $img = self::buildImageEntry(
                    $detailPicId,
                    'bx_detail',
                    Loc::getMessage('PRESETER_CR_DETAIL_PICTURE') ?: 'Detail picture',
                    true,
                    false,
                    $position++
                );
                if ($img !== null) {
                    $images[] = $img;
                }
            }

            $previewPicId = (int) ($el['PREVIEW_PICTURE'] ?? 0);
            if ($previewPicId > 0) {
                $img = self::buildImageEntry(
                    $previewPicId,
                    'bx_preview',
                    Loc::getMessage('PRESETER_CR_PREVIEW_PICTURE') ?: 'Preview picture',
                    $detailPicId <= 0,
                    false,
                    $position++
                );
                if ($img !== null) {
                    $images[] = $img;
                }
            }

            foreach ($fileProps as $prop) {
                $propCode = $prop['code'];
                $propName = $prop['name'];
                $isMultiple = (bool) $prop['multiple'];

                $rsPropVal = \CIBlockElement::GetProperty(
                    $iblockId,
                    $elementId,
                    ['sort' => 'asc', 'id' => 'asc'],
                    ['ID' => $prop['id']]
                );

                $galleryIndex = 0;
                while ($pv = $rsPropVal->Fetch()) {
                    $fileId = (int) ($pv['VALUE'] ?? 0);
                    if ($fileId <= 0) {
                        continue;
                    }
                    $slotKind = $isMultiple ? 'bx_prop_gallery' : 'bx_prop_file';
                    $slotLabel = $isMultiple
                        ? ($propName . ' #' . ($galleryIndex + 1))
                        : $propName;
                    $desc = trim((string) ($pv['DESCRIPTION'] ?? ''));

                    $img = self::buildImageEntry(
                        $fileId,
                        $slotKind,
                        $slotLabel,
                        empty($images),
                        $isMultiple,
                        $position++,
                        $propCode,
                        $isMultiple ? $galleryIndex : null,
                        $desc !== '' ? $desc : null
                    );
                    if ($img !== null) {
                        $images[] = $img;
                        $galleryIndex++;
                    }
                }
            }

            $skuValue = '';
            if ($articleCode !== null) {
                $rawArt = $el['PROPERTY_' . $articleCode . '_VALUE'] ?? '';
                if (is_array($rawArt)) {
                    $skuValue = trim((string) reset($rawArt));
                } else {
                    $skuValue = trim((string) $rawArt);
                }
            }
            if ($skuValue === '' && !empty($el['XML_ID'])) {
                $skuValue = (string) $el['XML_ID'];
            }

            $permalink = !empty($el['DETAIL_PAGE_URL'])
                ? Config::buildAbsoluteUrl((string) $el['DETAIL_PAGE_URL'])
                : null;

            $items[] = [
                'entityId' => (string) $elementId,
                'sourceType' => 'bx_iblock_elements',
                'restBase' => 'iblock:' . $iblockId,
                'entityTypeLabel' => $iblockName,
                'title' => html_entity_decode((string) ($el['~NAME'] ?? $el['NAME'] ?? ('#' . $elementId)), ENT_QUOTES, Encoding::getSiteCharset()),
                'sku' => $skuValue,
                'status' => ($el['ACTIVE'] ?? 'Y') === 'Y' ? 'active' : 'inactive',
                'permalink' => $permalink,
                'hasAcfImages' => !empty($fileProps),
                'images' => $images,
            ];
        }

        return [
            'ok' => true,
            'status' => 200,
            'items' => $items,
            'total' => $total,
            'totalPages' => $totalPages,
            'page' => $page,
            'perPage' => $perPage,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function listIblockSections(
        int $iblockId,
        int $page,
        int $perPage,
        string $search,
        string $status,
        string $sort
    ): array {
        if (!Loader::includeModule('iblock')) {
            return ['ok' => false, 'status' => 500, 'code' => 'NO_IBLOCK', 'error' => Loc::getMessage('PRESETER_CR_NO_IBLOCK') ?: 'Module iblock unavailable.'];
        }
        if ($iblockId <= 0 || !Config::isIblockAllowed($iblockId)) {
            return ['ok' => false, 'status' => 403, 'code' => 'IBLOCK_FORBIDDEN', 'error' => Loc::getMessage('PRESETER_CR_IBLOCK_FORBIDDEN', ['#ID#' => $iblockId]) ?: ('Iblock #' . $iblockId . ' forbidden.')];
        }

        $iblock = \CIBlock::GetByID($iblockId)->Fetch();
        if (!is_array($iblock)) {
            return ['ok' => false, 'status' => 404, 'code' => 'IBLOCK_NOT_FOUND', 'error' => Loc::getMessage('PRESETER_CR_IBLOCK_NOT_FOUND', ['#ID#' => $iblockId]) ?: ('Iblock #' . $iblockId . ' not found.')];
        }

        $ufFields = Discovery::getSectionFileUserFields($iblockId);

        $filter = [
            'IBLOCK_ID' => $iblockId,
            'CHECK_PERMISSIONS' => 'N',
        ];
        if ($status === 'active' || $status === 'publish') {
            $filter['ACTIVE'] = 'Y';
        } elseif ($status === 'inactive' || $status === 'draft') {
            $filter['ACTIVE'] = 'N';
        }

        if ($search !== '') {
            if (ctype_digit($search)) {
                $filter['ID'] = (int) $search;
            } else {
                $filter['%NAME'] = $search;
            }
        }

        $order = ['LEFT_MARGIN' => 'ASC', 'ID' => 'ASC'];
        if ($sort === 'newest') {
            $order = ['ID' => 'DESC'];
        } elseif ($sort === 'oldest_modified') {
            $order = ['TIMESTAMP_X' => 'ASC', 'ID' => 'ASC'];
        } elseif ($sort === 'title_asc') {
            $order = ['NAME' => 'ASC', 'ID' => 'ASC'];
        }

        $select = [
            'ID',
            'IBLOCK_ID',
            'NAME',
            'ACTIVE',
            'CODE',
            'XML_ID',
            'SECTION_PAGE_URL',
            'PICTURE',
            'DETAIL_PICTURE',
            'DEPTH_LEVEL',
        ];
        foreach ($ufFields as $uf) {
            $select[] = $uf['code'];
        }

        // CIBlockSection::GetList does not support LOGIC => OR across PICTURE / DETAIL_PICTURE / UF_*,
        // so we filter sections with at least one image and paginate cleanly in PHP.
        $rsSections = \CIBlockSection::GetList(
            $order,
            $filter,
            false,
            $select
        );

        $matchingSections = [];
        while ($sec = $rsSections->GetNext()) {
            if (Discovery::sectionRowHasImage($sec, $ufFields)) {
                $matchingSections[] = $sec;
            }
        }

        $total = count($matchingSections);
        $totalPages = max(1, (int) ceil($total / $perPage));
        $pageSlice = array_slice($matchingSections, ($page - 1) * $perPage, $perPage);
        $items = [];
        $iblockName = (string) ($iblock['NAME'] ?? (Loc::getMessage('PRESETER_CR_IBLOCK_FALLBACK', ['#ID#' => $iblockId]) ?: ('Iblock #' . $iblockId)));

        foreach ($pageSlice as $sec) {
            $sectionId = (int) $sec['ID'];
            $images = [];
            $position = 0;

            $picId = (int) ($sec['PICTURE'] ?? 0);
            if ($picId > 0) {
                $img = self::buildImageEntry(
                    $picId,
                    'bx_preview',
                    Loc::getMessage('PRESETER_CR_SECTION_PICTURE') ?: 'Section picture',
                    true,
                    false,
                    $position++
                );
                if ($img !== null) {
                    $images[] = $img;
                }
            }

            $detailPicId = (int) ($sec['DETAIL_PICTURE'] ?? 0);
            if ($detailPicId > 0) {
                $img = self::buildImageEntry(
                    $detailPicId,
                    'bx_detail',
                    Loc::getMessage('PRESETER_CR_SECTION_DETAIL_PICTURE') ?: 'Section detail picture',
                    $picId <= 0,
                    false,
                    $position++
                );
                if ($img !== null) {
                    $images[] = $img;
                }
            }

            foreach ($ufFields as $uf) {
                $code = $uf['code'];
                $label = $uf['name'];
                $isMultiple = (bool) $uf['multiple'];
                $rawVal = $sec[$code] ?? null;
                $fileIds = is_array($rawVal) ? $rawVal : ($rawVal ? [$rawVal] : []);

                $idx = 0;
                foreach ($fileIds as $fid) {
                    $fileId = (int) $fid;
                    if ($fileId <= 0) {
                        continue;
                    }
                    $slotLabel = $isMultiple ? ($label . ' #' . ($idx + 1)) : $label;
                    $img = self::buildImageEntry(
                        $fileId,
                        'bx_section_uf',
                        $slotLabel,
                        empty($images),
                        $isMultiple,
                        $position++,
                        $code,
                        $isMultiple ? $idx : null
                    );
                    if ($img !== null) {
                        $images[] = $img;
                        $idx++;
                    }
                }
            }

            $permalink = !empty($sec['SECTION_PAGE_URL'])
                ? Config::buildAbsoluteUrl((string) $sec['SECTION_PAGE_URL'])
                : null;

            $items[] = [
                'entityId' => (string) $sectionId,
                'sourceType' => 'bx_iblock_sections',
                'restBase' => 'section:' . $iblockId,
                'entityTypeLabel' => Loc::getMessage('PRESETER_CR_SECTIONS_PREFIX', ['#NAME#' => $iblockName]) ?: ('Sections: ' . $iblockName),
                'title' => html_entity_decode((string) ($sec['~NAME'] ?? $sec['NAME'] ?? (Loc::getMessage('PRESETER_CR_SECTION_FALLBACK', ['#ID#' => $sectionId]) ?: ('Section #' . $sectionId))), ENT_QUOTES, Encoding::getSiteCharset()),
                'sku' => (string) ($sec['CODE'] ?? ''),
                'status' => ($sec['ACTIVE'] ?? 'Y') === 'Y' ? 'active' : 'inactive',
                'permalink' => $permalink,
                'hasAcfImages' => !empty($ufFields),
                'images' => $images,
            ];
        }

        return [
            'ok' => true,
            'status' => 200,
            'items' => $items,
            'total' => $total,
            'totalPages' => $totalPages,
            'page' => $page,
            'perPage' => $perPage,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function listHlBlockItems(
        int $hlId,
        int $page,
        int $perPage,
        string $search,
        string $sort
    ): array {
        if (!Loader::includeModule('highloadblock')) {
            return ['ok' => false, 'status' => 500, 'code' => 'NO_HLBLOCK', 'error' => Loc::getMessage('PRESETER_CR_NO_HLBLOCK') ?: 'Module highloadblock unavailable.'];
        }
        if ($hlId <= 0 || !Config::isHlBlockAllowed($hlId)) {
            return ['ok' => false, 'status' => 403, 'code' => 'HLBLOCK_FORBIDDEN', 'error' => Loc::getMessage('PRESETER_CR_HLBLOCK_FORBIDDEN', ['#ID#' => $hlId]) ?: ('Highload-block #' . $hlId . ' forbidden.')];
        }

        $hl = \Bitrix\Highloadblock\HighloadBlockTable::getById($hlId)->fetch();
        if (!is_array($hl)) {
            return ['ok' => false, 'status' => 404, 'code' => 'HLBLOCK_NOT_FOUND', 'error' => Loc::getMessage('PRESETER_CR_HLBLOCK_NOT_FOUND', ['#ID#' => $hlId]) ?: ('Highload-block #' . $hlId . ' not found.')];
        }

        $fileFields = Discovery::getUserFileFieldsByEntity('HLBLOCK_' . $hlId);
        if (empty($fileFields)) {
            return ['ok' => true, 'status' => 200, 'items' => [], 'total' => 0, 'totalPages' => 1, 'page' => $page, 'perPage' => $perPage];
        }

        $entity = \Bitrix\Highloadblock\HighloadBlockTable::compileEntity($hl);
        $dataClass = $entity->getDataClass();
        $fieldsMap = $entity->getFields();

        $nameField = null;
        foreach (['UF_NAME', 'UF_TITLE', 'UF_XML_ID'] as $candidate) {
            if (isset($fieldsMap[$candidate])) {
                $nameField = $candidate;
                break;
            }
        }

        $hlImageOr = ['LOGIC' => 'OR'];
        foreach ($fileFields as $ff) {
            $hlImageOr[] = ['!=' . $ff['code'] => false];
        }
        $filter = [$hlImageOr];
        if ($search !== '') {
            if (ctype_digit($search)) {
                $filter['=ID'] = (int) $search;
            } elseif ($nameField !== null) {
                $filter['%' . $nameField] = $search;
            }
        }

        $order = ['ID' => 'DESC'];
        if ($sort === 'title_asc' && $nameField !== null) {
            $order = [$nameField => 'ASC', 'ID' => 'ASC'];
        } elseif ($sort === 'oldest_modified') {
            $order = ['ID' => 'ASC'];
        }

        $total = (int) $dataClass::getCount($filter);
        $totalPages = max(1, (int) ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;

        $rsItems = $dataClass::getList([
            'order' => $order,
            'filter' => $filter,
            'limit' => $perPage,
            'offset' => $offset,
        ]);

        $items = [];
        $hlName = (string) ($hl['NAME'] ?? ('HL #' . $hlId));

        while ($row = $rsItems->fetch()) {
            $rowId = (int) $row['ID'];
            $images = [];
            $position = 0;

            foreach ($fileFields as $uf) {
                $code = $uf['code'];
                $label = $uf['name'];
                $isMultiple = (bool) $uf['multiple'];
                $rawVal = $row[$code] ?? null;
                $fileIds = is_array($rawVal) ? $rawVal : ($rawVal ? [$rawVal] : []);

                $idx = 0;
                foreach ($fileIds as $fid) {
                    $fileId = (int) $fid;
                    if ($fileId <= 0) {
                        continue;
                    }
                    $slotLabel = $isMultiple ? ($label . ' #' . ($idx + 1)) : $label;
                    $img = self::buildImageEntry(
                        $fileId,
                        'bx_hl_file',
                        $slotLabel,
                        empty($images),
                        $isMultiple,
                        $position++,
                        $code,
                        $isMultiple ? $idx : null
                    );
                    if ($img !== null) {
                        $images[] = $img;
                        $idx++;
                    }
                }
            }

            $title = ($nameField !== null && !empty($row[$nameField]))
                ? (string) $row[$nameField]
                : ($hlName . ' #' . $rowId);

            $items[] = [
                'entityId' => (string) $rowId,
                'sourceType' => 'bx_hlblock',
                'restBase' => 'hlblock:' . $hlId,
                'entityTypeLabel' => 'HL: ' . $hlName,
                'title' => $title,
                'sku' => isset($row['UF_XML_ID']) ? (string) $row['UF_XML_ID'] : '',
                'status' => 'active',
                'permalink' => null,
                'hasAcfImages' => true,
                'images' => $images,
            ];
        }

        return [
            'ok' => true,
            'status' => 200,
            'items' => $items,
            'total' => $total,
            'totalPages' => $totalPages,
            'page' => $page,
            'perPage' => $perPage,
        ];
    }

    /**
     * Builds a normalized CatalogEntityImage array from a Bitrix b_file ID.
     *
     * @return array<string, mixed>|null
     */
    private static function buildImageEntry(
        int $fileId,
        string $slotKind,
        string $slotLabel,
        bool $isPrimary,
        bool $supportsAppend,
        int $position,
        ?string $fieldCode = null,
        ?int $galleryIndex = null,
        ?string $overrideDescription = null
    ): ?array {
        $file = \CFile::GetFileArray($fileId);
        if (!is_array($file) || empty($file['SRC'])) {
            return null;
        }

        $contentType = strtolower((string) ($file['CONTENT_TYPE'] ?? ''));
        if ($contentType !== '' && strpos($contentType, 'image/') !== 0) {
            return null;
        }

        // Guard against orphaned b_file rows where local file is missing on disk (skip check for external/cloud URLs)
        $rawSrc = (string) $file['SRC'];
        if (!preg_match('#^https?://#i', $rawSrc)) {
            $docRoot = rtrim((string) $_SERVER['DOCUMENT_ROOT'], '/');
            $diskPath = $docRoot . '/' . ltrim($rawSrc, '/');
            $decodedPath = $docRoot . '/' . ltrim(rawurldecode($rawSrc), '/');
            if (!is_file($diskPath) && !is_file($decodedPath)) {
                return null;
            }
        }

        $src = Config::buildAbsoluteUrl((string) $file['SRC']);
        if ($src === null) {
            return null;
        }

        $thumbSrc = $src;
        $resized = \CFile::ResizeImageGet(
            $file,
            ['width' => 420, 'height' => 420],
            BX_RESIZE_IMAGE_PROPORTIONAL,
            false
        );
        if (is_array($resized) && !empty($resized['src'])) {
            $absThumb = Config::buildAbsoluteUrl((string) $resized['src']);
            if ($absThumb !== null) {
                $thumbSrc = $absThumb;
            }
        }

        $alt = $overrideDescription !== null
            ? $overrideDescription
            : trim((string) ($file['DESCRIPTION'] ?? ''));

        $entry = [
            'imageId' => (string) $fileId,
            'src' => $src,
            'thumbSrc' => $thumbSrc,
            'name' => (string) ($file['ORIGINAL_NAME'] ?? $file['FILE_NAME'] ?? ('file_' . $fileId)),
            'alt' => $alt,
            'slotKind' => $slotKind,
            'slotLabel' => $slotLabel,
            'writeCapability' => 'auto_replace',
            'supportsAppend' => $supportsAppend,
            'isPrimary' => $isPrimary,
            'position' => $position,
            'width' => !empty($file['WIDTH']) ? (int) $file['WIDTH'] : null,
            'height' => !empty($file['HEIGHT']) ? (int) $file['HEIGHT'] : null,
            'mimeType' => $contentType !== '' ? $contentType : null,
        ];

        if ($fieldCode !== null) {
            $entry['acfFieldName'] = $fieldCode;
        }
        if ($galleryIndex !== null) {
            $entry['acfGalleryIndex'] = $galleryIndex;
        }

        return $entry;
    }
}
