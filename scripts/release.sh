#!/usr/bin/env bash
#
# Prepare a local deckgithubsync release.
#
# Before running this script:
#   1. Bump the version in appinfo/info.xml, package.json and package-lock.json.
#   2. Add the new version section at the top of CHANGELOG.md.
#   3. Commit or stash unrelated changes.
#
# The script checks version and changelog, runs the frontend build, commits the
# release, creates the annotated tag v<VERSION>, builds the archive from the
# tag, signs it, and verifies the signature.
#
# It does not push anything. Override the default certificate paths with
# RELEASE_KEY and RELEASE_CERT if needed.

set -euo pipefail

APP_ID="deckgithubsync"
BRANCH="main"
KEY="${RELEASE_KEY:-$HOME/.nextcloud/certificates/${APP_ID}.key}"
CERT="${RELEASE_CERT:-$HOME/.nextcloud/certificates/${APP_ID}.crt}"
CERT_URL="https://raw.githubusercontent.com/nextcloud/app-certificate-requests/master/${APP_ID}/${APP_ID}.crt"

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

TMP_DIR=""
VERSION=""
COMMIT_CREATED=0
TAG_CREATED=0

cleanup() {
	local status=$?
	if [ "$status" -ne 0 ]; then
		if [ "$TAG_CREATED" -eq 1 ] && [ -n "$VERSION" ]; then
			git tag -d "v$VERSION" >/dev/null 2>&1 || true
			echo "Removed local tag v$VERSION after failure." >&2
		fi
		if [ "$COMMIT_CREATED" -eq 1 ]; then
			git reset --mixed -q HEAD~1 >/dev/null 2>&1 || true
			echo "Rolled back local release commit after failure." >&2
		fi
	fi
	if [ -n "$TMP_DIR" ]; then
		rm -rf "$TMP_DIR"
	fi
}
trap cleanup EXIT

die() {
	echo "Error: $*" >&2
	exit 1
}

info() {
	echo "==> $*"
}

usage() {
	cat <<EOF
Usage: ${0##*/} [--help]

Prepares a local release from the version bump and changelog entry already
prepared in the working tree. It checks version and changelog, builds,
commits, tags, creates the archive, signs it, and verifies the signature.
It does not push.

Environment overrides:
  RELEASE_KEY   Private key path (default: ~/.nextcloud/certificates/${APP_ID}.key)
  RELEASE_CERT  Public certificate path (default: ~/.nextcloud/certificates/${APP_ID}.crt)
EOF
}

if [ "$#" -gt 0 ]; then
	case "$1" in
		-h|--help)
			if [ "$#" -ne 1 ]; then
				usage >&2
				echo "Error: --help takes no arguments." >&2
				exit 2
			fi
			usage
			exit 0
			;;
		*)
			usage >&2
			echo "Error: Unknown argument: $1" >&2
			exit 2
			;;
	esac
fi

require_file() {
	[ -f "$1" ] || die "Missing file: $1"
}

list_changed_paths() {
	{
		git diff --name-only
		git diff --cached --name-only
		git ls-files --others --exclude-standard
	} | sort -u
}

