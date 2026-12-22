#!/usr/bin/env node
/**
 * Renames the Bitrix module ID from `preseter.connector` to `<partner>.<module>`
 * before uploading to marketplace.1c-bitrix.ru.
 *
 * Usage:
 *   node scripts/rename-module.mjs mypartner.preseter
 */
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const rootDir = path.resolve(__dirname, "..");

const newId = (process.argv[2] ?? "").trim().toLowerCase();
if (!/^[a-z][a-z0-9]{1,20}\.[a-z][a-z0-9_]{1,30}$/.test(newId)) {
  console.error("Usage: node scripts/rename-module.mjs <partner>.<name>");
  console.error("Example: node scripts/rename-module.mjs preseter.photos");
  process.exit(1);
}

const oldId = "preseter.connector";
const oldClass = "preseter_connector";
const newClass = newId.replace(/\./g, "_");

const srcDir = path.join(rootDir, oldId);
const dstDir = path.join(rootDir, newId);

if (!fs.existsSync(srcDir)) {
  console.error(`Source module directory not found: ${srcDir}`);
  process.exit(1);
}
if (fs.existsSync(dstDir)) {
  console.error(`Target directory already exists: ${dstDir}`);
  process.exit(1);
}

function copyAndRewrite(from, to) {
  fs.mkdirSync(to, { recursive: true });
  for (const entry of fs.readdirSync(from, { withFileTypes: true })) {
    const srcPath = path.join(from, entry.name);
    const dstPath = path.join(to, entry.name);
    if (entry.isDirectory()) {
      copyAndRewrite(srcPath, dstPath);
    } else if (entry.isFile()) {
      const ext = path.extname(entry.name).toLowerCase();
      if (ext === ".php" || ext === ".md") {
        let content = fs.readFileSync(srcPath, "utf8");
        content = content.replaceAll(oldId, newId);
        content = content.replaceAll(oldClass, newClass);
        fs.writeFileSync(dstPath, content, "utf8");
      } else {
        fs.copyFileSync(srcPath, dstPath);
      }
    }
  }
}

copyAndRewrite(srcDir, dstDir);
console.log(`Created renamed Bitrix module at: ${dstDir}`);
console.log(`Module ID: ${newId} (installer class: ${newClass})`);
console.log(`Service endpoint: /bitrix/services/${newId}/api.php`);
