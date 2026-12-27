<?php

declare(strict_types=1);

namespace OCA\DeckGithubSync\Service;

use OCA\DeckGithubSync\AppInfo\Application;
use OCA\DeckGithubSync\Db\BoardMap;
use OCP\IConfig;

/** Store only counts, never card content or raw errors from remote services. */
final class SyncHistory {
	public function __construct(private IConfig $config) {
	}

	public function recent(BoardMap $map): array {
		$json = $this->config->getUserValue($map->getUserId(), Application::APP_ID, 'history_' . $map->getId(), '[]');
		$rows = json_decode($json, true);
		return is_array($rows) ? array_slice($rows, 0, 10) : [];
	}

	public function record(BoardMap $map, array $result): void {
		$rows = $this->recent($map);
		array_unshift($rows, [
			'time' => time(),
			'deck_to_github' => $result['deck_to_github'],
			'github_to_deck' => $result['github_to_deck'],
			'errors' => count($result['errors']),
			'warnings' => count($result['warnings']),
		]);
		$this->config->setUserValue($map->getUserId(), Application::APP_ID, 'history_' . $map->getId(),
			json_encode(array_slice($rows, 0, 10), JSON_THROW_ON_ERROR));
	}

	public function clear(BoardMap $map): void {
		$this->config->deleteUserValue($map->getUserId(), Application::APP_ID, 'history_' . $map->getId());
	}
}
