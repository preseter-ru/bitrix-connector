<?php
namespace Preseter\Connector;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

use Bitrix\Main\Application;
use Bitrix\Main\Event;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

class ImageWriter
{
    private const ALLOWED_MIME_MAP = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    /**
     * Handles Dry-Run or actual upload/replacement of an image in Bitrix.
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed>|null $uploadedFileEntry
     * @return array<string, mixed>
     */
    public static function handleUpload(array $params, ?array $uploadedFileEntry = null): array
    {
        $sourceType = trim((string) ($params['sourceType'] ?? 'bx_iblock_elements'));
        $restBase = trim((string) ($params['restBase'] ?? ''));
        $entityId = (int) ($params['entityId'] ?? 0);
        $slotKind = trim((string) ($params['slotKind'] ?? 'bx_detail'));
        $mode = trim((string) ($params['mode'] ?? 'replace')) === 'append' ? 'append' : 'replace';
        $dryRun = !empty($params['dryRun']) && (string) $params['dryRun'] !== '0' && (string) $params['dryRun'] !== 'false';
        $fieldName = trim((string) ($params['acfFieldName'] ?? $params['fieldName'] ?? ''));
        $galleryIndex = isset($params['acfGalleryIndex']) && $params['acfGalleryIndex'] !== ''
            ? max(0, (int) $params['acfGalleryIndex'])
            : (isset($params['galleryIndex']) && $params['galleryIndex'] !== '' ? max(0, (int) $params['galleryIndex']) : null);
        $originalImageId = (int) ($params['originalImageId'] ?? 0);
        $alt = trim(Encoding::fromUtf8((string) ($params['alt'] ?? '')));
        $requestedFileName = trim(Encoding::fromUtf8((string) ($params['fileName'] ?? '')));

        if ($entityId <= 0) {
            return ['ok' => false, 'status' => 400, 'code' => 'INVALID_ENTITY_ID', 'error' => Loc::getMessage('PRESETER_IW_INVALID_ENTITY_ID') ?: 'Invalid entityId.'];
        }

        // Validate uploaded binary (unless dryRun without file)
        $tmpPath = null;
        $cleanupTmp = false;
        $detectedMime = null;
        $safeName = 'preseter-image.jpg';

        if (!$dryRun) {
            $prepared = self::prepareTempImage($uploadedFileEntry, $params, $requestedFileName);
            if (!$prepared['ok']) {
                return $prepared;
            }
            $tmpPath = $prepared['tmpPath'];
            $cleanupTmp = (bool) $prepared['cleanup'];
            $detectedMime = (string) $prepared['mimeType'];
            $safeName = (string) $prepared['fileName'];
        }

        try {
            $result = null;
            if ($sourceType === 'bx_iblock_elements') {
                $iblockId = CatalogReader::parseRestBaseId($restBase, 'iblock');
                $result = self::writeElementImage(
                    $iblockId,
                    $entityId,
                    $slotKind,
                    $mode,
                    $dryRun,
                    $fieldName,
                    $galleryIndex,
                    $originalImageId,
                    $alt,
                    $tmpPath,
                    $detectedMime,
                    $safeName
                );
            } elseif ($sourceType === 'bx_iblock_sections') {
                if (!Config::isSectionsAllowed()) {
                    return ['ok' => false, 'status' => 403, 'code' => 'SECTIONS_DISABLED', 'error' => Loc::getMessage('PRESETER_IW_SECTIONS_DISABLED') ?: 'Sections disabled.'];
                }
                $iblockId = CatalogReader::parseRestBaseId($restBase, 'section');
                $result = self::writeSectionImage(
                    $iblockId,
                    $entityId,
                    $slotKind,
                    $mode,
                    $dryRun,
                    $fieldName,
                    $galleryIndex,
                    $originalImageId,
                    $alt,
                    $tmpPath,
                    $detectedMime,
                    $safeName
                );
            } elseif ($sourceType === 'bx_hlblock') {
                if (!Config::isHlBlocksAllowed()) {
                    return ['ok' => false, 'status' => 403, 'code' => 'HLBLOCKS_DISABLED', 'error' => Loc::getMessage('PRESETER_IW_HLBLOCKS_DISABLED') ?: 'Highload-blocks disabled.'];
                }
                $hlId = CatalogReader::parseRestBaseId($restBase, 'hlblock');
                $result = self::writeHlBlockImage(
                    $hlId,
                    $entityId,
                    $mode,
                    $dryRun,
                    $fieldName,
                    $galleryIndex,
                    $originalImageId,
                    $alt,
                    $tmpPath,
                    $detectedMime,
                    $safeName
                );
            } else {
                return ['ok' => false, 'status' => 400, 'code' => 'INVALID_SOURCE_TYPE', 'error' => Loc::getMessage('PRESETER_IW_INVALID_SOURCE_TYPE', ['#TYPE#' => $sourceType]) ?: ('Unknown sourceType: ' . $sourceType)];
            }

            if (!$dryRun && !empty($result['ok'])) {
                self::emitAfterUploadEvent([
                    'sourceType' => $sourceType,
                    'restBase' => $restBase,
                    'entityId' => $entityId,
                    'slotKind' => $slotKind,
                    'fieldName' => $fieldName,
                    'mode' => $result['mode'] ?? $mode,
                    'uploadedMediaId' => $result['uploadedMediaId'] ?? null,
                    'uploadedMediaUrl' => $result['uploadedMediaUrl'] ?? null,
                ]);
            }

            return $result;
        } finally {
            if ($cleanupTmp && $tmpPath !== null && is_file($tmpPath)) {
                @unlink($tmpPath);
            }
        }
    }

