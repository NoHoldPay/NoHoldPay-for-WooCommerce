#!/usr/bin/env bash
#
# Package the plugin into noholdpay-non-custodial-crypto-payments.zip for upload
# via WordPress admin: Plugins > Add New > Upload Plugin. The archive contains a
# single top-level noholdpay-non-custodial-crypto-payments/ folder (no restricted
# "woocommerce" trademark term), as WordPress.org expects.
#
# Lives under wp-assets/ so it is never shipped inside the plugin zip.
# WordPress.org directory banners/icons also live under wp-assets/ (svn assets/),
# not in the plugin zip.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
SLUG="noholdpay-non-custodial-crypto-payments"
STAGE="${TMPDIR:-/tmp}/${SLUG}-build-$$"
OUT="${ROOT}/${SLUG}.zip"

rm -f "$OUT"
rm -rf "$STAGE"
mkdir -p "$STAGE/$SLUG"

# Copy only runtime plugin files. Keep excludes defensive so future cruft
# (dev tooling, docs, VCS, OS junk) never lands in the WordPress.org zip.
# Intentionally kept: readme.txt (WordPress.org required) and
# assets/icons/NOTICE.txt (GPL-3 attribution for Cryptofonts/cryptoicons).
rsync -a \
	--exclude '.git/' \
	--exclude '.github/' \
	--exclude '.gitignore' \
	--exclude '.gitattributes' \
	--exclude '.cursor/' \
	--exclude '.idea/' \
	--exclude '.vscode/' \
	--exclude '.DS_Store' \
	--exclude '__MACOSX/' \
	--exclude 'node_modules/' \
	--exclude 'vendor/' \
	--exclude 'tests/' \
	--exclude 'test/' \
	--exclude 'phpunit.xml' \
	--exclude 'phpunit.xml.dist' \
	--exclude 'composer.json' \
	--exclude 'composer.lock' \
	--exclude 'package.json' \
	--exclude 'package-lock.json' \
	--exclude 'yarn.lock' \
	--exclude 'pnpm-lock.yaml' \
	--exclude '*.zip' \
	--exclude '*.map' \
	--exclude 'wp-assets/' \
	--exclude '*.sh' \
	--exclude '*.bash' \
	--exclude 'Makefile' \
	--exclude 'makefile' \
	--exclude 'Rakefile' \
	--exclude 'Gemfile' \
	--exclude 'Gemfile.lock' \
	--exclude '*.md' \
	--exclude '*.screenshot*' \
	--exclude 'plugin-check*' \
	"$ROOT/" "$STAGE/$SLUG/"

# Drop empty directories (e.g. unused languages/ stub) so the zip stays lean.
# Non-empty languages/ with .pot/.po/.mo is kept when present.
find "$STAGE/$SLUG" -type d -empty -delete 2>/dev/null || true

(
	cd "$STAGE"
	zip -r "$OUT" "$SLUG" -x '*.DS_Store' '*/__MACOSX/*' >/dev/null
)

rm -rf "$STAGE"

echo "Built $OUT ($(du -h "$OUT" | awk '{print $1}'))"
echo "---"
unzip -l "$OUT"
