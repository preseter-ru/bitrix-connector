#!/usr/bin/env node
/**
 * Single-source-of-truth release builder for the 1C-Bitrix connector module.
 *
 * Reads the module source from `integrations/bitrix-connector/<moduleId>` and produces:
 *   1. `apps/site/public/downloads/preseter-bitrix-connector.zip`
 *      (contains `<moduleId>/...` + `INSTALL.txt` — served directly on https://preseter.ru)
 *   2. `integrations/bitrix-connector/dist/<moduleId>-<version>-marketplace.zip`
 *      (contains `.last_version/...` — ready to upload to marketplace.1c-bitrix.ru)
 *
 * Usage:
 *   node integrations/bitrix-connector/scripts/release-bitrix.mjs [moduleId]
 */
import crypto from "node:crypto";
import fs from "node:fs";
import path from "node:path";
import zlib from "node:zlib";
import { fileURLToPath } from "node:url";

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const connectorRoot = path.resolve(__dirname, "..");
const repoRoot = path.resolve(connectorRoot, "..", "..");
const moduleId = (process.argv[2] ?? "preseter.connector").trim();
const moduleSrcDir = path.join(connectorRoot, moduleId);

if (!fs.existsSync(moduleSrcDir)) {
  console.error(`Module source directory not found: ${moduleSrcDir}`);
  process.exit(1);
}

// 1. Read version from install/version.php (single source of truth)
const versionPhpPath = path.join(moduleSrcDir, "install", "version.php");
const versionPhp = fs.readFileSync(versionPhpPath, "utf8");
const versionMatch = versionPhp.match(/'VERSION'\s*=>\s*'([^']+)'/);
const version = versionMatch ? versionMatch[1] : "1.0.0";

// 2. Validate required Marketplace files
const requiredFiles = [
  "install/version.php",
  "install/index.php",
  "install/services/api.php",
  "include.php",
  "options.php",
  "lang/ru/install/index.php",
  "lang/ru/options.php",
];
const missing = requiredFiles.filter(
  (rel) => !fs.existsSync(path.join(moduleSrcDir, rel))
);
if (missing.length > 0) {
  console.error("Missing required Bitrix module files:", missing);
  process.exit(1);
}

// 3. Minimal zero-dependency ZIP builder (UTF-8 filenames, Deflate compression)
const CRC_TABLE = new Uint32Array(256);
for (let i = 0; i < 256; i++) {
  let c = i;
  for (let k = 0; k < 8; k++) {
    c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
  }
  CRC_TABLE[i] = c >>> 0;
}
function crc32(buf) {
  let c = 0xffffffff;
  for (let i = 0; i < buf.length; i++) {
    c = CRC_TABLE[(c ^ buf[i]) & 0xff] ^ (c >>> 8);
  }
  return (c ^ 0xffffffff) >>> 0;
}

function createZipBuffer(entries) {
  const localParts = [];
  const centralParts = [];
  let offset = 0;

  for (const { zipPath, data } of entries) {
    const nameBuf = Buffer.from(zipPath.replace(/\\/g, "/"), "utf8");
    const crc = crc32(data);
    const compressed = zlib.deflateRawSync(data, { level: 9 });

    // Local file header
    const local = Buffer.alloc(30);
    local.writeUInt32LE(0x04034b50, 0);
    local.writeUInt16LE(20, 4); // version needed
    local.writeUInt16LE(0x0800, 6); // UTF-8 flag
    local.writeUInt16LE(8, 8); // deflate
    local.writeUInt16LE(0, 10);
    local.writeUInt16LE(0, 12);
    local.writeUInt32LE(crc, 14);
    local.writeUInt32LE(compressed.length, 18);
    local.writeUInt32LE(data.length, 22);
    local.writeUInt16LE(nameBuf.length, 26);
    local.writeUInt16LE(0, 28);

    localParts.push(local, nameBuf, compressed);

    // Central directory header
    const central = Buffer.alloc(46);
    central.writeUInt32LE(0x02014b50, 0);
    central.writeUInt16LE(20, 4);
    central.writeUInt16LE(20, 6);
    central.writeUInt16LE(0x0800, 8);
    central.writeUInt16LE(8, 10);
    central.writeUInt16LE(0, 12);
    central.writeUInt16LE(0, 14);
    central.writeUInt32LE(crc, 16);
    central.writeUInt32LE(compressed.length, 20);
    central.writeUInt32LE(data.length, 24);
    central.writeUInt16LE(nameBuf.length, 28);
    central.writeUInt16LE(0, 30);
    central.writeUInt16LE(0, 32);
    central.writeUInt16LE(0, 34);
    central.writeUInt16LE(0, 36);
    central.writeUInt32LE(0, 38);
    central.writeUInt32LE(offset, 42);

    centralParts.push(central, nameBuf);
    offset += local.length + nameBuf.length + compressed.length;
  }

  const centralDir = Buffer.concat(centralParts);
  const eocd = Buffer.alloc(22);
  eocd.writeUInt32LE(0x06054b50, 0);
  eocd.writeUInt16LE(0, 4);
  eocd.writeUInt16LE(0, 6);
  eocd.writeUInt16LE(entries.length, 8);
  eocd.writeUInt16LE(entries.length, 10);
  eocd.writeUInt32LE(centralDir.length, 12);
  eocd.writeUInt32LE(offset, 16);
  eocd.writeUInt16LE(0, 20);

  return Buffer.concat([...localParts, centralDir, eocd]);
}