    /**
     * @param array<string, mixed>|null $uploadedFileEntry
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private static function prepareTempImage(?array $uploadedFileEntry, array $params, string $requestedFileName): array
    {
        $maxBytes = Config::getMaxUploadBytes();
        $sysTmp = sys_get_temp_dir();
        if (is_string($sysTmp) && $sysTmp !== '' && is_dir($sysTmp) && is_writable($sysTmp)) {
            $tmpDir = rtrim($sysTmp, '/\\') . '/preseter_connector';
            if (!is_dir($tmpDir)) {
                @mkdir($tmpDir, 0700, true);
            }
        } else {
            $tmpDir = '';
        }
        if ($tmpDir === '' || !is_dir($tmpDir) || !is_writable($tmpDir)) {
            $tmpDir = rtrim((string) $_SERVER['DOCUMENT_ROOT'], '/') . '/upload/tmp/preseter_connector';
            if (!is_dir($tmpDir)) {
                @mkdir($tmpDir, 0755, true);
            }
            $htaccess = $tmpDir . '/.htaccess';
            if (is_dir($tmpDir) && !is_file($htaccess)) {
                @file_put_contents($htaccess, "Order deny,allow\nDeny from all\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n");
            }
        }

        $bytes = null;
        $origName = $requestedFileName;

        if (is_array($uploadedFileEntry) && isset($uploadedFileEntry['tmp_name']) && is_uploaded_file($uploadedFileEntry['tmp_name'])) {
            $err = (int) ($uploadedFileEntry['error'] ?? UPLOAD_ERR_OK);
            if ($err !== UPLOAD_ERR_OK) {
                return ['ok' => false, 'status' => 400, 'code' => 'UPLOAD_ERROR', 'error' => Loc::getMessage('PRESETER_IW_UPLOAD_ERROR', ['#CODE#' => $err]) ?: ('PHP upload error #' . $err)];
            }
            $size = (int) ($uploadedFileEntry['size'] ?? 0);
            if ($size <= 0 || $size > $maxBytes) {
                return ['ok' => false, 'status' => 413, 'code' => 'FILE_TOO_LARGE', 'error' => Loc::getMessage('PRESETER_IW_FILE_TOO_LARGE', ['#MB#' => round($maxBytes / 1048576)]) ?: 'File exceeds size limit.'];
            }
            $bytes = @file_get_contents($uploadedFileEntry['tmp_name']);
            if ($origName === '' && !empty($uploadedFileEntry['name'])) {
                $origName = Encoding::fromUtf8((string) $uploadedFileEntry['name']);
            }
        } elseif (!empty($params['fileBase64'])) {
            $rawB64 = (string) $params['fileBase64'];
            if (strpos($rawB64, ',') !== false && strpos($rawB64, 'data:') === 0) {
                $rawB64 = substr($rawB64, strpos($rawB64, ',') + 1);
            }
            $decoded = base64_decode($rawB64, true);
            if ($decoded === false || strlen($decoded) === 0) {
                return ['ok' => false, 'status' => 400, 'code' => 'INVALID_BASE64', 'error' => Loc::getMessage('PRESETER_IW_INVALID_BASE64') ?: 'Invalid base64 image data.'];
            }
            if (strlen($decoded) > $maxBytes) {
                return ['ok' => false, 'status' => 413, 'code' => 'FILE_TOO_LARGE', 'error' => Loc::getMessage('PRESETER_IW_FILE_TOO_LARGE', ['#MB#' => round($maxBytes / 1048576)]) ?: 'File exceeds size limit.'];
            }
            $bytes = $decoded;
        } else {
            return ['ok' => false, 'status' => 400, 'code' => 'NO_FILE', 'error' => Loc::getMessage('PRESETER_IW_NO_FILE') ?: 'No image file provided.'];
        }

        if (!is_string($bytes) || strlen($bytes) < 12) {
            return ['ok' => false, 'status' => 400, 'code' => 'INVALID_IMAGE', 'error' => Loc::getMessage('PRESETER_IW_INVALID_IMAGE') ?: 'Empty or corrupted image file.'];
        }

        $mime = self::sniffImageMime($bytes);
        if ($mime === null || !isset(self::ALLOWED_MIME_MAP[$mime])) {
            return ['ok' => false, 'status' => 400, 'code' => 'UNSUPPORTED_IMAGE_FORMAT', 'error' => Loc::getMessage('PRESETER_IW_UNSUPPORTED_FORMAT') ?: 'Only JPEG, PNG, WebP and GIF are supported.'];
        }

        $ext = self::ALLOWED_MIME_MAP[$mime];
        $safeFileName = self::sanitizeFileName($origName, $ext);
        $tmpPath = $tmpDir . '/ps_' . uniqid('', true) . '.' . $ext;
        if (@file_put_contents($tmpPath, $bytes) === false) {
            return ['ok' => false, 'status' => 500, 'code' => 'TMP_WRITE_FAILED', 'error' => Loc::getMessage('PRESETER_IW_TMP_WRITE_FAILED') ?: 'Failed to write temp file.'];
        }

        return [
            'ok' => true,
            'tmpPath' => $tmpPath,
            'cleanup' => true,
            'mimeType' => $mime,
            'fileName' => $safeFileName,
        ];
    }

    private static function sniffImageMime(string $bytes): ?string
    {
        if (substr($bytes, 0, 3) === "\xFF\xD8\xFF") {
            return 'image/jpeg';
        }
        if (substr($bytes, 0, 8) === "\x89PNG\r\n\x1A\n") {
            return 'image/png';
        }
        if (substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        if (substr($bytes, 0, 6) === 'GIF87a' || substr($bytes, 0, 6) === 'GIF89a') {
            return 'image/gif';
        }
        return null;
    }

    private static function sanitizeFileName(string $name, string $ext): string
    {
        $base = pathinfo(trim($name), PATHINFO_FILENAME);
        $base = preg_replace('/[^\p{L}\p{N}_\-]+/u', '-', (string) $base);
        $base = trim((string) $base, '-');
        if ($base === '') {
            $base = 'preseter-' . date('Ymd-His');
        }
        if (function_exists('mb_substr')) {
            $base = mb_substr($base, 0, 80);
        } else {
            $base = substr($base, 0, 80);
        }
        return $base . '.' . $ext;
    }

    /**
     * @return array<string, mixed>
     */
    private static function buildBitrixFileArray(
        string $tmpPath,
        string $mimeType,
        string $fileName,
        string $description,
        string $moduleId = 'iblock'
    ): array {
        $fileArray = \CFile::MakeFileArray($tmpPath, $mimeType);
        if (!is_array($fileArray)) {
            $fileArray = [
                'name' => $fileName,
                'tmp_name' => $tmpPath,
                'type' => $mimeType,
                'size' => (int) @filesize($tmpPath),
                'error' => 0,
            ];
        }
        $fileArray['name'] = $fileName;
        $fileArray['MODULE_ID'] = $moduleId;
        if ($description !== '') {
            $fileArray['description'] = $description;
        }
        return $fileArray;
    }

