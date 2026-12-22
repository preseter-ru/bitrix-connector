#!/usr/bin/env node
/**
 * Prepares a clean `.last_version` build directory ready for packaging into
 * `.last_version.tar.gz` / `.last_version.zip` for marketplace.1c-bitrix.ru.
 *
 * Usage:
 *   node scripts/build-marketplace-zip.mjs [moduleId]
 */
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const rootDir = path.resolve(__dirname, "..");
const moduleId = (process.argv[2] ?? "preseter.connector").trim();
const srcDir = path.join(rootDir, moduleId);
const distRoot = path.join(rootDir, "dist", ".last_version");

if (!fs.existsSync(srcDir)) {
  console.error(`Module directory not found: ${srcDir}`);
  process.exit(1);
}

fs.rmSync(path.join(rootDir, "dist"), { recursive: true, force: true });
fs.mkdirSync(distRoot, { recursive: true });

function copyDir(from, to) {
  fs.mkdirSync(to, { recursive: true });
  for (const entry of fs.readdirSync(from, { withFileTypes: true })) {
    if (entry.name.startsWith(".")) continue;
    const srcPath = path.join(from, entry.name);
    const dstPath = path.join(to, entry.name);
    if (entry.isDirectory()) {
      copyDir(srcPath, dstPath);
    } else if (entry.isFile()) {
      fs.copyFileSync(srcPath, dstPath);
    }
  }
}

copyDir(srcDir, distRoot);

// Validate required Marketplace files
const requiredFiles = [
  "install/version.php",
  "install/index.php",
  "include.php",
  "options.php",
  "lang/ru/install/index.php",
  "lang/ru/options.php",
];
const missing = requiredFiles.filter((f) => !fs.existsSync(path.join(distRoot, f)));
if (missing.length > 0) {
  console.error("Missing required Marketplace files:", missing);
  process.exit(1);
}

console.log(`Marketplace .last_version package prepared at:\n  ${distRoot}`);
console.log("Next step: compress dist/.last_version into .last_version.zip (or tar.gz) and upload to partners.1c-bitrix.ru.");
