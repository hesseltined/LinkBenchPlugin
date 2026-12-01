#!/bin/sh
# Publish the Link Bench zip and version file that WordPress sites check.
# Created: 2026-12-01
# Modified: 2026-12-01
# Author: Doug Hesseltine
# Version: 1.0.0

set -eu

root=$(CDPATH= cd -- "$(dirname "$0")/.." && pwd)
plugin="$root/link-bench"
version=$(awk -F': ' '/^ \* Version:/{print $2; exit}' "$plugin/link-bench.php")
stage=$(mktemp -d)
trap 'rm -rf "$stage"' EXIT

mkdir -p "$stage/link-bench"
rsync -a --exclude '.DS_Store' "$plugin/" "$stage/link-bench/"
(
	cd "$stage"
	zip -qr link-bench.zip link-bench
)

python3 - "$version" "$stage/link-bench.json" <<'PY'
import json, sys
version, path = sys.argv[1], sys.argv[2]
payload = {
    "name": "Link Bench",
    "slug": "link-bench",
    "version": version,
    "homepage": "https://github.com/hesseltined/LinkBenchPlugin",
    "download_url": "https://www.technologist.services/link-bench-update/link-bench.zip",
    "tested": "7.1",
    "requires": "6.0",
    "requires_php": "7.4",
    "description": "Checks links in published posts, pages, and menus on this server.",
}
with open(path, "w", encoding="utf-8") as handle:
    json.dump(payload, handle, indent=2)
    handle.write("\n")
PY

ssh technologist 'mkdir -p /var/www/html/link-bench-update'
scp "$stage/link-bench.zip" "$stage/link-bench.json" technologist:/var/www/html/link-bench-update/
ssh technologist 'chown -R www-data:www-data /var/www/html/link-bench-update && chmod 644 /var/www/html/link-bench-update/link-bench.zip /var/www/html/link-bench-update/link-bench.json'
echo "Published Link Bench $version"