    /**
     * @return array<string, mixed>
     */
    private static function writeElementImage(
        int $iblockId,
        int $elementId,
        string $slotKind,
        string $mode,
        bool $dryRun,
        string $fieldName,
        ?int $galleryIndex,
        int $originalImageId,
        string $alt,
        ?string $tmpPath,
        ?string $mimeType,
        string $safeName
    ): array {
        if (!Loader::includeModule('iblock')) {
            return ['ok' => false, 'status' => 500, 'code' => 'NO_IBLOCK', 'error' => Loc::getMessage('PRESETER_IW_NO_IBLOCK') ?: 'Module iblock unavailable.'];
        }
        if ($iblockId <= 0 || !Config::isIblockAllowed($iblockId)) {
            return ['ok' => false, 'status' => 403, 'code' => 'IBLOCK_FORBIDDEN', 'error' => Loc::getMessage('PRESETER_IW_IBLOCK_FORBIDDEN', ['#ID#' => $iblockId]) ?: ('Iblock #' . $iblockId . ' forbidden.')];
        }

        $el = \CIBlockElement::GetList(
            [],
            ['IBLOCK_ID' => $iblockId, 'ID' => $elementId, 'CHECK_PERMISSIONS' => 'N'],
            false,
            false,
            ['ID', 'IBLOCK_ID', 'NAME', 'PREVIEW_PICTURE', 'DETAIL_PICTURE']
        )->Fetch();

        if (!is_array($el)) {
            return ['ok' => false, 'status' => 404, 'code' => 'ELEMENT_NOT_FOUND', 'error' => Loc::getMessage('PRESETER_IW_ELEMENT_NOT_FOUND', ['#ID#' => $elementId, '#IBLOCK_ID#' => $iblockId]) ?: ('Element #' . $elementId . ' not found.')];
        }

        $entityTitle = (string) ($el['NAME'] ?? ('#' . $elementId));

        // 1. PREVIEW_PICTURE or DETAIL_PICTURE
        if ($slotKind === 'bx_preview' || $slotKind === 'bx_detail') {
            $fieldKey = $slotKind === 'bx_preview' ? 'PREVIEW_PICTURE' : 'DETAIL_PICTURE';
            $slotHuman = $slotKind === 'bx_preview'
                ? (Loc::getMessage('PRESETER_IW_SLOT_PREVIEW') ?: 'preview picture')
                : (Loc::getMessage('PRESETER_IW_SLOT_DETAIL') ?: 'detail picture');

            if ($dryRun) {
                return [
                    'ok' => true,
                    'status' => 200,
                    'dryRun' => true,
                    'entityId' => (string) $elementId,
                    'entityTitle' => $entityTitle,
                    'slotKind' => $slotKind,
                    'writeCapability' => 'auto_replace',
                    'requiresManualRelink' => false,
                    'mode' => 'replace',
                    'uploadedMediaId' => null,
                    'uploadedMediaUrl' => null,
                    'summary' => Loc::getMessage('PRESETER_IW_DRY_ELEMENT_PIC', ['#SLOT#' => $slotHuman, '#TITLE#' => $entityTitle]) ?: 'Dry-run OK.',
                ];
            }

            $fileArray = self::buildBitrixFileArray((string) $tmpPath, (string) $mimeType, $safeName, $alt, 'iblock');
            $ibElement = new \CIBlockElement();
            if (!$ibElement->Update($elementId, [$fieldKey => $fileArray])) {
                return ['ok' => false, 'status' => 500, 'code' => 'UPDATE_FAILED', 'error' => Loc::getMessage('PRESETER_IW_UPDATE_ELEMENT_FAILED', ['#ERR#' => $ibElement->LAST_ERROR]) ?: ('Update failed: ' . $ibElement->LAST_ERROR)];
            }

            self::clearIblockCache($iblockId);

            $updated = \CIBlockElement::GetList(
                [],
                ['IBLOCK_ID' => $iblockId, 'ID' => $elementId, 'CHECK_PERMISSIONS' => 'N'],
                false,
                false,
                ['ID', $fieldKey]
            )->Fetch();

            $newFileId = (int) ($updated[$fieldKey] ?? 0);
            $newUrl = $newFileId > 0 ? Config::buildAbsoluteUrl(\CFile::GetPath($newFileId)) : null;

            return [
                'ok' => true,
                'status' => 200,
                'dryRun' => false,
                'entityId' => (string) $elementId,
                'entityTitle' => $entityTitle,
                'slotKind' => $slotKind,
                'writeCapability' => 'auto_replace',
                'requiresManualRelink' => false,
                'mode' => 'replace',
                'uploadedMediaId' => $newFileId > 0 ? (string) $newFileId : null,
                'uploadedMediaUrl' => $newUrl,
                'summary' => Loc::getMessage('PRESETER_IW_UPDATED_ELEMENT_PIC', ['#SLOT#' => $slotHuman, '#TITLE#' => $entityTitle]) ?: 'Updated.',
            ];
        }

        // 2. PROPERTY_TYPE = 'F' (single or multiple)
        if ($slotKind === 'bx_prop_file' || $slotKind === 'bx_prop_gallery') {
            if ($fieldName === '') {
                return ['ok' => false, 'status' => 400, 'code' => 'MISSING_PROPERTY_CODE', 'error' => Loc::getMessage('PRESETER_IW_MISSING_PROP_CODE') ?: 'Missing acfFieldName.'];
            }

            $propFilter = ['IBLOCK_ID' => $iblockId, 'PROPERTY_TYPE' => 'F'];
            if (ctype_digit($fieldName)) {
                $propFilter['ID'] = (int) $fieldName;
            } else {
                $propFilter['CODE'] = $fieldName;
            }
            $prop = \CIBlockProperty::GetList([], $propFilter)->Fetch();
            if (!is_array($prop)) {
                return ['ok' => false, 'status' => 404, 'code' => 'PROPERTY_NOT_FOUND', 'error' => Loc::getMessage('PRESETER_IW_PROP_NOT_FOUND', ['#FIELD#' => $fieldName, '#IBLOCK_ID#' => $iblockId]) ?: 'Property not found.'];
            }

            $propId = (int) $prop['ID'];
            $propCode = trim((string) ($prop['CODE'] ?? '')) !== '' ? (string) $prop['CODE'] : (string) $propId;
            $propName = (string) ($prop['NAME'] ?? $propCode);
            $isMultiple = ($prop['MULTIPLE'] ?? 'N') === 'Y';
            $effectiveMode = ($isMultiple && $mode === 'append') ? 'append' : 'replace';

            if ($dryRun) {
                $drySummary = $effectiveMode === 'append'
                    ? (Loc::getMessage('PRESETER_IW_DRY_PROP_APPEND', ['#PROP#' => $propName, '#TITLE#' => $entityTitle]) ?: 'Dry-run OK.')
                    : (Loc::getMessage('PRESETER_IW_DRY_PROP_REPLACE', ['#PROP#' => $propName, '#TITLE#' => $entityTitle]) ?: 'Dry-run OK.');
                return [
                    'ok' => true,
                    'status' => 200,
                    'dryRun' => true,
                    'entityId' => (string) $elementId,
                    'entityTitle' => $entityTitle,
                    'slotKind' => $slotKind,
                    'writeCapability' => 'auto_replace',
                    'requiresManualRelink' => false,
                    'mode' => $effectiveMode,
                    'uploadedMediaId' => null,
                    'uploadedMediaUrl' => null,
                    'summary' => $drySummary,
                ];
            }

            // Read existing values to preserve order & description
            $existingValues = [];
            $rsVals = \CIBlockElement::GetProperty(
                $iblockId,
                $elementId,
                ['sort' => 'asc', 'id' => 'asc'],
                ['ID' => $propId]
            );
            while ($pv = $rsVals->Fetch()) {
                $valFileId = (int) ($pv['VALUE'] ?? 0);
                if ($valFileId > 0) {
                    $existingValues[] = [
                        'propValueId' => (string) $pv['PROPERTY_VALUE_ID'],
                        'fileId' => $valFileId,
                        'description' => (string) ($pv['DESCRIPTION'] ?? ''),
                    ];
                }
            }

            if (!$isMultiple) {
                $targetDesc = $alt !== '' ? $alt : (!empty($existingValues[0]['description']) ? $existingValues[0]['description'] : '');
                $fileArray = self::buildBitrixFileArray((string) $tmpPath, (string) $mimeType, $safeName, $targetDesc, 'iblock');
                \CIBlockElement::SetPropertyValuesEx($elementId, $iblockId, [
                    $propCode => ['VALUE' => $fileArray, 'DESCRIPTION' => $targetDesc],
                ]);
            } elseif ($effectiveMode === 'append') {
                $fileArray = self::buildBitrixFileArray((string) $tmpPath, (string) $mimeType, $safeName, $alt, 'iblock');
                $payload = [];
                foreach ($existingValues as $ev) {
                    $payload[$ev['propValueId']] = [
                        'VALUE' => [
                            'name' => '',
                            'type' => '',
                            'tmp_name' => '',
                            'error' => UPLOAD_ERR_NO_FILE,
                            'size' => 0,
                            'del' => '',
                            'description' => $ev['description'],
                        ],
                        'DESCRIPTION' => $ev['description'],
                    ];
                }
                $payload['n0'] = [
                    'VALUE' => $fileArray,
                    'DESCRIPTION' => $alt,
                ];
                \CIBlockElement::SetPropertyValuesEx($elementId, $iblockId, [
                    $propCode => $payload,
                ]);
            } else {
                // Replace a specific item in a multiple gallery while preserving exact order & other descriptions
                $targetIdx = null;
                if ($originalImageId > 0) {
                    foreach ($existingValues as $i => $ev) {
                        if ($ev['fileId'] === $originalImageId) {
                            $targetIdx = $i;
                            break;
                        }
                    }
                }
                if ($targetIdx === null && $galleryIndex !== null && isset($existingValues[$galleryIndex])) {
                    $targetIdx = $galleryIndex;
                }

                $payload = [];
                foreach ($existingValues as $i => $ev) {
                    if ($targetIdx !== null && $i === $targetIdx) {
                        $targetDesc = $alt !== '' ? $alt : $ev['description'];
                        $fileArray = self::buildBitrixFileArray((string) $tmpPath, (string) $mimeType, $safeName, $targetDesc, 'iblock');
                        $payload[$ev['propValueId']] = [
                            'VALUE' => $fileArray,
                            'DESCRIPTION' => $targetDesc,
                        ];
                    } else {
                        $payload[$ev['propValueId']] = [
                            'VALUE' => [
                                'name' => '',
                                'type' => '',
                                'tmp_name' => '',
                                'error' => UPLOAD_ERR_NO_FILE,
                                'size' => 0,
                                'del' => '',
                                'description' => $ev['description'],
                            ],
                            'DESCRIPTION' => $ev['description'],
                        ];
                    }
                }
                if ($targetIdx === null) {
                    $fileArray = self::buildBitrixFileArray((string) $tmpPath, (string) $mimeType, $safeName, $alt, 'iblock');
                    $payload['n0'] = [
                        'VALUE' => $fileArray,
                        'DESCRIPTION' => $alt,
                    ];
                }
                \CIBlockElement::SetPropertyValuesEx($elementId, $iblockId, [
                    $propCode => $payload,
                ]);
            }

            self::clearIblockCache($iblockId);

            // Detect newly saved file ID
            $newFileId = 0;
            $rsAfter = \CIBlockElement::GetProperty(
                $iblockId,
                $elementId,
                ['sort' => 'asc', 'id' => 'asc'],
                ['ID' => $propId]
            );
            $afterList = [];
            while ($pv = $rsAfter->Fetch()) {
                $fid = (int) ($pv['VALUE'] ?? 0);
                if ($fid > 0) {
                    $afterList[] = $fid;
                }
            }
            $oldIds = array_column($existingValues, 'fileId');
            $diff = array_values(array_diff($afterList, $oldIds));
            if (!empty($diff)) {
                $newFileId = (int) end($diff);
            } elseif (!empty($afterList)) {
                $newFileId = (int) end($afterList);
            }

            $newUrl = $newFileId > 0 ? Config::buildAbsoluteUrl(\CFile::GetPath($newFileId)) : null;

            return [
                'ok' => true,
                'status' => 200,
                'dryRun' => false,
                'entityId' => (string) $elementId,
                'entityTitle' => $entityTitle,
                'slotKind' => $slotKind,
                'writeCapability' => 'auto_replace',
                'requiresManualRelink' => false,
                'mode' => $effectiveMode,
                'uploadedMediaId' => $newFileId > 0 ? (string) $newFileId : null,
                'uploadedMediaUrl' => $newUrl,
                'summary' => ($effectiveMode === 'append'
                    ? (Loc::getMessage('PRESETER_IW_PROP_APPENDED', ['#PROP#' => $propName, '#TITLE#' => $entityTitle]) ?: 'Appended.')
                    : (Loc::getMessage('PRESETER_IW_PROP_REPLACED', ['#PROP#' => $propName, '#TITLE#' => $entityTitle]) ?: 'Updated.')),
            ];
        }

        return ['ok' => false, 'status' => 400, 'code' => 'INVALID_SLOT_KIND', 'error' => Loc::getMessage('PRESETER_IW_INVALID_ELEMENT_SLOT', ['#SLOT#' => $slotKind]) ?: ('Unsupported slot: ' . $slotKind)];
    }