function collectFiles(dir, basePrefix, transformFile) {
  const out = [];
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    if (entry.name.startsWith(".")) continue;
    const fullPath = path.join(dir, entry.name);
    const relPath = basePrefix ? `${basePrefix}/${entry.name}` : entry.name;
    if (entry.isDirectory()) {
      out.push(...collectFiles(fullPath, relPath, transformFile));
    } else if (entry.isFile()) {
      let data = fs.readFileSync(fullPath);
      if (transformFile) {
        data = transformFile(relPath, data);
      }
      out.push({ zipPath: relPath, data });
    }
  }
  return out;
}

/**
 * Zero-dependency UTF-8 -> Windows-1251 encoder for 1C-Bitrix Marketplace (.last_version).
 * partners.1c-bitrix.ru requires PHP & lang files in CP1251 (Bitrix Update System
 * automatically converts CP1251 -> UTF-8 when installing on UTF-8 sites).
 */
const CP1251_EXTRA = new Map([
  [0x0401, 0xa8], // Ё
  [0x0451, 0xb8], // ё
  [0x00ab, 0xab], // «
  [0x00bb, 0xbb], // »
  [0x2013, 0x96], // –
  [0x2014, 0x97], // —
  [0x2116, 0xb9], // №
  [0x00a0, 0xa0], // NBSP
  [0x00b7, 0xb7], // ·
  [0x00a9, 0xa9], // ©
  [0x2026, 0x85], // …
]);

function utf8ToWindows1251(text) {
  const normalized = text
    .replaceAll("→", "->")
    .replaceAll("×", "x")
    .replaceAll("≥", ">=")
    .replaceAll("≤", "<=");
  const bytes = [];
  for (const ch of normalized) {
    const cp = ch.codePointAt(0);
    if (cp <= 0x7f) {
      bytes.push(cp);
    } else if (cp >= 0x0410 && cp <= 0x044f) {
      bytes.push(cp - 0x0350);
    } else if (CP1251_EXTRA.has(cp)) {
      bytes.push(CP1251_EXTRA.get(cp));
    } else {
      bytes.push(0x3f); // '?'
    }
  }
  return Buffer.from(bytes);
}

const installTxt = `Пресетер — модуль-коннектор для 1С-Битрикс (версия ${version})
================================================================

Быстрая установка (3 шага):

1. Скопируйте папку "${moduleId}" в каталог вашего сайта:
   /bitrix/modules/${moduleId}/
   (или /local/modules/${moduleId}/)

2. В админке 1С-Битрикс откройте:
   Маркетплейс -> Установленные решения
   Найдите «Пресетер — коннектор пакетной обработки фото» и нажмите «Установить».

3. Откройте настройки модуля:
   Настройки -> Настройки продукта -> Настройки модулей -> Пресетер
   - На вкладке «Источники данных» отметьте нужные инфоблоки, разделы и Highload-блоки и нажмите «Сохранить» (по умолчанию в целях безопасности все источники отключены).
   - На вкладке «Подключение и доступ» скопируйте URL сайта и API-ключ и вставьте их в личном кабинете Пресетер:
   https://preseter.ru/app/account/integrations?connect=bitrix

Документация и поддержка: https://preseter.ru/integrations/bitrix
`;

// Build Artifact 1: Direct user download ZIP (served on preseter.ru)
const directEntries = [
  ...collectFiles(moduleSrcDir, moduleId),
  { zipPath: "INSTALL.txt", data: Buffer.from(installTxt, "utf8") },
];
const directZip = createZipBuffer(directEntries);
const siteDownloadsDir = path.join(repoRoot, "apps", "site", "public", "downloads");
fs.mkdirSync(siteDownloadsDir, { recursive: true });
const siteZipPath = path.join(siteDownloadsDir, "preseter-bitrix-connector.zip");
fs.writeFileSync(siteZipPath, directZip);

