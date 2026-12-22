<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

use Bitrix\Main\Config\Option;
use Bitrix\Main\HttpApplication;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Preseter\Connector\Config;
use Preseter\Connector\Discovery;
use Preseter\Connector\Encoding;

$moduleId = 'preseter.connector';
Loc::loadMessages(__FILE__);

$moduleAccess = $APPLICATION->GetGroupRight($moduleId);
if ($moduleAccess < 'R') {
    $APPLICATION->AuthForm(Loc::getMessage('PRESETER_OPT_NO_RIGHTS'));
    return;
}

if (!Loader::includeModule($moduleId)) {
    return;
}

$request = HttpApplication::getInstance()->getContext()->getRequest();
$canWrite = $moduleAccess >= 'W';
$notice = null;

if ($request->isPost() && check_bitrix_sessid() && $canWrite) {
    if ($request->getPost('regenerate_key') === 'Y') {
        Config::regenerateApiKey();
        $notice = Loc::getMessage('PRESETER_OPT_KEY_REGENERATED');
    } elseif ($request->getPost('save_settings') === 'Y') {
        Option::set($moduleId, 'enabled', $request->getPost('enabled') === 'Y' ? 'Y' : 'N');
        Option::set($moduleId, 'allow_all_iblocks', $request->getPost('allow_all_iblocks') === 'Y' ? 'Y' : 'N');
        Option::set($moduleId, 'allow_sections', $request->getPost('allow_sections') === 'Y' ? 'Y' : 'N');
        Option::set($moduleId, 'allow_hlblocks', $request->getPost('allow_hlblocks') === 'Y' ? 'Y' : 'N');

        $maxMb = (int) $request->getPost('max_upload_mb');
        if ($maxMb < 1) {
            $maxMb = 1;
        } elseif ($maxMb > 100) {
            $maxMb = 100;
        }
        Option::set($moduleId, 'max_upload_mb', (string) $maxMb);

        $rawIblocks = $request->getPost('allowed_iblocks');
        $cleanIblocks = [];
        if (is_array($rawIblocks)) {
            foreach ($rawIblocks as $id) {
                $intId = (int) $id;
                if ($intId > 0) {
                    $cleanIblocks[] = $intId;
                }
            }
        }
        Option::set($moduleId, 'allowed_iblocks', implode(',', array_unique($cleanIblocks)));

        $rawHl = $request->getPost('allowed_hlblocks');
        $cleanHl = [];
        if (is_array($rawHl)) {
            foreach ($rawHl as $id) {
                $intId = (int) $id;
                if ($intId > 0) {
                    $cleanHl[] = $intId;
                }
            }
        }
        Option::set($moduleId, 'allowed_hlblocks', implode(',', array_unique($cleanHl)));

        $notice = Loc::getMessage('PRESETER_OPT_SAVED');
    }
}

$enabled = Config::isEnabled();
$apiKey = $canWrite ? Config::getApiKey() : '';
$apiKeyDisplay = $canWrite ? $apiKey : str_repeat('*', 24);
$allowAllIblocks = Config::isAllowAllIblocks();
$allowedIblocks = Config::getAllowedIblockIds();
$allowSections = Config::isSectionsAllowed();
$allowHlBlocks = Config::isHlBlocksAllowed();
$allowedHlBlocks = Config::getAllowedHlBlockIds();
$maxUploadMb = (int) round(Config::getMaxUploadBytes() / 1048576);
$siteOrigin = Config::getSiteOrigin();
$endpointUrl = $siteOrigin . '/bitrix/services/' . $moduleId . '/api.php';

$hasCatalog = Loader::includeModule('catalog');
$allIblocks = Discovery::discoverIblocks($hasCatalog, false);
$allHlBlocks = Discovery::discoverHlBlocks(false);

if ($notice !== null) {
    \CAdminMessage::ShowNote($notice);
}

$aTabs = [
    [
        'DIV' => 'preseter_main',
        'TAB' => Loc::getMessage('PRESETER_OPT_TAB_MAIN'),
        'TITLE' => Loc::getMessage('PRESETER_OPT_TAB_MAIN_TITLE'),
    ],
    [
        'DIV' => 'preseter_sources',
        'TAB' => Loc::getMessage('PRESETER_OPT_TAB_SOURCES'),
        'TITLE' => Loc::getMessage('PRESETER_OPT_TAB_SOURCES_TITLE'),
    ],
];