    /**
     * @return array<string, mixed>
     */
    private static function writeSectionImage(
        int $iblockId,
        int $sectionId,
        string $slotKind,
        string $mode,
        bool $dryRun,
        string $fieldName,
        ?int $galleryIndex,
        int $originalImageId,
        string $alt,
        ?string $tmpPath,
        ?string $mimeType,
        string $safeName
    ): array {
        if (!Loader::includeModule('iblock')) {
            return ['ok' => false, 'status' => 500, 'code' => 'NO_IBLOCK', 'error' => Loc::getMessage('PRESETER_IW_NO_IBLOCK') ?: 'Module iblock unavailable.'];
        }
        if ($iblockId <= 0 || !Config::isIblockAllowed($iblockId)) {
            return ['ok' => false, 'status' => 403, 'code' => 'IBLOCK_FORBIDDEN', 'error' => Loc::getMessage('PRESETER_IW_IBLOCK_FORBIDDEN', ['#ID#' => $iblockId]) ?: ('Iblock #' . $iblockId . ' forbidden.')];
        }

        $select = ['ID', 'IBLOCK_ID', 'NAME', 'PICTURE', 'DETAIL_PICTURE'];
        if ($slotKind === 'bx_section_uf' && $fieldName !== '') {
            if (!preg_match('/^UF_[A-Z0-9_]{1,50}$/', $fieldName)) {
                return ['ok' => false, 'status' => 400, 'code' => 'INVALID_UF_CODE', 'error' => Loc::getMessage('PRESETER_IW_INVALID_UF_CODE') ?: 'Invalid section UF code.'];
            }
            $select[] = $fieldName;
        }
        $sec = \CIBlockSection::GetList(
            [],
            ['IBLOCK_ID' => $iblockId, 'ID' => $sectionId, 'CHECK_PERMISSIONS' => 'N'],
            false,
            $select
        )->Fetch();

        if (!is_array($sec)) {
            return ['ok' => false, 'status' => 404, 'code' => 'SECTION_NOT_FOUND', 'error' => Loc::getMessage('PRESETER_IW_SECTION_NOT_FOUND', ['#ID#' => $sectionId]) ?: ('Section #' . $sectionId . ' not found.')];
        }

        $entityTitle = (string) ($sec['NAME'] ?? (Loc::getMessage('PRESETER_IW_SECTION_FALLBACK', ['#ID#' => $sectionId]) ?: ('Section #' . $sectionId)));

        if ($slotKind === 'bx_preview' || $slotKind === 'bx_detail') {
            $fieldKey = $slotKind === 'bx_preview' ? 'PICTURE' : 'DETAIL_PICTURE';
            if ($dryRun) {
                return [
                    'ok' => true,
                    'status' => 200,
                    'dryRun' => true,
                    'entityId' => (string) $sectionId,
                    'entityTitle' => $entityTitle,
                    'slotKind' => $slotKind,
                    'writeCapability' => 'auto_replace',
                    'requiresManualRelink' => false,
                    'mode' => 'replace',
                    'uploadedMediaId' => null,
                    'uploadedMediaUrl' => null,
                    'summary' => Loc::getMessage('PRESETER_IW_DRY_SECTION_PIC', ['#TITLE#' => $entityTitle]) ?: 'Dry-run OK.',
                ];
            }

            $fileArray = self::buildBitrixFileArray((string) $tmpPath, (string) $mimeType, $safeName, $alt, 'iblock');
            $bs = new \CIBlockSection();
            if (!$bs->Update($sectionId, [$fieldKey => $fileArray])) {
                return ['ok' => false, 'status' => 500, 'code' => 'SECTION_UPDATE_FAILED', 'error' => Loc::getMessage('PRESETER_IW_UPDATE_SECTION_FAILED', ['#ERR#' => $bs->LAST_ERROR]) ?: ('Section update failed: ' . $bs->LAST_ERROR)];
            }

            self::clearIblockCache($iblockId);

            $updated = \CIBlockSection::GetList(
                [],
                ['IBLOCK_ID' => $iblockId, 'ID' => $sectionId, 'CHECK_PERMISSIONS' => 'N'],
                false,
                ['ID', $fieldKey]
            )->Fetch();
            $newFileId = (int) ($updated[$fieldKey] ?? 0);

            return [
                'ok' => true,
                'status' => 200,
                'dryRun' => false,
                'entityId' => (string) $sectionId,
                'entityTitle' => $entityTitle,
                'slotKind' => $slotKind,
                'writeCapability' => 'auto_replace',
                'requiresManualRelink' => false,
                'mode' => 'replace',
                'uploadedMediaId' => $newFileId > 0 ? (string) $newFileId : null,
                'uploadedMediaUrl' => $newFileId > 0 ? Config::buildAbsoluteUrl(\CFile::GetPath($newFileId)) : null,
                'summary' => Loc::getMessage('PRESETER_IW_UPDATED_SECTION_PIC', ['#TITLE#' => $entityTitle]) ?: 'Updated.',
            ];
        }

        if ($slotKind === 'bx_section_uf') {
            if ($fieldName === '') {
                return ['ok' => false, 'status' => 400, 'code' => 'MISSING_UF_CODE', 'error' => Loc::getMessage('PRESETER_IW_MISSING_UF_CODE') ?: 'Missing section UF code.'];
            }
            $ufMeta = self::findUserFileField('IBLOCK_' . $iblockId . '_SECTION', $fieldName);
            if ($ufMeta === null) {
                return ['ok' => false, 'status' => 404, 'code' => 'UF_NOT_FOUND', 'error' => Loc::getMessage('PRESETER_IW_SECTION_UF_NOT_FOUND', ['#FIELD#' => $fieldName, '#IBLOCK_ID#' => $iblockId]) ?: 'Section UF not found.'];
            }

            $isMultiple = (bool) $ufMeta['multiple'];
            $effectiveMode = ($isMultiple && $mode === 'append') ? 'append' : 'replace';

            if ($dryRun) {
                return [
                    'ok' => true,
                    'status' => 200,
                    'dryRun' => true,
                    'entityId' => (string) $sectionId,
                    'entityTitle' => $entityTitle,
                    'slotKind' => $slotKind,
                    'writeCapability' => 'auto_replace',
                    'requiresManualRelink' => false,
                    'mode' => $effectiveMode,
                    'uploadedMediaId' => null,
                    'uploadedMediaUrl' => null,
                    'summary' => Loc::getMessage('PRESETER_IW_DRY_SECTION_UF', ['#FIELD#' => $ufMeta['name'], '#TITLE#' => $entityTitle]) ?: 'Dry-run OK.',
                ];
            }

            $newFileArray = self::buildBitrixFileArray((string) $tmpPath, (string) $mimeType, $safeName, $alt, 'iblock');
            $payloadValue = self::buildUserFieldUpdateValue(
                $sec[$fieldName] ?? null,
                $isMultiple,
                $effectiveMode,
                $originalImageId,
                $galleryIndex,
                $newFileArray
            );

            $bs = new \CIBlockSection();
            if (!$bs->Update($sectionId, [$fieldName => $payloadValue])) {
                return ['ok' => false, 'status' => 500, 'code' => 'SECTION_UF_UPDATE_FAILED', 'error' => Loc::getMessage('PRESETER_IW_UPDATE_SECTION_UF_FAILED', ['#ERR#' => $bs->LAST_ERROR]) ?: ('Section UF update failed: ' . $bs->LAST_ERROR)];
            }

            self::clearIblockCache($iblockId);

            $updated = \CIBlockSection::GetList(
                [],
                ['IBLOCK_ID' => $iblockId, 'ID' => $sectionId, 'CHECK_PERMISSIONS' => 'N'],
                false,
                ['ID', $fieldName]
            )->Fetch();
            $newFileId = self::extractLatestFileId($updated[$fieldName] ?? null, $sec[$fieldName] ?? null);

            return [
                'ok' => true,
                'status' => 200,
                'dryRun' => false,
                'entityId' => (string) $sectionId,
                'entityTitle' => $entityTitle,
                'slotKind' => $slotKind,
                'writeCapability' => 'auto_replace',
                'requiresManualRelink' => false,
                'mode' => $effectiveMode,
                'uploadedMediaId' => $newFileId > 0 ? (string) $newFileId : null,
                'uploadedMediaUrl' => $newFileId > 0 ? Config::buildAbsoluteUrl(\CFile::GetPath($newFileId)) : null,
                'summary' => Loc::getMessage('PRESETER_IW_UPDATED_SECTION_UF', ['#FIELD#' => $ufMeta['name'], '#TITLE#' => $entityTitle]) ?: 'Updated.',
            ];
        }

        return ['ok' => false, 'status' => 400, 'code' => 'INVALID_SLOT_KIND', 'error' => Loc::getMessage('PRESETER_IW_INVALID_SECTION_SLOT', ['#SLOT#' => $slotKind]) ?: ('Unsupported section slot: ' . $slotKind)];
    }

