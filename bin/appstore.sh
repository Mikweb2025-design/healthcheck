#!/usr/bin/env bash
# Publishes the current Health Check release on the Nextcloud App Store API.
# The token comes from https://apps.nextcloud.com/account/token and is passed in APPSTORE_TOKEN.
# Usage:
#   APPSTORE_TOKEN=... bin/appstore.sh            # registers (if needed) + publishes the latest GitHub release
#   APPSTORE_TOKEN=... bin/appstore.sh verify     # only check that it arrived
set -euo pipefail
cd "$(dirname "$0")/.."
APP=healthcheck
REPO="Mikweb2025-design/healthcheck"
API="https://apps.nextcloud.com/api/v1"
CERT="$HOME/.nextcloud/certificates/$APP.crt"
KEY="$HOME/.nextcloud/certificates/$APP.key"
VERSION="$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' appinfo/info.xml | head -n1)"
DOWNLOAD="https://github.com/$REPO/releases/download/v$VERSION/$APP-$VERSION.tar.gz"

verify() {
	# the full list (apps.json) is served from a CDN and lags behind: per-version endpoints are used here
	# (the store rate-limits per IP and answers 429 when pressed; sometimes one address family is grounded)
	local code
	code="$(curl -sS -o "/tmp/nc-apps-35.json" -w "%{http_code}" "$API/platform/35.0.0/apps.json?x=$(date +%s%N)")"
	if [ "$code" = 429 ]; then
		code="$(curl -4 -sS -o "/tmp/nc-apps-35.json" -w "%{http_code}" "$API/platform/35.0.0/apps.json?x=$(date +%s%N)")"
	fi
	case "$code" in
	200) : ;;
	429) echo "store in rate limit (429): try again in a few minutes"; return 2 ;;
	*) echo "unexpected answer from the store: HTTP $code"; return 2 ;;
	esac
	python3 - "$VERSION" <<'PY'
import json, sys
want = sys.argv[1]
apps = {a["id"]: a for a in json.load(open("/tmp/nc-apps-35.json"))}
a = apps.get("healthcheck")
if not a:
	print("NOT present in the App Store")
	sys.exit(1)
rel = [r["version"] for r in a["releases"]]
print("present:", a["translations"]["en"]["name"], "| releases:", ", ".join(rel))
print("page: https://apps.nextcloud.com/apps/healthcheck")
print("OK" if want in rel else "version %s not published yet" % want)
PY
}

if [ "${1:-}" = "verify" ]; then verify; exit $?; fi

: "${APPSTORE_TOKEN:?APPSTORE_TOKEN is missing (https://apps.nextcloud.com/account/token)}"
[ -f "$CERT" ] && [ -f "$KEY" ] || { echo "certificate or key missing in ~/.nextcloud/certificates" >&2; exit 1; }

TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
curl -fsSL -o "$TMP/app.tar.gz" "$DOWNLOAD"
openssl dgst -sha512 -sign "$KEY" "$TMP/app.tar.gz" | openssl base64 > "$TMP/release.sig"
echo -n "$APP" | openssl dgst -sha512 -sign "$KEY" | openssl base64 > "$TMP/register.sig"

python3 - "$CERT" "$TMP/register.sig" "$TMP/release.sig" "$DOWNLOAD" > "$TMP/register.json" <<'PY'
import json, sys
cert = open(sys.argv[1]).read()
reg = open(sys.argv[2]).read().strip()
print(json.dumps({"certificate": cert, "signature": reg, "is_enterprise_only": False}))
PY
python3 - "$TMP/release.sig" "$DOWNLOAD" > "$TMP/release.json" <<'PY'
import json, sys
print(json.dumps({"download": sys.argv[2], "signature": open(sys.argv[1]).read().strip(), "nightly": False}))
PY

echo "== registering the app (201 = new, 204 = already registered)"
curl -sS -o "$TMP/reg.out" -w "%{http_code}\n" -X POST "$API/apps" \
	-H "Authorization: Token $APPSTORE_TOKEN" -H "Content-Type: application/json" --data @"$TMP/register.json"
cat "$TMP/reg.out"; echo

echo "== publishing release $VERSION"
curl -sS -o "$TMP/rel.out" -w "%{http_code}\n" -X POST "$API/apps/releases" \
	-H "Authorization: Token $APPSTORE_TOKEN" -H "Content-Type: application/json" --data @"$TMP/release.json"
cat "$TMP/rel.out"; echo

echo "== verifying (the store downloads the archive, this can take a few seconds)"
for i in 1 2 3 4 5 6; do
	sleep 15
	rc=0; verify || rc=$?
	[ "$rc" = 0 ] && exit 0
	[ "$rc" = 2 ] && exit 2
done
exit 1
