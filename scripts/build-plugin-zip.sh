#!/bin/sh
# Build the DxQSO Sync plugin zip for Cloudlog's Plugin Manager (Admin -> Plugins -> Upload).
#
#   scripts/build-plugin-zip.sh 1.1.0                                  # no vendor token
#   VENDOR_TOKEN_FROM=path/to/config.php scripts/build-plugin-zip.sh 1.1.0  # release zip
#
# With VENDOR_TOKEN_FROM, the DxQSO vendor token in that Cloudlog config.php
# ($config['dxqso_vendor_token']) is built into the zip's copy of Dxqso_sync_model.php
# (BUILT_IN_VENDOR_TOKEN). The repository copy always stays empty. Output: dist/dxqso-sync-<version>.zip
set -eu
VERSION="${1:?usage: $0 <version>}"
REPO="$(cd "$(dirname "$0")/.." && pwd)"
BUILD="$(mktemp -d)"
trap 'rm -rf "$BUILD"' EXIT INT TERM
git -C "$REPO" archive HEAD dxqso-sync | tar -x -C "$BUILD"
python3 - "$BUILD/dxqso-sync/manifest.json" "$VERSION" <<'PY'
import json, sys
p, v = sys.argv[1], sys.argv[2]
m = json.load(open(p)); m["version"] = v
open(p, "w").write(json.dumps(m, indent=2) + "\n")
PY
if [ -n "${VENDOR_TOKEN_FROM:-}" ]; then
	python3 - "$VENDOR_TOKEN_FROM" "$BUILD/dxqso-sync/Dxqso_sync_model.php" <<'PY'
import re, sys
src, dst = sys.argv[1], sys.argv[2]
m = re.search(r"\$config\['dxqso_vendor_token'\]\s*=\s*'([^']+)'", open(src).read())
if not m:
    sys.exit("No dxqso_vendor_token in " + src)
s = open(dst).read()
blank = "const BUILT_IN_VENDOR_TOKEN = '';"
if s.count(blank) != 1:
    sys.exit("expected exactly one empty BUILT_IN_VENDOR_TOKEN line")
open(dst, "w").write(s.replace(blank, "const BUILT_IN_VENDOR_TOKEN = '" + m.group(1) + "';"))
print("Vendor token baked into the zip's copy.")
PY
fi
mkdir -p "$REPO/dist"
OUT="$REPO/dist/dxqso-sync-$VERSION.zip"
rm -f "$OUT"
(cd "$BUILD" && zip -qr "$OUT" dxqso-sync)
echo "Built $OUT"