    /**
     * @return array<string, mixed>
     */
    private static function writeHlBlockImage(
        int $hlId,
        int $itemId,
        string $mode,
        bool $dryRun,
        string $fieldName,
        ?int $galleryIndex,
        int $originalImageId,
        string $alt,
        ?string $tmpPath,
        ?string $mimeType,
        string $safeName
    ): array {
        if (!Loader::includeModule('highloadblock')) {
            return ['ok' => false, 'status' => 500, 'code' => 'NO_HLBLOCK', 'error' => Loc::getMessage('PRESETER_IW_NO_HLBLOCK') ?: 'Module highloadblock unavailable.'];
        }
        if ($hlId <= 0 || !Config::isHlBlockAllowed($hlId)) {
            return ['ok' => false, 'status' => 403, 'code' => 'HLBLOCK_FORBIDDEN', 'error' => Loc::getMessage('PRESETER_IW_HLBLOCK_FORBIDDEN', ['#ID#' => $hlId]) ?: 'Highload-block forbidden.'];
        }
        if ($fieldName === '') {
            return ['ok' => false, 'status' => 400, 'code' => 'MISSING_UF_CODE', 'error' => Loc::getMessage('PRESETER_IW_MISSING_HL_UF_CODE') ?: 'Missing HL UF code.'];
        }

        $hl = \Bitrix\Highloadblock\HighloadBlockTable::getById($hlId)->fetch();
        if (!is_array($hl)) {
            return ['ok' => false, 'status' => 404, 'code' => 'HLBLOCK_NOT_FOUND', 'error' => Loc::getMessage('PRESETER_IW_HLBLOCK_NOT_FOUND', ['#ID#' => $hlId]) ?: 'Highload-block not found.'];
        }

        $ufMeta = self::findUserFileField('HLBLOCK_' . $hlId, $fieldName);
        if ($ufMeta === null) {
            return ['ok' => false, 'status' => 404, 'code' => 'UF_NOT_FOUND', 'error' => Loc::getMessage('PRESETER_IW_HL_UF_NOT_FOUND', ['#FIELD#' => $fieldName, '#ID#' => $hlId]) ?: 'HL UF field not found.'];
        }

        $entity = \Bitrix\Highloadblock\HighloadBlockTable::compileEntity($hl);
        $dataClass = $entity->getDataClass();
        $row = $dataClass::getById($itemId)->fetch();
        if (!is_array($row)) {
            return ['ok' => false, 'status' => 404, 'code' => 'HL_ITEM_NOT_FOUND', 'error' => Loc::getMessage('PRESETER_IW_HL_ITEM_NOT_FOUND', ['#ID#' => $itemId]) ?: 'HL item not found.'];
        }

        $entityTitle = (string) ($row['UF_NAME'] ?? $row['UF_TITLE'] ?? ($hl['NAME'] . ' #' . $itemId));
        $isMultiple = (bool) $ufMeta['multiple'];
        $effectiveMode = ($isMultiple && $mode === 'append') ? 'append' : 'replace';

        if ($dryRun) {
            return [
                'ok' => true,
                'status' => 200,
                'dryRun' => true,
                'entityId' => (string) $itemId,
                'entityTitle' => $entityTitle,
                'slotKind' => 'bx_hl_file',
                'writeCapability' => 'auto_replace',
                'requiresManualRelink' => false,
                'mode' => $effectiveMode,
                'uploadedMediaId' => null,
                'uploadedMediaUrl' => null,
                'summary' => Loc::getMessage('PRESETER_IW_DRY_HL', ['#FIELD#' => $ufMeta['name'], '#TITLE#' => $entityTitle]) ?: 'Dry-run OK.',
            ];
        }

        $newFileArray = self::buildBitrixFileArray((string) $tmpPath, (string) $mimeType, $safeName, $alt, 'highloadblock');
        $payloadValue = self::buildUserFieldUpdateValue(
            $row[$fieldName] ?? null,
            $isMultiple,
            $effectiveMode,
            $originalImageId,
            $galleryIndex,
            $newFileArray
        );

        $updateResult = $dataClass::update($itemId, [$fieldName => $payloadValue]);
        if (!$updateResult->isSuccess()) {
            return [
                'ok' => false,
                'status' => 500,
                'code' => 'HL_UPDATE_FAILED',
                'error' => Loc::getMessage('PRESETER_IW_UPDATE_HL_FAILED', ['#ERR#' => implode('; ', $updateResult->getErrorMessages())]) ?: 'HL update failed.',
            ];
        }

        $after = $dataClass::getById($itemId)->fetch();
        $newFileId = self::extractLatestFileId($after[$fieldName] ?? null, $row[$fieldName] ?? null);

        return [
            'ok' => true,
            'status' => 200,
            'dryRun' => false,
            'entityId' => (string) $itemId,
            'entityTitle' => $entityTitle,
            'slotKind' => 'bx_hl_file',
            'writeCapability' => 'auto_replace',
            'requiresManualRelink' => false,
            'mode' => $effectiveMode,
            'uploadedMediaId' => $newFileId > 0 ? (string) $newFileId : null,
            'uploadedMediaUrl' => $newFileId > 0 ? Config::buildAbsoluteUrl(\CFile::GetPath($newFileId)) : null,
            'summary' => Loc::getMessage('PRESETER_IW_UPDATED_HL', ['#FIELD#' => $ufMeta['name'], '#TITLE#' => $entityTitle]) ?: 'Updated.',
        ];
    }