check_worktree() {
	local path
	while IFS= read -r path; do
		[ -n "$path" ] || continue
		case "$path" in
			appinfo/info.xml|package.json|package-lock.json|CHANGELOG.md) ;;
			js/*|css/*) ;;
			*) die "Unrelated working tree change: $path. Commit or stash it before releasing." ;;
		esac
	done < <(list_changed_paths)
}

for cmd in git node npm openssl gzip tar; do
	command -v "$cmd" >/dev/null 2>&1 || die "Required command not found: $cmd"
done

for file in appinfo/info.xml package.json package-lock.json CHANGELOG.md; do
	require_file "$file"
done

info "Checking Git state"
git rev-parse --is-inside-work-tree >/dev/null 2>&1 || die "Not inside a Git repository."
branch="$(git symbolic-ref --short HEAD 2>/dev/null || true)"
[ "$branch" = "$BRANCH" ] || die "Expected branch '$BRANCH', but current branch is '${branch:-detached HEAD}'."
if git remote get-url origin >/dev/null 2>&1; then
	if ! git fetch --quiet origin "$BRANCH" 2>/dev/null; then
		echo "Warning: could not fetch origin/$BRANCH; using cached remote state." >&2
	fi
	if git rev-parse -q --verify "refs/remotes/origin/$BRANCH" >/dev/null 2>&1; then
		git merge-base --is-ancestor "refs/remotes/origin/$BRANCH" HEAD || die "$BRANCH is behind origin/$BRANCH. Run 'git pull --ff-only' first."
	fi
fi
check_worktree

info "Checking version and changelog"
VERSION="$(sed -n 's:.*<version>\([^<]*\)</version>.*:\1:p' appinfo/info.xml | head -n 1)"
[ -n "$VERSION" ] || die "No <version> found in appinfo/info.xml."
version_count="$(grep -o '<version>' appinfo/info.xml | wc -l | tr -d ' ')"
[ "$version_count" -eq 1 ] || die "Expected exactly one <version> element in appinfo/info.xml."
[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+([.-][0-9A-Za-z.-]+)?$ ]] || die "Invalid version '$VERSION' in appinfo/info.xml."
xml_id="$(sed -n 's:.*<id>\([^<]*\)</id>.*:\1:p' appinfo/info.xml | head -n 1)"
[ "$xml_id" = "$APP_ID" ] || die "appinfo/info.xml app ID is '$xml_id', expected '$APP_ID'."

pkg_version="$(node -p "require('./package.json').version")"
[ "$pkg_version" = "$VERSION" ] || die "package.json version ($pkg_version) does not match appinfo/info.xml ($VERSION)."

lock_versions="$(node -e "const l=require('./package-lock.json'); process.stdout.write([l.version || '', (l.packages && l.packages[''] && l.packages[''].version) || ''].join(' '))")"
read -r lock_version lock_root_version <<< "$lock_versions"
[ "$lock_version" = "$VERSION" ] || die "package-lock.json version ($lock_version) does not match appinfo/info.xml ($VERSION)."
[ -z "$lock_root_version" ] || [ "$lock_root_version" = "$VERSION" ] || die "package-lock.json root package version ($lock_root_version) does not match appinfo/info.xml ($VERSION)."

if git rev-parse -q --verify "refs/tags/v$VERSION" >/dev/null 2>&1; then
	die "Tag v$VERSION already exists. Bump the version first."
fi

heading="$(grep -m 1 '^## ' CHANGELOG.md || true)"
version_re="${VERSION//./\\.}"
printf '%s\n' "$heading" | grep -Eq "^## ${version_re} \([0-9]{4}-[0-9]{2}-[0-9]{2}\)$" || die "Top CHANGELOG.md heading must be '## $VERSION (YYYY-MM-DD)', found: '${heading:-none}'."

info "Checking signing key and certificate"
[ -r "$KEY" ] || die "Private key not readable: $KEY"
TMP_DIR="$(mktemp -d)"
if [ ! -r "$CERT" ]; then
	command -v curl >/dev/null 2>&1 || die "Certificate not found: $CERT (and curl is not available to download it)."
	CERT="$TMP_DIR/${APP_ID}.crt"
	curl -fsSL "$CERT_URL" -o "$CERT" || die "Could not download the app certificate from $CERT_URL."
fi
openssl x509 -in "$CERT" -pubkey -noout > "$TMP_DIR/cert-pub.pem" 2>/dev/null || die "Could not read public certificate: $CERT"
openssl pkey -in "$KEY" -pubout > "$TMP_DIR/key-pub.pem" 2>/dev/null || die "Could not read private key: $KEY"
cmp -s "$TMP_DIR/key-pub.pem" "$TMP_DIR/cert-pub.pem" || die "Private key and app certificate do not match."

info "Building frontend"
npm ci --no-audit --no-fund
npm run build
check_worktree

if git diff --quiet HEAD -- appinfo/info.xml package.json package-lock.json CHANGELOG.md; then
	die "No version, package or changelog changes to commit."
fi

info "Committing release and creating tag v$VERSION"
git add -A -- appinfo/info.xml package.json package-lock.json CHANGELOG.md js css
git diff --cached --quiet && die "Nothing staged to commit."
git commit -m "release: version $VERSION"
COMMIT_CREATED=1
git tag -a "v$VERSION" -m "Version $VERSION"
TAG_CREATED=1

info "Creating archive"
mkdir -p dist
ARCHIVE="dist/${APP_ID}-${VERSION}.tar.gz"
SIGNATURE="dist/${APP_ID}-${VERSION}.signature.txt"
git archive --format=tar --prefix="${APP_ID}/" "v$VERSION" | gzip -9 > "$ARCHIVE"

listing="$(tar -tzf "$ARCHIVE")"
[ "$(printf '%s\n' "$listing" | cut -d/ -f1 | sort -u)" = "$APP_ID" ] || die "Archive must contain only the top-level directory '$APP_ID/'."
if printf '%s\n' "$listing" | grep -Eq '(^|/)(\.git|node_modules|dist)(/|$)'; then
	die "Archive contains forbidden files (.git, node_modules or dist)."
fi
printf '%s\n' "$listing" | grep -qx "${APP_ID}/appinfo/info.xml" || die "Archive is missing appinfo/info.xml."
printf '%s\n' "$listing" | grep -qx "${APP_ID}/LICENSE" || die "Archive is missing LICENSE."
printf '%s\n' "$listing" | grep -q "^${APP_ID}/css/." || die "Archive is missing css files."
printf '%s\n' "$listing" | grep -q "^${APP_ID}/js/." || die "Archive is missing js files."
tar -xOf "$ARCHIVE" "${APP_ID}/appinfo/info.xml" | grep -q "<version>${VERSION}</version>" || die "Archive info.xml does not contain version $VERSION."

info "Signing and verifying archive"
openssl dgst -sha512 -sign "$KEY" "$ARCHIVE" | openssl base64 -A > "$SIGNATURE"
chmod 600 "$SIGNATURE"
openssl base64 -d -A < "$SIGNATURE" > "$TMP_DIR/release.sig"
openssl dgst -sha512 -verify "$TMP_DIR/cert-pub.pem" -signature "$TMP_DIR/release.sig" "$ARCHIVE" >/dev/null || die "Signature verification failed."

cat <<EOF

Release $VERSION prepared locally:
  commit:    $(git rev-parse --short HEAD)
  tag:       v$VERSION
  archive:   $ARCHIVE
  signature: $SIGNATURE

Next steps (not done by this script):
  git push origin $BRANCH v$VERSION
  gh release create v$VERSION "$ARCHIVE" "$SIGNATURE" --title "Deck-GitHub Sync $VERSION" --notes "Release $VERSION"
  Then submit the GitHub asset URL and the signature file content in the App Store.
EOF
