<?php

declare(strict_types=1);

namespace OCA\DeckGithubSync\Tests\Unit\Service;

use OCA\DeckGithubSync\Db\BoardMap;
use OCA\DeckGithubSync\Service\SyncHistory;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

class SyncHistoryTest extends TestCase {
	public function testOnlyTenSummariesAreKeptAndClearedWithTheMapping(): void {
		$map = new BoardMap();
		$map->setId(42);
		$map->setUserId('alice');
		$json = 'invalid';
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->with('alice', 'deckgithubsync', 'history_42', '[]')
			->willReturnCallback(static function () use (&$json): string {
				return $json;
			});
		$config->expects($this->exactly(12))->method('setUserValue')->with('alice', 'deckgithubsync', 'history_42', $this->anything())
			->willReturnCallback(static function ($uid, $app, $key, $value) use (&$json): void {
				$json = $value;
			});
		$config->expects($this->once())->method('deleteUserValue')->with('alice', 'deckgithubsync', 'history_42');
		$history = new SyncHistory($config);
		$this->assertSame([], $history->recent($map));
		for ($i = 1; $i <= 12; $i++) {
			$history->record($map, [
				'deck_to_github' => $i, 'github_to_deck' => 1,
				'errors' => ['private error'], 'warnings' => ['private warning', 'another warning'],
			]);
		}
		$this->assertStringNotContainsString('private', $json);
		$this->assertCount(10, json_decode($json, true));
		$rows = $history->recent($map);
		$this->assertSame(range(12, 3), array_column($rows, 'deck_to_github'));
		$this->assertSame(1, $rows[0]['errors']);
		$this->assertSame(2, $rows[0]['warnings']);
		$history->clear($map);
	}
}