    /**
     * @return array{code: string, name: string, multiple: bool}|null
     */
    private static function findUserFileField(string $entityId, string $code): ?array
    {
        foreach (Discovery::getUserFileFieldsByEntity($entityId) as $field) {
            if ($field['code'] === $code) {
                return $field;
            }
        }
        return null;
    }

    /**
     * Builds the update value for single or multiple UF_* file fields.
     *
     * @param mixed $existingRaw
     * @param array<string, mixed> $newFileArray
     * @return mixed
     */
    private static function buildUserFieldUpdateValue(
        $existingRaw,
        bool $isMultiple,
        string $mode,
        int $originalImageId,
        ?int $galleryIndex,
        array $newFileArray
    ) {
        if (!$isMultiple) {
            return $newFileArray;
        }

        $existingIds = [];
        if (is_array($existingRaw)) {
            foreach ($existingRaw as $id) {
                $intId = (int) $id;
                if ($intId > 0) {
                    $existingIds[] = $intId;
                }
            }
        } elseif ((int) $existingRaw > 0) {
            $existingIds[] = (int) $existingRaw;
        }

        if ($mode === 'append' || empty($existingIds)) {
            $result = $existingIds;
            $result[] = $newFileArray;
            return $result;
        }

        $targetIdx = null;
        if ($originalImageId > 0) {
            $found = array_search($originalImageId, $existingIds, true);
            if ($found !== false) {
                $targetIdx = (int) $found;
            }
        }
        if ($targetIdx === null && $galleryIndex !== null && isset($existingIds[$galleryIndex])) {
            $targetIdx = $galleryIndex;
        }

        if ($targetIdx === null) {
            $result = $existingIds;
            $result[] = $newFileArray;
            return $result;
        }

        $result = [];
        foreach ($existingIds as $i => $oldId) {
            if ($i === $targetIdx) {
                $result[] = ['old_id' => $oldId, 'del' => 'Y'];
                $result[] = $newFileArray;
            } else {
                $result[] = $oldId;
            }
        }
        return $result;
    }

