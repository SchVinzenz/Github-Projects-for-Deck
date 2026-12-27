<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DeckGithubSync\Service;

use OCA\DeckGithubSync\Db\BoardMap;
use OCA\DeckGithubSync\Db\ItemMap;

/** Pure comparisons and expected Deck state shared by preview and sync. */
final class SyncState {
	public static function conflict(ItemMap $link, array $card, array $item): bool {
		return $link->getDeckHash() !== '' && $link->getGithubHash() !== ''
			&& $link->getDeckHash() !== self::hashDeck($card)
			&& $link->getGithubHash() !== self::hashGithub($item);
	}

	public static function winner(BoardMap $map, ItemMap $link, array $card, array $item): string {
		if (($item['content']['__typename'] ?? '') === 'PullRequest') {
			return 'github';
		}
		if ($map->getConflictPolicy() !== 'newest' && self::conflict($link, $card, $item)) {
			return $map->getConflictPolicy();
		}
		return self::newerSide($card, $item);
	}

	public static function normTitle(string $title): string {
		$t = mb_strtolower(trim($title));
		return $t !== '' && $t !== 'github item' ? $t : '';
	}

	/** Last-write-wins: newer side wins per item, decided by updatedAt/lastModified. */
	public static function newerSide(array $card, array $gItem): string {
		$deckTs = (int)($card['lastModified'] ?? 0);
		$ghTs = strtotime($gItem['updatedAt'] ?? '@0') ?: 0;
		$contentTs = strtotime($gItem['content']['updatedAt'] ?? '@0') ?: 0;
		$ghTs = max($ghTs, $contentTs);
		return $deckTs >= $ghTs ? 'deck' : 'github';
	}

	/**
	 * Expected Deck label list after syncLabels(): existing casing and order are
	 * kept, removed labels are dropped and missing GitHub labels are appended.
	 *
	 * @param string[] $existing
	 * @param string[] $ghLabels
	 * @return string[]
	 */
	public static function applyLabelState(array $existing, array $ghLabels, bool $replace): array {
		$wanted = [];
		foreach ($ghLabels as $title) {
			$title = trim((string)$title);
			if ($title === '') {
				continue;
			}
			$key = mb_strtolower($title);
			if (!isset($wanted[$key])) {
				$wanted[$key] = $title;
			}
		}
		$result = [];
		$seen = [];
		foreach ($existing as $title) {
			$title = (string)$title;
			$key = mb_strtolower($title);
			if ($title === '' || isset($seen[$key]) || ($replace && !isset($wanted[$key]))) {
				continue;
			}
			$result[] = $title;
			$seen[$key] = true;
		}
		foreach ($wanted as $key => $title) {
			if (!isset($seen[$key])) {
				$result[] = $title;
				$seen[$key] = true;
			}
		}
		return $result;
	}

	/**
	 * Expected Deck assignee list after syncAssignees(): existing assignees keep
	 * their order, managed users no longer wanted are dropped, wanted users that
	 * were assigned successfully are appended, failed ones are left out.
	 *
	 * @param string[] $existing
	 * @param string[] $wantedUids
	 * @param string[] $managedUids
	 * @param array<string,string> $failed failed Deck user id => message
	 * @return string[]
	 */
	public static function applyAssigneeState(array $existing, array $wantedUids, array $managedUids, array $failed): array {
		$managed = [];
		foreach ($managedUids as $uid) {
			$managed[trim((string)$uid)] = true;
		}
		$wanted = [];
		foreach ($wantedUids as $uid) {
			$wanted[trim((string)$uid)] = true;
		}
		$result = [];
		$seen = [];
		foreach ($existing as $uid) {
			$uid = trim((string)$uid);
			if ($uid === '' || isset($seen[$uid]) || (isset($managed[$uid]) && !isset($wanted[$uid]))) {
				continue;
			}
			$result[] = $uid;
			$seen[$uid] = true;
		}
		foreach ($wantedUids as $uid) {
			$uid = trim((string)$uid);
			if ($uid === '' || isset($seen[$uid]) || isset($failed[$uid])) {
				continue;
			}
			$result[] = $uid;
			$seen[$uid] = true;
		}
		return $result;
	}

	public static function hashDeck(array $card): string {
		// Normalize dates so Deck's ISO timestamps and GitHub's Y-m-d dates hash equally.
		return hash('sha256', implode('|', [
			$card['title'] ?? '', $card['description'] ?? '',
			(string)($card['stackId'] ?? ''),
			(string)(DeckService::normalizeDue($card['duedate'] ?? null) ?? ''),
			(string)(DeckService::normalizeDue($card['startdate'] ?? null) ?? ''),
			(string)(int)($card['done'] ?? false),
			implode(',', $card['labels'] ?? []), implode(',', $card['assignedUsers'] ?? []),
		]));
	}

	public static function hashGithub(array $item): string {
		$c = $item['content'] ?? [];
		$dates = [];
		foreach ($item['fieldValues']['nodes'] ?? [] as $field) {
			if (($field['__typename'] ?? '') === 'ProjectV2ItemFieldDateValue') {
				$dates[(string)($field['field']['id'] ?? '')] = (string)($field['date'] ?? '');
			}
		}
		ksort($dates);
		return hash('sha256', implode('|', [
			$c['title'] ?? '', $c['body'] ?? '', GithubProjectService::statusOf($item), (string)(int)($c['closed'] ?? false),
			json_encode($dates),
			implode(',', GithubProjectService::labelsOf($item)),
			implode(',', GithubProjectService::assigneesOf($item)),
		]));
	}
}
