# App Store release

The App Store reads metadata from `appinfo/info.xml` inside a signed release archive. The screenshots in that file are served from this repository and require the repository to be public.

In the examples below, replace `X.Y.Z` with the version being released (for example `1.0.1`). The Git tag for it is `vX.Y.Z`.

## One-time setup

- Obtain an App Store certificate for the app ID `deckgithubsync` and register the app ID, following the [official App Developer Guide](https://nextcloudappstore.readthedocs.io/en/latest/developer.html). Keep the private key outside the repository; the examples expect it at `~/.nextcloud/certificates/deckgithubsync.key`.
- Review the source and Git history before changing repository visibility. Confirm that all screenshot URLs in `appinfo/info.xml` return images without authentication.

## Automatic App Store publication

Add a repository Actions secret named `NEXTCLOUD_APPSTORE_TOKEN` under
[Settings → Secrets and variables → Actions](https://github.com/SchVinzenz/Github-Projects-for-Deck/settings/secrets/actions).
Use the [App Store account token](https://apps.nextcloud.com/account/token) of a
maintainer who can publish this app. Keep the signing key local.

Publishing a stable GitHub release triggers **Publish to Nextcloud App Store**.
Upload the archive and signature before publishing, for example by creating a
draft first. The workflow checks the public archive against Nextcloud's public
certificate, verifies the app ID and tag, then submits the download URL and
signature to the [App Store API](https://nextcloudappstore.readthedocs.io/en/latest/api/restapi.html).
It skips prereleases. Publishing from another workflow using GitHub's built-in
`GITHUB_TOKEN` may not trigger a release event. Use the manual run below in that case.

To retry or submit an existing release, open **Actions → Publish to Nextcloud App Store
→ Run workflow** on `main`. Enter a stable tag such as `v1.1.0`. Keep **Verify the signed
assets without publishing** selected for a dry run. Deselect it to submit the release.
Check the workflow result and the [store listing](https://apps.nextcloud.com/apps/deckgithubsync).
If the token changes, update the repository secret.

## Release steps

After preparing the version and changelog in step 1, `scripts/release.sh` can run steps 2–5 locally instead of doing them by hand. It checks version and changelog, runs `npm ci` and `npm run build`, commits, tags, creates the archive, and signs and verifies it. It does not validate `info.xml` against the schema, run the PHP checks, or push; continue with steps 6 and 7 afterwards.

1. Start from an up-to-date `main` and prepare the version:
   - Set `<version>` to `X.Y.Z` in `appinfo/info.xml`.
   - Set the version in `package.json` and `package-lock.json`, for example with `npm version X.Y.Z --no-git-tag-version`.
   - Add a `## X.Y.Z (YYYY-MM-DD)` section at the top of `CHANGELOG.md`.
2. Run `npm ci && npm run build`, validate `appinfo/info.xml` against the [App Store schema](https://apps.nextcloud.com/schema/apps/info.xsd), and run the PHP checks in a Nextcloud server checkout.
3. Commit the release (include `js/` and `css/` if the build changed them) and tag the tested commit:

   ```bash
   git add appinfo/info.xml package.json package-lock.json CHANGELOG.md js css
   git commit -m "release: version X.Y.Z"
   git tag -a vX.Y.Z -m "Version X.Y.Z"
   ```

4. Build the archive from the tag and check its contents:

   ```bash
   mkdir -p dist
   git archive --format=tar --prefix=deckgithubsync/ vX.Y.Z | gzip -9 > dist/deckgithubsync-X.Y.Z.tar.gz
   tar -tzf dist/deckgithubsync-X.Y.Z.tar.gz | head
   ```

   Its only top-level directory must be `deckgithubsync/`. The archive must include `css/`, `js/`, and `LICENSE`, and must not contain `node_modules/` or `.git/`. A GitHub-generated source archive has a different top-level name and is unsuitable.
5. Sign the *exact* archive bytes and store the one-line Base64 signature in a file:

   ```bash
   openssl dgst -sha512 -sign ~/.nextcloud/certificates/deckgithubsync.key dist/deckgithubsync-X.Y.Z.tar.gz | openssl base64 -A > dist/deckgithubsync-X.Y.Z.signature.txt
   ```

   Do not change the archive after signing. To check the signature against the public certificate:

   ```bash
   curl -sL https://raw.githubusercontent.com/nextcloud/app-certificate-requests/master/deckgithubsync/deckgithubsync.crt -o /tmp/deckgithubsync.crt
   openssl x509 -in /tmp/deckgithubsync.crt -pubkey -noout > /tmp/deckgithubsync.pub.pem
   base64 -d dist/deckgithubsync-X.Y.Z.signature.txt > /tmp/deckgithubsync.sig
   openssl dgst -sha512 -verify /tmp/deckgithubsync.pub.pem -signature /tmp/deckgithubsync.sig dist/deckgithubsync-X.Y.Z.tar.gz
   ```

   The command must print `Verified OK`.
6. Push the commit and tag, then create a GitHub release for the tag with the archive and signature file:

   ```bash
   git push origin main vX.Y.Z
   gh release create vX.Y.Z dist/deckgithubsync-X.Y.Z.tar.gz dist/deckgithubsync-X.Y.Z.signature.txt --title "Deck-GitHub Sync X.Y.Z" --notes "Release X.Y.Z"
   ```

   Alternatively, create the release in the GitHub web interface and upload both files. The archive asset URL is the public HTTPS download URL, for example `https://github.com/SchVinzenz/Github-Projects-for-Deck/releases/download/vX.Y.Z/deckgithubsync-X.Y.Z.tar.gz`.
7. Check the [publication workflow](https://github.com/SchVinzenz/Github-Projects-for-Deck/actions/workflows/nextcloud-store.yml) and verify the store listing, screenshots and installation. If automation is unavailable, submit the archive URL and signature through the [release form](https://apps.nextcloud.com/developer/apps/releases/new) with *Nightly* unchecked.

Do not claim a GitHub Projects board screenshot until an actual Project is connected and captured. The current gallery shows the setup wizard with simulated GitHub data and a local Deck demonstration.