    /**
     * @param mixed $afterRaw
     * @param mixed $beforeRaw
     */
    private static function extractLatestFileId($afterRaw, $beforeRaw): int
    {
        $afterIds = is_array($afterRaw) ? array_map('intval', $afterRaw) : [(int) $afterRaw];
        $beforeIds = is_array($beforeRaw) ? array_map('intval', $beforeRaw) : [(int) $beforeRaw];
        $afterIds = array_values(array_filter($afterIds, static function ($v) { return $v > 0; }));
        $beforeIds = array_values(array_filter($beforeIds, static function ($v) { return $v > 0; }));

        $diff = array_values(array_diff($afterIds, $beforeIds));
        if (!empty($diff)) {
            return (int) end($diff);
        }
        return !empty($afterIds) ? (int) end($afterIds) : 0;
    }

    /**
     * Emits a standard Bitrix D7 event so custom/self-written modules can react
     * to image updates (custom cache invalidation, CDN purge, custom tables).
     *
     * @param array<string, mixed> $payload
     */
    private static function emitAfterUploadEvent(array $payload): void
    {
        try {
            $event = new Event(Config::MODULE_ID, 'OnAfterImageUpload', $payload);
            $event->send();
        } catch (\Throwable $e) {
            // Never break upload response due to third-party event handler
        }
    }

    private static function clearIblockCache(int $iblockId): void
    {
        \CIBlock::clearIblockTagCache($iblockId);
        try {
            $taggedCache = Application::getInstance()->getTaggedCache();
            $taggedCache->clearByTag('iblock_id_' . $iblockId);
        } catch (\Throwable $e) {
            // ignore on older Bitrix versions
        }
    }
}
