<?php

declare(strict_types=1);

namespace OCA\DeckGithubSync\Tests\Unit\Service;

use OCA\DeckGithubSync\Db\BoardMap;
use OCA\DeckGithubSync\Db\BoardMapMapper;
use OCA\DeckGithubSync\Db\ItemMap;
use OCA\DeckGithubSync\Db\ItemMapMapper;
use OCA\DeckGithubSync\Db\UserMapMapper;
use OCA\DeckGithubSync\Service\DeckService;
use OCA\DeckGithubSync\Service\GithubProjectService;
use OCA\DeckGithubSync\Service\SyncService;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SyncHashTest extends TestCase {
	/** sync_hash, deck_hash and github_hash are all varchar(64). */
	private const HASH_COLUMN_LENGTH = 64;

	public function testDeckAndGithubHashesFitDatabaseColumns(): void {
		$sync = $this->syncService($this->createMock(DeckService::class));
		$card = [
			'id' => 20, 'title' => 'A card', 'description' => 'Body', 'stackId' => 30,
			'duedate' => '2026-10-01', 'startdate' => '2026-09-20', 'done' => false,
			'labels' => ['bug'], 'assignedUsers' => ['alice'],
		];
		$item = [
			'content' => [
				'__typename' => 'Issue', 'title' => 'A card', 'body' => 'Body', 'closed' => false,
				'labels' => ['nodes' => [['name' => 'bug']]],
				'assignees' => ['nodes' => [['login' => 'alice']]],
			],
			'fieldValues' => ['nodes' => [
				['__typename' => 'ProjectV2ItemFieldSingleSelectValue', 'name' => 'In Progress', 'field' => ['id' => 'F1', 'name' => 'Status']],
				['__typename' => 'ProjectV2ItemFieldDateValue', 'date' => '2026-10-01', 'field' => ['id' => 'D1']],
			]],
		];

		$deckHash = $sync->hashDeck($card);
		$githubHash = $sync->hashGithub($item);

		$this->assertSame(self::HASH_COLUMN_LENGTH, strlen($deckHash));
		$this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $deckHash);
		$this->assertSame(self::HASH_COLUMN_LENGTH, strlen($githubHash));
		$this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $githubHash);
		$this->assertSame($deckHash, $sync->hashDeck($card));
		$this->assertSame($githubHash, $sync->hashGithub($item));

		$changedCard = $card;
		$changedCard['title'] = 'Renamed card';
		$this->assertNotSame($deckHash, $sync->hashDeck($changedCard));

		$changedItem = $item;
		$changedItem['content']['title'] = 'Renamed issue';
		$this->assertNotSame($githubHash, $sync->hashGithub($changedItem));
	}

	public function testCommentHashFitsSyncHashColumn(): void {
		$comments = ['First comment', 'Second comment'];
		$deck = $this->createMock(DeckService::class);
		$deck->method('getComments')->with(20)->willReturn($comments);
		$sync = $this->syncService($deck);

		$hash = (new \ReflectionMethod(SyncService::class, 'commentHash'))->invoke($sync, 20);

		$this->assertSame('comments:' . substr(hash('sha256', (string)json_encode($comments)), 0, 54), $hash);
		$this->assertLessThanOrEqual(self::HASH_COLUMN_LENGTH, strlen($hash));
	}

	public function testSavedCommentSyncHashFitsColumnLimit(): void {
		$map = new BoardMap();
		$map->setId(1);
		$map->setUserId('alice');
		$map->setDeckBoardId(10);
		$map->setGithubProjectId('P1');
		$map->setDirection(BoardMap::DIR_TO_GITHUB);
		$map->setFieldConfig('{}');
		$map->setStatusFieldId('F1');

		$card = [
			'id' => 20, 'title' => 'Card', 'description' => 'Body', 'stackId' => 30,
			'duedate' => null, 'startdate' => null, 'done' => false,
			'labels' => [], 'assignedUsers' => [], 'lastModified' => 1,
		];
		$link = new ItemMap();
		$link->setMapId(1);
		$link->setDeckCardId(20);
		$link->setGithubItemId('I1');
		$link->setContentType('Issue');

		$maps = $this->createMock(BoardMapMapper::class);
		$maps->expects($this->once())->method('update')->with($map);
		$items = $this->createMock(ItemMapMapper::class);
		$items->method('findByMap')->with(1)->willReturn([$link]);
		$items->expects($this->once())->method('update')->with($link);
		$users = $this->createMock(UserMapMapper::class);
		$users->method('findByMap')->willReturn([]);
		$deck = $this->createMock(DeckService::class);
		$deck->method('getCards')->willReturn([$card]);
		$deck->method('getStacks')->willReturn([['id' => 30, 'title' => 'To do']]);
		$deck->method('getComments')->with(20)->willReturn(['Hello']);
		$github = $this->createMock(GithubProjectService::class);
		$github->method('getFields')->willReturn([
			'fields' => [], 'statusFieldId' => 'F1', 'dateFieldId' => '',
			'startDateFieldId' => '', 'options' => [],
		]);
		$github->method('ensureDateFields')->willReturn(['startDateFieldId' => '', 'dateFieldId' => '']);
		$github->method('ensureStatusOptions')->willReturn([]);
		$github->method('listItems')->willReturn(['items' => [[
			'id' => 'I1', 'updatedAt' => '2026-09-22T12:00:00Z',
			'content' => [
				'__typename' => 'Issue', 'id' => 'ISSUE1', 'number' => 7,
				'title' => 'Card', 'body' => 'Body', 'closed' => false,
				'repository' => ['nameWithOwner' => 'org/repo'],
				'labels' => ['nodes' => []], 'assignees' => ['nodes' => []],
			],
			'fieldValues' => ['nodes' => []],
		]], 'hasNext' => false, 'cursor' => null]);
		$github->method('getIssueComments')->willReturn([]);
		$github->expects($this->once())->method('addIssueComment')->with('alice', 'org/repo', 7, '[Deck] Hello');

		$sync = new SyncService($maps, $items, $users, $deck, $github,
			$this->createMock(IUserManager::class), $this->createMock(IUserSession::class),
			$this->createMock(LoggerInterface::class), $this->createMock(IL10N::class), $this->createMock(ILockingProvider::class));
		$link->setDeckHash($sync->hashDeck($card));

		$result = $sync->syncBoard($map);

		$this->assertSame([], $result['errors']);
		$this->assertStringStartsWith('comments:', $link->getSyncHash());
		$this->assertLessThanOrEqual(self::HASH_COLUMN_LENGTH, strlen($link->getSyncHash()));
	}

	private function syncService(DeckService $deck): SyncService {
		return new SyncService(
			$this->createMock(BoardMapMapper::class),
			$this->createMock(ItemMapMapper::class),
			$this->createMock(UserMapMapper::class),
			$deck,
			$this->createMock(GithubProjectService::class),
			$this->createMock(IUserManager::class),
			$this->createMock(IUserSession::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(IL10N::class),
			$this->createMock(ILockingProvider::class),
		);
	}
}
