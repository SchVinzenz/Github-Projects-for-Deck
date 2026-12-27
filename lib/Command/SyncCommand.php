<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DeckGithubSync\Command;

use OCA\DeckGithubSync\Db\BoardMapMapper;
use OCA\DeckGithubSync\Service\SyncService;
use OCP\Lock\LockedException;
use OCP\Server;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class SyncCommand extends Command {
	protected function configure(): void {
		$this->setName('deckgithubsync:sync')
			->setDescription('Sync Deck boards with GitHub Projects')
			->addArgument('map-id', InputArgument::OPTIONAL, 'Board map ID (omit for all due)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$maps = Server::get(BoardMapMapper::class);
		$sync = Server::get(SyncService::class);
		$mapId = $input->getArgument('map-id');
		if ($mapId !== null) {
			try {
				$map = $maps->findById((int)$mapId);
			} catch (\Exception) {
				$output->writeln('<error>Mapping not found: ' . $mapId . '</error>');
				return 1;
			}
			try {
				$stats = $sync->syncBoard($map);
			} catch (LockedException $e) {
				$output->writeln('<error>Mapping ' . $map->getId() . ' is busy: ' . $e->getMessage() . '</error>');
				return 1;
			}
			$output->writeln(json_encode($stats));
			return count($stats['errors']) > 0 ? 1 : 0;
		}
		$failed = false;
		foreach ($maps->findAllDue(time() - 1) as $map) {
			try {
				$stats = $sync->syncBoard($map);
			} catch (\Throwable $e) {
				$failed = true;
				$output->writeln("<error>map {$map->getId()}: " . $e->getMessage() . '</error>');
				continue;
			}
			$output->writeln("map {$map->getId()}: " . json_encode($stats));
			$failed = $failed || $stats['errors'] !== [];
		}
		return $failed ? 1 : 0;
	}
}
