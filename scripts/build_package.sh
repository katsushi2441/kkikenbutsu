#!/usr/bin/env bash
# 配布用の zip を作る（設定の見本・説明書つき。合言葉・データ・デモの設定と見本は入れない）
set -euo pipefail
cd "$(dirname "$0")/.."
out=outputs/kurage-kikenbutsu.zip; tmp=$(mktemp -d); d="$tmp/kurage-kikenbutsu"
mkdir -p "$d/docs"
cp public/kkikenbutsu.php public/kkikenbutsu_table.php public/kkikenbutsu_mcp.php public/kkikenbutsu_config.php.example public/kkikenbutsu-mascot.png public/.htaccess README.md LICENSE "$d/"
cp data/NOTICE.md "$d/NOTICE.md"
cp docs/01_setup.md docs/02_ai_mcp.md docs/03_houki.md "$d/docs/"
for f in kkikenbutsu.php kkikenbutsu_table.php kkikenbutsu_mcp.php; do php -l "$d/$f" >/dev/null; done
[ ! -e "$d/kkikenbutsu_config.php" ] && [ ! -e "$d/kkikenbutsu_data" ] && [ ! -e "$d/demo_seed" ] || { echo "設定かデータが混ざった。止める" >&2; exit 1; }
rm -f "$out"; (cd "$tmp" && zip -qr - kurage-kikenbutsu) > "$out"; rm -rf "$tmp"
unzip -l "$out" | tail -3
