#!/usr/bin/env bash
#
# Build a release archive from a Git ref (default: HEAD) and validate it.
#
# The archive must contain exactly one top-level directory named deckgithubsync,
# include the runtime files, and exclude development-only directories. It is
# written to dist/deckgithubsync-<VERSION>.tar.gz. This script does not sign or
# upload anything.

set -euo pipefail

APP_ID="deckgithubsync"
REF="${1:-HEAD}"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

die() {
	echo "Error: $*" >&2
	exit 1
}

info() {
	echo "==> $*"
}

usage() {
	cat <<EOF
Usage: ${0##*/} [<git-ref>]

Builds the release archive for <git-ref> (default: HEAD) and validates its
layout, required files, version, and forbidden paths.
EOF
}

if [ "${1:-}" = "-h" ] || [ "${1:-}" = "--help" ]; then
	usage
	exit 0
fi
if [ "$#" -gt 1 ]; then
	usage >&2
	die "Too many arguments."
fi

cd "$ROOT"
for cmd in git gzip tar; do
	command -v "$cmd" >/dev/null 2>&1 || die "Required command not found: $cmd"
done
git rev-parse --verify --quiet "${REF}^{commit}" >/dev/null 2>&1 || die "Unknown Git ref: $REF"

info "Checking app metadata at $REF"
INFO_XML="$(git show "${REF}:appinfo/info.xml" 2>/dev/null)" || die "Missing appinfo/info.xml at $REF."
VERSION="$(printf '%s\n' "$INFO_XML" | sed -n 's:.*<version>\([^<]*\)</version>.*:\1:p' | head -n 1)"
[ -n "$VERSION" ] || die "No <version> found in appinfo/info.xml."
VERSION_COUNT="$(printf '%s\n' "$INFO_XML" | grep -o '<version>' | wc -l | tr -d ' ')"
[ "$VERSION_COUNT" -eq 1 ] || die "Expected exactly one <version> element in appinfo/info.xml."
[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+([.-][0-9A-Za-z.-]+)?$ ]] || die "Invalid version '$VERSION' in appinfo/info.xml."
XML_ID="$(printf '%s\n' "$INFO_XML" | sed -n 's:.*<id>\([^<]*\)</id>.*:\1:p' | head -n 1)"
[ "$XML_ID" = "$APP_ID" ] || die "appinfo/info.xml app ID is '$XML_ID', expected '$APP_ID'."

info "Building archive for $APP_ID $VERSION from $REF"
mkdir -p dist
ARCHIVE="dist/${APP_ID}-${VERSION}.tar.gz"
rm -f "$ARCHIVE"
git archive --format=tar --prefix="${APP_ID}/" "$REF" | gzip -9 > "$ARCHIVE"

listing="$(tar -tzf "$ARCHIVE")"
[ "$(printf '%s\n' "$listing" | cut -d/ -f1 | sort -u)" = "$APP_ID" ] || die "Archive must contain only the top-level directory '$APP_ID/'."
if grep -Eq '(^/|(^|/)\.\.(/|$))' <<< "$listing"; then
	die "Archive contains absolute or parent paths."
fi
if grep -Eq '(^|/)(\.git|node_modules|dist|vendor)(/|$)' <<< "$listing"; then
	die "Archive contains forbidden files (.git, node_modules, dist or vendor)."
fi
for required in \
	"${APP_ID}/appinfo/info.xml" \
	"${APP_ID}/appinfo/routes.php" \
	"${APP_ID}/lib/AppInfo/Application.php" \
	"${APP_ID}/LICENSE"; do
	grep -qx "$required" <<< "$listing" || die "Archive is missing $required."
done
grep -q "^${APP_ID}/css/." <<< "$listing" || die "Archive is missing css files."
grep -q "^${APP_ID}/js/." <<< "$listing" || die "Archive is missing js files."
grep -q "^${APP_ID}/templates/." <<< "$listing" || die "Archive is missing templates."
archive_info_xml="$(tar -xOf "$ARCHIVE" "${APP_ID}/appinfo/info.xml")"
grep -q "<version>${VERSION}</version>" <<< "$archive_info_xml" || die "Archive info.xml does not contain version $VERSION."

info "Archive OK: $ARCHIVE"
