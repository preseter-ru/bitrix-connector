<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

use Bitrix\Main\Config\Option;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;

Loc::loadMessages(__FILE__);

class preseter_connector extends CModule
{
    public $MODULE_ID = 'preseter.connector';
    public $MODULE_VERSION;
    public $MODULE_VERSION_DATE;
    public $MODULE_NAME;
    public $MODULE_DESCRIPTION;
    public $PARTNER_NAME;
    public $PARTNER_URI;

    public function __construct()
    {
        $arModuleVersion = [];
        include __DIR__ . '/version.php';

        $this->MODULE_VERSION = $arModuleVersion['VERSION'] ?? '1.0.0';
        $this->MODULE_VERSION_DATE = $arModuleVersion['VERSION_DATE'] ?? '2026-12-22 12:00:00';
        $this->MODULE_NAME = Loc::getMessage('PRESETER_CONNECTOR_MODULE_NAME');
        $this->MODULE_DESCRIPTION = Loc::getMessage('PRESETER_CONNECTOR_MODULE_DESC');
        $this->PARTNER_NAME = Loc::getMessage('PRESETER_CONNECTOR_PARTNER_NAME');
        $this->PARTNER_URI = Loc::getMessage('PRESETER_CONNECTOR_PARTNER_URI');
    }

    public function DoInstall()
    {
        global $APPLICATION;

        if (version_compare(PHP_VERSION, '7.4.0', '<') || !CheckVersion(ModuleManager::getVersion('main'), '18.0.0')) {
            $APPLICATION->ThrowException(Loc::getMessage('PRESETER_CONNECTOR_INSTALL_ERROR_VERSION'));
            return false;
        }

        ModuleManager::registerModule($this->MODULE_ID);
        $this->InstallFiles();
        $this->initDefaultOptions();

        return true;
    }

    public function DoUninstall()
    {
        $this->UnInstallFiles();
        Option::delete($this->MODULE_ID);
        ModuleManager::unRegisterModule($this->MODULE_ID);

        return true;
    }

    public function InstallFiles()
    {
        CopyDirFiles(
            __DIR__ . '/services',
            $_SERVER['DOCUMENT_ROOT'] . '/bitrix/services/' . $this->MODULE_ID,
            true,
            true
        );

        return true;
    }

    public function UnInstallFiles()
    {
        DeleteDirFilesEx('/bitrix/services/' . $this->MODULE_ID);

        return true;
    }

    private function initDefaultOptions(): void
    {
        $existingKey = (string) Option::get($this->MODULE_ID, 'api_key', '');
        if ($existingKey === '') {
            try {
                $key = 'psbx_' . bin2hex(random_bytes(24));
            } catch (\Throwable $e) {
                $key = 'psbx_' . hash('sha256', uniqid('', true) . microtime(true) . mt_rand());
            }
            Option::set($this->MODULE_ID, 'api_key', $key);
        }

        if (Option::get($this->MODULE_ID, 'enabled', '') === '') {
            Option::set($this->MODULE_ID, 'enabled', 'Y');
        }
        if (Option::get($this->MODULE_ID, 'allow_all_iblocks', '') === '') {
            Option::set($this->MODULE_ID, 'allow_all_iblocks', 'N');
        }
        if (Option::get($this->MODULE_ID, 'allow_sections', '') === '') {
            Option::set($this->MODULE_ID, 'allow_sections', 'N');
        }
        if (Option::get($this->MODULE_ID, 'allow_hlblocks', '') === '') {
            Option::set($this->MODULE_ID, 'allow_hlblocks', 'N');
        }
        if (Option::get($this->MODULE_ID, 'max_upload_mb', '') === '') {
            Option::set($this->MODULE_ID, 'max_upload_mb', '25');
        }
    }
}
