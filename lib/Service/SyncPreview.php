<?php

declare(strict_types=1);

namespace OCA\DeckGithubSync\Service;

use OCA\DeckGithubSync\Db\BoardMap;
use OCA\DeckGithubSync\Db\ItemMap;
use OCA\DeckGithubSync\Db\ItemMapMapper;

/** Read-only, item-level estimate. Never call ensure*, create*, or syncBoard here. */
final class SyncPreview {
	public function __construct(
		private DeckService $deck,
		private GithubProjectService $github,
		private ItemMapMapper $links,
	) {
	}

	public function build(BoardMap $map): array {
		$uid = $map->getUserId();
		$project = $map->getGithubProjectId();
		$cards = $this->deck->getCards($uid, $map->getDeckBoardId());
		$stacks = $this->deck->getStacks($uid, $map->getDeckBoardId());
		$fields = $this->github->getFields($uid, $project);
		$items = [];
		$cursor = null;
		do {
			$page = $this->github->listItems($uid, $project, $cursor);
			foreach ($page['items'] as $item) {
				if (!empty($item['content']['__typename'])) {
					$items[$item['id']] = $item;
				}
			}
			$cursor = $page['hasNext'] ? $page['cursor'] : null;
		} while ($cursor !== null);

		$push = $map->getDirection() !== BoardMap::DIR_TO_DECK;
		$pull = $map->getDirection() !== BoardMap::DIR_TO_GITHUB;
		$changes = [];
		$stackNames = array_column($stacks, 'title');
		$options = array_keys($fields['options'] ?? []);
		$compare = static fn ($a, $b): int => mb_strtolower((string)$a) <=> mb_strtolower((string)$b);
		if ($pull && $stackNames === [] && $options === []) {
			$changes[] = ['action' => 'stack', 'title' => 'Todo'];
		}
		if ($pull) {
			foreach (array_udiff($options, $stackNames, $compare) as $title) {
				$changes[] = ['action' => 'stack', 'title' => $title];
			}
		}
		if ($push && !empty($fields['statusFieldId'])) {
			foreach (array_udiff($stackNames, $options, $compare) as $title) {
				$changes[] = ['action' => 'option', 'title' => $title];
			}
		}

		$byCard = $linked = $titles = [];
		// The setup wizard previews an unsaved mapping with no existing links.
		$links = $map->getId() === null ? [] : $this->links->findByMap($map->getId());
		foreach ($links as $link) {
			$byCard[$link->getDeckCardId()] = $link;
			$linked[$link->getGithubItemId()] = true;
		}
		foreach ($items as $id => $item) {
			$key = SyncState::normTitle($item['content']['title'] ?? '');
			if ($key !== '' && !isset($linked[$id])) {
				$titles[$key] = $id;
			}
		}
		foreach ($cards as $card) {
			$title = $card['title'];
			$link = $byCard[$card['id']] ?? null;
			if ($link !== null) {
				$item = $items[$link->getGithubItemId()] ?? null;
				$action = $item === null ? 'missing' : $this->linkedAction($map, $link, $card, $item);
				if ($action !== null) {
					$changes[] = ['action' => $action, 'title' => $title, 'conflict' => $push && $pull
						&& $item !== null && $item['content']['__typename'] !== 'PullRequest'
						&& SyncState::conflict($link, $card, $item)];
				}
				continue;
			}
			$key = SyncState::normTitle($title);
			if (isset($titles[$key])) {
				$linked[$titles[$key]] = true;
				unset($titles[$key]);
				$changes[] = ['action' => 'link', 'title' => $title];
			} elseif ($push) {
				$changes[] = ['action' => $map->getGithubRepository() === '' ? 'draft' : 'issue', 'title' => $title];
			}
		}
		if ($pull) {
			foreach ($items as $id => $item) {
				if (!isset($linked[$id])) {
					$changes[] = ['action' => 'card', 'title' => $item['content']['title'] ?? $id];
				}
			}
		}
		return ['changes' => $changes];
	}

	private function linkedAction(BoardMap $map, ItemMap $link, array $card, array $item): ?string {
		$type = $item['content']['__typename'];
		$push = $map->getDirection() !== BoardMap::DIR_TO_DECK && $type !== 'PullRequest';
		$pull = $map->getDirection() !== BoardMap::DIR_TO_GITHUB;
		if ($push && $type === 'DraftIssue' && $map->getGithubRepository() !== '') {
			return 'convert';
		}
		if ($push && $link->getSyncHash() === 'pending_draft') {
			return 'push';
		}
		if ($push && $link->getDeckHash() !== SyncState::hashDeck($card)) {
			return $pull && SyncState::winner($map, $link, $card, $item) === 'github' ? 'pull' : 'push';
		}
		if ($pull && $link->getGithubHash() !== SyncState::hashGithub($item)) {
			return $push && SyncState::winner($map, $link, $card, $item) === 'deck' ? null : 'pull';
		}
		return null;
	}
}
