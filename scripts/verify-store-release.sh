#!/usr/bin/env bash
# Validate public release assets before making the store token available.
# Only the JSON request body goes to stdout.
set -euo pipefail

tag=${1:?Expected a stable vX.Y.Z release tag}
repo=SchVinzenz/Github-Projects-for-Deck
app=deckgithubsync

fail() { echo "$*" >&2; exit 1; }
[[ "$tag" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]] || fail 'Expected a stable vX.Y.Z release tag'
version=${tag#v}
base="https://github.com/$repo/releases/download/$tag/$app-$version"
gh api "repos/$repo/releases/tags/$tag" |
  jq -e --arg tag "$tag" '.tag_name == $tag and .draft == false and .prerelease == false' >/dev/null ||
  fail 'Expected a published stable GitHub release'

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
cd "$work"
fetch() {
  curl --proto '=https' --fail --silent --show-error --location --retry 3 --max-time 90 --max-filesize "$3" --output "$2" "$1"
}

fetch "$base.tar.gz" app.tar.gz 20971520
fetch "$base.signature.txt" signature.txt 8192
fetch "https://raw.githubusercontent.com/nextcloud/app-certificate-requests/master/$app/$app.crt" app.crt 16384
openssl x509 -in app.crt -checkend 0 -noout >&2
openssl x509 -in app.crt -pubkey -noout > public.pem
base64 --decode signature.txt > signature.bin
openssl dgst -sha512 -verify public.pem -signature signature.bin app.tar.gz >&2

python3 - "$app" "$version" <<'PY'
import sys
import tarfile
import xml.etree.ElementTree as ET

app, version = sys.argv[1:]
with tarfile.open("app.tar.gz", "r:gz") as archive:
    member = archive.getmember(f"{app}/appinfo/info.xml")
    if not member.isfile() or member.size >= 512 * 1024:
        sys.exit("Invalid info.xml")
    info = ET.parse(archive.extractfile(member))
    if info.findtext("id") != app or info.findtext("version") != version:
        sys.exit("Archive metadata does not match app ID and tag")
PY

jq -n --arg url "$base.tar.gz" --arg sig "$(base64 -w0 signature.bin)" \
  '{download: $url, signature: $sig, nightly: false}'