$tabControl = new \CAdminTabControl('preseterConnectorTabControl', $aTabs);
$formAction = $APPLICATION->GetCurPage() . '?mid=' . urlencode($moduleId) . '&lang=' . urlencode(LANGUAGE_ID);
?>
<form method="post" action="<?= htmlspecialcharsbx($formAction) ?>">
    <?= bitrix_sessid_post() ?>
    <?php $tabControl->Begin(); ?>

    <?php $tabControl->BeginNextTab(); ?>
    <tr>
        <td width="40%"><?= Loc::getMessage('PRESETER_OPT_ENABLED') ?>:</td>
        <td width="60%">
            <input type="checkbox" name="enabled" value="Y" <?= $enabled ? 'checked' : '' ?> <?= $canWrite ? '' : 'disabled' ?>>
        </td>
    </tr>
    <tr>
        <td width="40%"><?= Loc::getMessage('PRESETER_OPT_SITE_URL') ?>:</td>
        <td width="60%">
            <input type="text" id="preseter_site_url_input" value="<?= htmlspecialcharsbx($siteOrigin) ?>" size="44" readonly onclick="this.select();" style="font-family: monospace;">
            <button type="button" class="adm-btn" onclick="preseterCopyField('preseter_site_url_input', this)"><?= Loc::getMessage('PRESETER_OPT_COPY') ?></button>
        </td>
    </tr>
    <tr>
        <td width="40%" valign="top"><?= Loc::getMessage('PRESETER_OPT_API_KEY') ?>:</td>
        <td width="60%">
            <input type="text" id="preseter_api_key_input" value="<?= htmlspecialcharsbx($apiKeyDisplay) ?>" size="44" readonly <?= $canWrite ? 'onclick="this.select();"' : 'disabled' ?> style="font-family: monospace;">
            <?php if ($canWrite): ?>
                <button type="button" class="adm-btn" onclick="preseterCopyField('preseter_api_key_input', this)"><?= Loc::getMessage('PRESETER_OPT_COPY') ?></button>
                <div style="margin-top: 8px;">
                    <button
                        type="submit"
                        name="regenerate_key"
                        value="Y"
                        class="adm-btn"
                        onclick="return confirm('<?= htmlspecialcharsbx(Loc::getMessage('PRESETER_OPT_REGENERATE_CONFIRM')) ?>');"
                    ><?= Loc::getMessage('PRESETER_OPT_REGENERATE_KEY') ?></button>
                    <a
                        href="https://preseter.ru/app/account/integrations?connect=bitrix"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="adm-btn adm-btn-save"
                        style="margin-left: 8px; text-decoration: none;"
                    ><?= Loc::getMessage('PRESETER_OPT_OPEN_PRESETER') ?></a>
                </div>
                <div style="margin-top: 6px; color: #666; font-size: 12px;">
                    <?= Loc::getMessage('PRESETER_OPT_API_KEY_HINT') ?>
                </div>
            <?php else: ?>
                <div style="margin-top: 6px; color: #666; font-size: 12px;">
                    <?= htmlspecialcharsbx(Loc::getMessage('PRESETER_OPT_API_KEY_HIDDEN')) ?>
                </div>
            <?php endif; ?>
        </td>
    </tr>
    <tr>
        <td width="40%"><?= Loc::getMessage('PRESETER_OPT_MAX_UPLOAD_MB') ?>:</td>
        <td width="60%">
            <input type="number" name="max_upload_mb" min="1" max="100" value="<?= (int) $maxUploadMb ?>" <?= $canWrite ? '' : 'disabled' ?>>
        </td>
    </tr>

    <tr class="heading">
        <td colspan="2"><?= Loc::getMessage('PRESETER_OPT_DIAG_TITLE') ?></td>
    </tr>
    <tr>
        <td><?= Loc::getMessage('PRESETER_OPT_DIAG_PHP') ?>:</td>
        <td><code><?= htmlspecialcharsbx(PHP_VERSION) ?></code></td>
    </tr>
    <tr>
        <td><?= Loc::getMessage('PRESETER_OPT_DIAG_CHARSET') ?>:</td>
        <td><code><?= htmlspecialcharsbx(Encoding::getSiteCharset()) ?></code></td>
    </tr>
    <tr>
        <td><?= Loc::getMessage('PRESETER_OPT_DIAG_WEBP') ?>:</td>
        <td><?= Discovery::supportsWebp() ? Loc::getMessage('PRESETER_OPT_YES') : Loc::getMessage('PRESETER_OPT_NO') ?></td>
    </tr>
    <tr>
        <td><?= Loc::getMessage('PRESETER_OPT_DIAG_IBLOCKS') ?>:</td>
        <td><?= count($allIblocks) ?></td>
    </tr>
    <tr>
        <td><?= Loc::getMessage('PRESETER_OPT_DIAG_HLBLOCKS') ?>:</td>
        <td><?= count($allHlBlocks) ?></td>
    </tr>
    <tr>
        <td><?= Loc::getMessage('PRESETER_OPT_ENDPOINT_URL') ?>:</td>
        <td><code style="font-size: 11px; color: #555;"><?= htmlspecialcharsbx($endpointUrl) ?></code></td>
    </tr>
    <tr>
        <td colspan="2" style="padding-top: 12px;">
            <div class="adm-info-message" style="margin: 0;">
                <?= Loc::getMessage('PRESETER_OPT_1C_WARNING') ?>
            </div>
        </td>
    </tr>

    <?php $tabControl->BeginNextTab(); ?>
    <tr>
        <td width="40%"><?= Loc::getMessage('PRESETER_OPT_ALLOW_ALL_IBLOCKS') ?>:</td>
        <td width="60%">
            <input type="checkbox" name="allow_all_iblocks" value="Y" <?= $allowAllIblocks ? 'checked' : '' ?> <?= $canWrite ? '' : 'disabled' ?>>
        </td>
    </tr>
    <tr>
        <td width="40%" valign="top"><?= Loc::getMessage('PRESETER_OPT_ALLOWED_IBLOCKS') ?>:</td>
        <td width="60%">
            <?php foreach ($allIblocks as $ib): ?>
                <?php
                $ibId = (int) $ib['id'];
                $checked = $allowAllIblocks || in_array($ibId, $allowedIblocks, true);
                $tags = [];
                if (!empty($ib['isSku'])) {
                    $tags[] = Loc::getMessage('PRESETER_OPT_TAG_SKU');
                } elseif (!empty($ib['isCatalog'])) {
                    $tags[] = Loc::getMessage('PRESETER_OPT_TAG_CATALOG');
                }
                if (!empty($ib['fileProperties'])) {
                    $tags[] = Loc::getMessage('PRESETER_OPT_TAG_PROPS') . ': ' . count($ib['fileProperties']);
                }
                $meta = !empty($tags) ? ' (' . implode(', ', $tags) . ')' : '';
                ?>
                <label style="display: block; margin-bottom: 5px;">
                    <input
                        type="checkbox"
                        name="allowed_iblocks[]"
                        value="<?= $ibId ?>"
                        <?= $checked ? 'checked' : '' ?>
                        <?= $canWrite ? '' : 'disabled' ?>
                    >
                    [<?= $ibId ?>] <?= htmlspecialcharsbx($ib['name']) ?><span style="color: #666;"><?= htmlspecialcharsbx($meta) ?></span>
                </label>
            <?php endforeach; ?>
        </td>
    </tr>
    <tr>
        <td width="40%"><?= Loc::getMessage('PRESETER_OPT_ALLOW_SECTIONS') ?>:</td>
        <td width="60%">
            <input type="checkbox" name="allow_sections" value="Y" <?= $allowSections ? 'checked' : '' ?> <?= $canWrite ? '' : 'disabled' ?>>
        </td>
    </tr>
    <tr>
        <td width="40%"><?= Loc::getMessage('PRESETER_OPT_ALLOW_HLBLOCKS') ?>:</td>
        <td width="60%">
            <input type="checkbox" name="allow_hlblocks" value="Y" <?= $allowHlBlocks ? 'checked' : '' ?> <?= $canWrite ? '' : 'disabled' ?>>
        </td>
    </tr>
    <?php if (!empty($allHlBlocks)): ?>
        <tr>
            <td width="40%" valign="top"><?= Loc::getMessage('PRESETER_OPT_ALLOWED_HLBLOCKS') ?>:</td>
            <td width="60%">
                <?php foreach ($allHlBlocks as $hl): ?>
                    <?php
                    $hlId = (int) $hl['id'];
                    $checked = in_array($hlId, $allowedHlBlocks, true);
                    ?>
                    <label style="display: block; margin-bottom: 5px;">
                        <input
                            type="checkbox"
                            name="allowed_hlblocks[]"
                            value="<?= $hlId ?>"
                            <?= $checked ? 'checked' : '' ?>
                            <?= $canWrite ? '' : 'disabled' ?>
                        >
                        [<?= $hlId ?>] <?= htmlspecialcharsbx($hl['name']) ?> (<?= (int) $hl['itemsCount'] ?>)
                    </label>
                <?php endforeach; ?>
            </td>
        </tr>
    <?php endif; ?>

    <?php $tabControl->Buttons(); ?>
    <?php if ($canWrite): ?>
        <button type="submit" name="save_settings" value="Y" class="adm-btn-save">
            <?= Loc::getMessage('PRESETER_OPT_SAVE') ?>
        </button>
    <?php endif; ?>
    <?php $tabControl->End(); ?>
</form>
<script>
function preseterCopyField(inputId, btn) {
    var el = document.getElementById(inputId);
    if (!el) return;
    el.select();
    el.setSelectionRange(0, 99999);
    var orig = btn.innerText;
    var copiedLabel = '<?= \CUtil::JSEscape(Loc::getMessage('PRESETER_OPT_COPIED')) ?>';
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(el.value).then(function() {
            btn.innerText = copiedLabel;
            setTimeout(function() { btn.innerText = orig; }, 1500);
        });
    } else {
        document.execCommand('copy');
        btn.innerText = copiedLabel;
        setTimeout(function() { btn.innerText = orig; }, 1500);
    }
}
</script>
