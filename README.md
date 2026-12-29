# Deck ↔ GitHub Projects Sync

Sync Nextcloud Deck boards with GitHub Projects v2. Choose a sync direction for each mapping and for individual fields, then let a background job keep both sides up to date.

Test a new mapping with disposable boards before using it for important work.

## Preview

The setup wizard saves a mapping only after you review the preview and activate sync. These screenshots show a local Nextcloud instance with a sample Deck board and simulated GitHub data.

![Connect GitHub in the six-step setup wizard](docs/screenshots/sync-settings.png)

| Choose sync directions | Review estimated changes |
| --- | --- |
| ![Choose a direction for the board and each field](docs/screenshots/sync-fields.png) | ![Review planned changes before activating sync](docs/screenshots/sync-preview.png) |

You can import the [sample product launch board](docs/demo-board.json) through Deck's **Import board** action. [View the board](docs/screenshots/deck-demo-board.jpg) or [inspect a sample card](docs/screenshots/deck-card-details.jpg).

## What it does

- Maps a Deck board to a GitHub Project v2 and Deck stacks to its **Status** options.
- Creates and updates cards and Project items in both directions. Without a repository, items are Project drafts; with a repository, the app uses GitHub Issues.
- Syncs title, description, labels, assignees, start and due dates, completion state, and comments. Each field can be set to both directions, one direction, or off.
- Offers GitHub OAuth or a personal access token for each user. A GitHub App can provide server-side credentials.
- Previews likely item and list changes, lets you choose which side wins conflicts per mapping, and shows counts for the last ten runs.
- Runs on Nextcloud background jobs, with manual sync and an optional GitHub webhook.

Deck attachments stay in Nextcloud. Assignees require a GitHub-to-Nextcloud user mapping. Pull requests appear as read-only Deck cards. Existing Issues are not moved between repositories.

## Requirements

- Nextcloud 31–36 and the **Deck** app
- A GitHub account with access to a Project v2
- System cron for scheduled sync
- GitHub OAuth app or a suitable personal access token; a GitHub App is optional

## Install and configure

1. Enable Deck and install [Deck-GitHub Sync](https://apps.nextcloud.com/apps/deckgithubsync) from the Nextcloud App Store. If the App Store is disabled, follow the [manual installation guide](docs/SETUP.md). The repository includes built frontend assets, so installing from source does not require Node.js on the Nextcloud server.
2. Configure a GitHub OAuth app in the Nextcloud admin settings, or connect with a personal access token.
3. In personal settings, select a Deck board and GitHub Project. Optionally choose an Issue repository.
4. Choose sync directions and user mappings, then run a manual sync on test data.
5. Enable system cron and, if needed, a GitHub webhook.

See [usage](docs/USAGE.md), [architecture](docs/ARCHITECTURE.md), [API](docs/API.md), and [troubleshooting](docs/TROUBLESHOOTING.md).
Maintainers can use the [release guide](docs/RELEASE.md) for App Store packaging and signing.

## Development

```bash
npm ci
npm run build
```

The build writes JavaScript to `js/` and CSS to `css/`, where Nextcloud expects them. Both directories are included in releases. The PHP unit tests live under `tests/Unit/` and run inside a Nextcloud server checkout: place the app at `apps/deckgithubsync`, run `composer install`, install and enable the app, then run `composer run test:unit`. GitHub Actions runs PHP lint, PHPUnit against Nextcloud 31–36, a build drift check, an npm audit check, and an archive check on pushes and pull requests.

### Integration test with Deck

Use a disposable Nextcloud instance with Deck and this app enabled. Run the test in a separate process from the unit tests and replace `testuser` with an existing user who can create boards.

```bash
DECK_SYNC_TEST_USER=testuser vendor/bin/phpunit tests/Integration
```

The test imports a simulated GitHub issue twice, checks the resulting Deck card and comment, then exports a reply. It uses real Deck services and rolls back the database transaction. It requires no GitHub credentials.

Issues and suggestions: [GitHub Issues](https://github.com/SchVinzenz/Github-Projects-for-Deck/issues). Licensed under [AGPL-3.0-or-later](LICENSE).
