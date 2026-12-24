<div align="center">

# Пресетер — коннектор для 1С-Битрикс (БУС)

**Бесплатный open-source D7-модуль для двусторонней пакетной обработки фото каталога, SKU, `MORE_PHOTO`, разделов и Highload-блоков**

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](./LICENSE)
[![PHP](https://img.shields.io/badge/PHP-7.4%20%E2%80%94%208.4-777BB4.svg)]()
[![1C-Bitrix](https://img.shields.io/badge/1%D0%A1--%D0%91%D0%B8%D1%82%D1%80%D0%B8%D0%BA%D1%81-D7%20%7C%20UTF--8%20%26%20cp1251-E31E24.svg)]()
[![Download ZIP](https://img.shields.io/badge/%D0%A1%D0%BA%D0%B0%D1%87%D0%B0%D1%82%D1%8C-.zip%20v1.0.0-5B4BFF.svg)](https://preseter.ru/downloads/preseter-bitrix-connector.zip)

[Сайт Пресетер](https://preseter.ru) · [Страница интеграции](https://preseter.ru/integrations/bitrix) · [Скачать готовый .zip](https://preseter.ru/downloads/preseter-bitrix-connector.zip) · [Подключить в кабинете](https://preseter.ru/app/account/integrations?connect=bitrix)

</div>

---

## Зачем нужен этот модуль

Интернет-магазины на **1С-Битрикс** часто сталкиваются с разношерстными фото от поставщиков: разный фон, разные пропорции, тяжёлые PNG/JPEG по 5–8 МБ, низкое разрешение.

**`preseter.connector`** соединяет ваш сайт на 1С-Битрикс со студией **[Пресетер (preseter.ru)](https://preseter.ru)**:
- Все нейросети (удаление фона, ИИ-увеличение ×2/×4) и 2D-операции (выравнивание, обрезка, водяные знаки, конвертация в WebP/JPEG/PNG) работают **локально в вашем браузере на WebGPU/WASM** — без платных серверных токенов и без нагрузки на ваш хостинг.
- Модуль написан на чистом **Bitrix D7 API**, открыт под лицензией **MIT** (без обфускации и скрытых запросов) и работает с любыми шаблонами — **Аспро, Сотбит, Электросила, кастомными решениями**.

---

## Что поддерживается

| Сущность 1С-Битрикс | Поля и свойства | Поддержка |
|---|---|---|
| **Инфоблоки (версии 1.0 и 2.0)** | `DETAIL_PICTURE`, `PREVIEW_PICTURE`, любые `PROPERTY_TYPE = 'F'` (вкл. свойства без `CODE`) | Чтение, поиск, замена, добавление |
| **Торговые предложения (SKU)** | `MORE_PHOTO`, `DETAIL_PICTURE`, поиск по `ARTNUMBER` / `CML2_ARTICLE` / `XML_ID` | Авторазведка, только SKU с фото |
| **Множественные галереи** | `MORE_PHOTO`, `GALLERY` и любые кастомные множественные `PROPERTY_TYPE = 'F'` | Замена 1 фото **с сохранением порядка и `DESCRIPTION`** + добавление |
| **Разделы каталога** | `PICTURE`, `DETAIL_PICTURE`, одиночные и множественные **`UF_*`** типа «Файл» | Чтение, замена, добавление |
| **Highload-блоки** | Одиночные и множественные **`UF_*`** типа «Файл» (справочники цветов, брендов) | Авторазведка, чтение, обновление |
| **Кодировки, СУБД и форматы** | `UTF-8` и `windows-1251`, MySQL и PostgreSQL (`main >= 23.900.900`), PHP `7.4–8.4`, `WebP` / `JPEG` / `PNG` / `GIF` | Полная поддержка |

> Файловые свойства с документами (PDF, DOCX и др.) автоматически игнорируются и не попадают в список изображений. Неактивные элементы (`ACTIVE = N` / черновики) поддерживаются.

---

## Быстрая установка

### Способ 1 — Готовый архив `.zip` (подходит даже при истёкших обновлениях Битрикса)
1. Скачайте актуальный архив: **[preseter-bitrix-connector.zip](https://preseter.ru/downloads/preseter-bitrix-connector.zip)** (или из раздела [Releases](https://github.com/preseter-ru/bitrix-connector/releases)).
2. Скопируйте папку `preseter.connector` в `/bitrix/modules/preseter.connector/` (или `/local/modules/preseter.connector/`).
3. В админке 1С-Битрикс перейдите в **Маркетплейс → Установленные решения** и нажмите **Установить** напротив модуля *«Пресетер — коннектор пакетной обработки фото»*.
4. Откройте **Настройки → Настройки продукта → Настройки модулей → Пресетер**:
   - на вкладке **«Источники данных»** вручную отметьте галочками нужные инфоблоки (и при необходимости разделы / Highload-блоки) и нажмите **«Сохранить»** — по умолчанию в целях безопасности доступ ко всем источникам закрыт;
   - на вкладке **«Подключение и доступ»** скопируйте **URL сайта** и **API-ключ**.
5. Вставьте их в [личном кабинете Пресетер](https://preseter.ru/app/account/integrations?connect=bitrix).

### Способ 2 — Из Маркетплейса 1С-Битрикс
Публикация бесплатного решения в `marketplace.1c-bitrix.ru` готовится — после модерации модуль можно будет ставить в 1 клик прямо из админки Битрикса.

---

## Расширение для самописных модулей (D7-события)

После каждой успешной загрузки изображения модуль отправляет стандартное D7-событие **`OnAfterImageUpload`**. Вы можете подписаться на него в `init.php` или своём модуле (например, для сброса кастомного кэша, CDN или обновления самописных таблиц):

```php
use Bitrix\Main\Event;
use Bitrix\Main\EventManager;

EventManager::getInstance()->addEventHandler(
    'preseter.connector',
    'OnAfterImageUpload',
    static function (Event $event): void {
        $params = $event->getParameters();
        // $params['sourceType']      — bx_iblock_elements | bx_iblock_sections | bx_hlblock
        // $params['restBase']        — iblock:2 | section:2 | hlblock:2
        // $params['entityId']        — ID элемента / раздела / записи HL
        // $params['slotKind']        — bx_detail | bx_preview | bx_prop_file | bx_prop_gallery | bx_section_uf | bx_hl_file
        // $params['uploadedMediaId'] — новый ID файла в b_file
    }
);
```

---

## Безопасность и архитектура

- **Изолированный API-ключ:** генерируется криптостойким `random_bytes(24)` при установке, проверяется timing-safe функцией `hash_equals()`, отзывается/перегенерируется в 1 клик в админке.
- **Совместимость с shared-хостингами:** авторизация работает по двум заголовкам (`X-Preseter-Key` и `Authorization: Bearer`), поэтому не ломается на Apache/FastCGI/LSAPI, где `Authorization` часто вырезается.
- **Белый список источников:** в настройках модуля администратор сам выбирает, какие инфоблоки, разделы и Highload-блоки открыты для API.
- **Проверка файлов по magic bytes:** на вход принимаются только валидные растровые изображения (`JPEG`, `PNG`, `WebP`, `GIF`); PHP/SVG/HTML-файлы отклоняются с кодом `400 UNSUPPORTED_IMAGE_FORMAT`.
- **Предварительная проверка (Dry-Run):** перед записью Пресетер умеет проверять доступность цели без изменения данных.
- **Сброс кэша:** после обновления автоматически очищаются `CIBlock::clearIblockTagCache()` и тегированный кэш `iblock_id_{ID}`.

---

## Эндпоинт API

Точка входа `/bitrix/services/preseter.connector/api.php` (не зависит от ЧПУ и `urlrewrite.php`):
- `GET ?action=capabilities` — авторазведка инфоблоков, SKU, файловых свойств, разделов и Highload-блоков.
- `GET ?action=items&sourceType=...&restBase=...&page=1&perPage=12&search=...` — пагинированный список сущностей с фото.
- `POST ?action=upload` (`multipart/form-data`) — `dryRun=1` проверка или безопасная загрузка/замена изображения.

---

## Лицензия

[MIT](./LICENSE) © [Пресетер (preseter.ru)](https://preseter.ru)