// Build Artifact 2: Bitrix Marketplace .last_version ZIP & TAR.GZ (Windows-1251 for partners.1c-bitrix.ru)
// Enforce 1C-Bitrix rule: non-lang PHP files MUST be pure ASCII (Update System only converts lang/**/*.php!)
const nonAsciiViolations = [];
const marketEntries = collectFiles(moduleSrcDir, ".last_version", (relPath, data) => {
  const lower = relPath.toLowerCase();
  if (lower.endsWith(".php")) {
    const text = data.toString("utf8");
    const isLangFile = lower.includes("/lang/");
    if (!isLangFile && /[^\x00-\x7f]/.test(text)) {
      nonAsciiViolations.push(relPath);
    }
    return isLangFile ? utf8ToWindows1251(text) : data;
  }
  return data;
});
if (nonAsciiViolations.length > 0) {
  console.error("ERROR: Non-ASCII characters found in non-lang PHP files (Bitrix Update System only converts lang/):", nonAsciiViolations);
  process.exit(1);
}

function createTarBuffer(entries) {
  const blocks = [];
  for (const { zipPath, data } of entries) {
    const header = Buffer.alloc(512, 0);
    const nameBytes = Buffer.from(zipPath.replace(/\\/g, "/"), "utf8");
    if (nameBytes.length > 100) {
      throw new Error(`TAR path too long (>100 bytes): ${zipPath}`);
    }
    nameBytes.copy(header, 0);
    header.write("0000644\0", 100, "ascii");
    header.write("0000000\0", 108, "ascii");
    header.write("0000000\0", 116, "ascii");
    header.write(data.length.toString(8).padStart(11, "0") + "\0", 124, "ascii");
    const mtime = Math.floor(Date.now() / 1000).toString(8).padStart(11, "0") + "\0";
    header.write(mtime, 136, "ascii");
    header.write("        ", 148, "ascii");
    header.write("0", 156, "ascii");
    header.write("ustar\0", 257, "ascii");
    header.write("00", 263, "ascii");
    let chksum = 0;
    for (let i = 0; i < 512; i++) chksum += header[i];
    header.write(chksum.toString(8).padStart(6, "0") + "\0 ", 148, "ascii");
    blocks.push(header, data);
    const pad = (512 - (data.length % 512)) % 512;
    if (pad > 0) blocks.push(Buffer.alloc(pad, 0));
  }
  blocks.push(Buffer.alloc(1024, 0));
  return Buffer.concat(blocks);
}

const marketZip = createZipBuffer(marketEntries);
const marketTarGz = zlib.gzipSync(createTarBuffer(marketEntries), { level: 9 });

// Build Artifact 3: Bitrix Marketplace update package (<version>.zip with root folder <version>/ + description.ru in CP1251)
const updateDescription = `Версия ${version}: исправлена совместимость языковых файлов (все тексты lib/ вынесены в lang/ru/lib/) для корректной работы API на сайтах UTF-8 и windows-1251 после установки из Маркетплейс.`;
const updateEntries = [
  ...collectFiles(moduleSrcDir, version, (relPath, data) => {
    const lower = relPath.toLowerCase();
    if (lower.endsWith(".php") && lower.includes("/lang/")) {
      return utf8ToWindows1251(data.toString("utf8"));
    }
    return data;
  }),
  { zipPath: `${version}/description.ru`, data: utf8ToWindows1251(updateDescription) },
];
const updateZip = createZipBuffer(updateEntries);

const distDir = path.join(connectorRoot, "dist");
fs.mkdirSync(distDir, { recursive: true });
const marketZipPath = path.join(
  distDir,
  `${moduleId}-${version}-marketplace.zip`
);
const marketTarPath = path.join(distDir, ".last_version.tar.gz");
const updateZipPath = path.join(distDir, `${version}.zip`);
fs.writeFileSync(marketZipPath, marketZip);
fs.writeFileSync(marketTarPath, marketTarGz);
fs.writeFileSync(updateZipPath, updateZip);

const sha256 = (buf) => crypto.createHash("sha256").update(buf).digest("hex");

console.log(`Built 1C-Bitrix connector v${version} (${moduleId}) from single source of truth:\n`);
console.log(`  1) Site direct download ZIP (${directZip.length} bytes):`);
console.log(`     ${siteZipPath}`);
console.log(`     SHA-256: ${sha256(directZip)}\n`);
console.log(`  2) Bitrix Marketplace .last_version.tar.gz (${marketTarGz.length} bytes, CP1251 lang):`);
console.log(`     ${marketTarPath}`);
console.log(`     SHA-256: ${sha256(marketTarGz)}\n`);
console.log(`  3) Bitrix Marketplace update ZIP (${updateZip.length} bytes, root ${version}/ + description.ru):`);
console.log(`     ${updateZipPath}`);
console.log(`     SHA-256: ${sha256(updateZip)}\n`);
console.log("  3) Sync to public GitHub repo (once remote 'bitrix-public' is added):");
console.log("     git subtree push --prefix=integrations/bitrix-connector bitrix-public main");
