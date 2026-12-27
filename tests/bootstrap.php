<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// The unit tests run inside a Nextcloud server checkout. The app must be
// located at apps/deckgithubsync (or a symlink) so the server bootstrap and
// the app sources can be found from this directory.
define('PHPUNIT_RUN', 1);

require_once __DIR__ . '/../../../lib/base.php';

\OC::$composerAutoloader->addPsr4('OCA\\DeckGithubSync\\', dirname(__DIR__) . '/lib/', true);

$vendorAutoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($vendorAutoload)) {
	require_once $vendorAutoload;
}
