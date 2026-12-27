<?php

declare(strict_types=1);

namespace OCA\DeckGithubSync\Tests\Unit\Service;

use OCA\DeckGithubSync\Db\BoardMap;
use OCA\DeckGithubSync\Db\BoardMapMapper;
use OCA\DeckGithubSync\Db\ItemMap;
use OCA\DeckGithubSync\Db\ItemMapMapper;
use OCA\DeckGithubSync\Db\UserMap;
use OCA\DeckGithubSync\Db\UserMapMapper;
use OCA\DeckGithubSync\Service\DeckService;
use OCA\DeckGithubSync\Service\GithubProjectService;
use OCA\DeckGithubSync\Service\SyncService;
use OCA\DeckGithubSync\Service\SyncState;
use OCP\IL10N;
use OCP\Lock\ILockingProvider;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SyncReliabilityTest extends TestCase {
	public function testGithubIssueCreatesDeckListCardCommentAndDoneState(): void {
		$map = new BoardMap();
		$map->setId(1);
		$map->setUserId('alice');
		$map->setDeckBoardId(10);
		$map->setGithubProjectId('P1');
		$map->setDirection(BoardMap::DIR_TO_DECK);
		$map->setFieldConfig('{}');
		$map->setStatusFieldId('F1');
		(new \ReflectionProperty(BoardMap::class, 'dateFieldId'))->setValue($map, null);
		$boardMaps = $this->createMock(BoardMapMapper::class);
		$itemMaps = $this->createMock(ItemMapMapper::class);
		$itemMaps->method('findByMap')->willReturn([]);
		$itemMaps->method('findByDeckCard')->willReturn(null);
		$itemMaps->method('findByGithubItem')->willReturn(null);
		$itemMaps->expects($this->once())->method('insert');
		$userMaps = $this->createMock(UserMapMapper::class);
		$userMaps->method('findByMap')->willReturn([]);
		$deck = $this->createMock(DeckService::class);
		$deck->method('getCards')->willReturn([]);
		$deck->method('getStacks')->willReturn([['id' => 30, 'title' => 'To do']]);
		$deck->expects($this->once())->method('createStack')->with('alice', 10, 'In Progress')->willReturn(31);
		$deck->expects($this->once())->method('createCard')->with('alice', 31, 'GitHub issue', 'Description', null, null)->willReturn(20);
		$deck->expects($this->once())->method('setDone')->with('alice', 20, true);
		$deck->expects($this->once())->method('syncLabels')->with('alice', 10, 20, ['bug'], true);
		$deck->method('getComments')->willReturn([]);
		$deck->expects($this->once())->method('addComment')->with('alice', 20, '[GitHub bob] Hello');
		$github = $this->createMock(GithubProjectService::class);
		$github->method('getFields')->willReturn([
			'statusFieldId' => 'F1', 'dateFieldId' => '', 'startDateFieldId' => '',
			'options' => ['To do' => 'O1', 'In Progress' => 'O2'],
		]);
		$github->method('listItems')->willReturn(['items' => [[
			'id' => 'I1', 'updatedAt' => '2026-09-22T12:00:00Z',
			'content' => ['__typename' => 'Issue', 'id' => 'ISSUE1', 'number' => 7,
				'title' => 'GitHub issue', 'body' => 'Description', 'closed' => true,
				'repository' => ['nameWithOwner' => 'org/repo'],
				'labels' => ['nodes' => [['name' => 'bug']]], 'assignees' => ['nodes' => []]],
			'fieldValues' => ['nodes' => [[
				'__typename' => 'ProjectV2ItemFieldSingleSelectValue', 'name' => 'In Progress',
				'field' => ['id' => 'F1', 'name' => 'Status'],
			]]],
		]], 'hasNext' => false, 'cursor' => null]);
		$github->method('getIssueComments')->willReturn([['id' => 99, 'body' => 'Hello', 'user' => 'bob', 'created_at' => '']]);
		$sync = new SyncService($boardMaps, $itemMaps, $userMaps, $deck, $github,
			$this->createMock(IUserManager::class), $this->createMock(IUserSession::class), $this->createMock(LoggerInterface::class), $this->createMock(IL10N::class), $this->createMock(ILockingProvider::class));
		$result = $sync->syncBoard($map);
		$this->assertSame([], $result['errors']);
		$this->assertSame(1, $result['github_to_deck']);
	}

	public function testNewDeckCardBecomesIssueWithLabelsStatusAndClosedState(): void {
		$map = new BoardMap();
		$map->setId(1);
		$map->setUserId('alice');
		$map->setDeckBoardId(10);
		$map->setGithubProjectId('P1');
		$map->setGithubRepository('org/repo');
		$map->setDirection(BoardMap::DIR_TO_GITHUB);
		$map->setFieldConfig('{}');
		$map->setStatusFieldId('F1');
		$boardMaps = $this->createMock(BoardMapMapper::class);
		$itemMaps = $this->createMock(ItemMapMapper::class);
		$itemMaps->method('findByMap')->willReturn([]);
		$itemMaps->method('findByDeckCard')->willReturn(null);
		$itemMaps->method('findByGithubItem')->willReturn(null);
		$itemMaps->expects($this->once())->method('insert');
		$userMaps = $this->createMock(UserMapMapper::class);
		$userMaps->method('findByMap')->willReturn([]);
		$deck = $this->createMock(DeckService::class);
		$deck->method('getCards')->willReturn([[
			'id' => 20, 'title' => 'A card', 'description' => 'Body', 'stackId' => 30,
			'duedate' => null, 'startdate' => null, 'done' => true,
			'labels' => ['bug'], 'assignedUsers' => [], 'lastModified' => 1,
		]]);
		$deck->method('getStacks')->willReturn([['id' => 30, 'title' => 'To do']]);
		$github = $this->createMock(GithubProjectService::class);
		$github->method('getFields')->willReturn(['statusFieldId' => 'F1', 'dateFieldId' => '', 'startDateFieldId' => '', 'options' => ['To do' => 'O1']]);
		$github->method('ensureStatusOptions')->willReturn(['to do' => 'O1']);
		$github->method('ensureDateFields')->willReturn(['startDateFieldId' => 'S1', 'dateFieldId' => 'D1']);
		$github->method('listItems')->willReturn(['items' => [], 'hasNext' => false, 'cursor' => null]);
		$github->method('addDraft')->willReturn('I1');
		$github->expects($this->once())->method('convertDraftToIssue')->with('alice', 'I1', 'org/repo')->willReturn([
			'id' => 'I1', 'content' => [
				'__typename' => 'Issue', 'id' => 'ISSUE1', 'number' => 7,
				'title' => 'A card', 'body' => 'Body', 'closed' => false,
				'repository' => ['nameWithOwner' => 'org/repo'], 'labels' => ['nodes' => []],
			], 'fieldValues' => ['nodes' => []],
		]);
		$github->expects($this->once())->method('updateIssueRest')->with('alice', 'org/repo', 7, ['state' => 'closed']);
		$github->expects($this->once())->method('setIssueLabels')->with('alice', 'org/repo', 7, ['bug']);
		$github->expects($this->once())->method('setStatus')->with('alice', 'P1', 'I1', 'F1', 'O1');
		$sync = new SyncService($boardMaps, $itemMaps, $userMaps, $deck, $github,
			$this->createMock(IUserManager::class), $this->createMock(IUserSession::class), $this->createMock(LoggerInterface::class), $this->createMock(IL10N::class), $this->createMock(ILockingProvider::class));
		$result = $sync->syncBoard($map);
		$this->assertSame([], $result['errors']);
		$this->assertSame(1, $result['deck_to_github']);
	}

	public function testPendingDraftRetriesStatusWithoutCreatingAnotherDraft(): void {
		$map = new BoardMap();
		$map->setId(1);
		$map->setUserId('alice');
		$map->setDeckBoardId(10);
		$map->setGithubProjectId('P1');
		$map->setDirection(BoardMap::DIR_BOTH);
		$map->setFieldConfig('{}');
		$map->setStatusFieldId('F1');
		(new \ReflectionProperty(BoardMap::class, 'dateFieldId'))->setValue($map, null);
		$link = new ItemMap();
		$link->setMapId(1);
		$link->setDeckCardId(20);
		$link->setGithubItemId('I1');
		$link->setSyncHash('pending_draft');
		$link->setDeckHash('');
		$link->setGithubHash('');
		$boardMaps = $this->createMock(BoardMapMapper::class);
		$itemMaps = $this->createMock(ItemMapMapper::class);
		$itemMaps->method('findByMap')->willReturn([$link]);
		$itemMaps->expects($this->once())->method('update')->with($link);
		$userMaps = $this->createMock(UserMapMapper::class);
		$userMaps->method('findByMap')->willReturn([]);
		$deck = $this->createMock(DeckService::class);
		$deck->method('getCards')->willReturn([[
			'id' => 20, 'title' => 'A card', 'description' => 'Body', 'stackId' => 30,
			'duedate' => null, 'labels' => [], 'assignedUsers' => [], 'lastModified' => 1,
		]]);
		$deck->method('getStacks')->willReturn([['id' => 30, 'title' => 'To do']]);
		$github = $this->createMock(GithubProjectService::class);
		$github->method('getFields')->willReturn(['statusFieldId' => 'F1', 'dateFieldId' => '', 'options' => ['To do' => 'O1']]);
		$github->method('ensureStatusOptions')->willReturn(['to do' => 'O1']);
		$github->method('ensureDateFields')->willReturn(['startDateFieldId' => 'S1', 'dateFieldId' => 'D1']);
		$github->method('listItems')->willReturn(['items' => [[
			'id' => 'I1', 'updatedAt' => '2026-09-22T12:00:00Z',
			'content' => ['__typename' => 'DraftIssue', 'id' => 'D1', 'title' => 'A card', 'body' => 'Body'],
			'fieldValues' => ['nodes' => []],
		]], 'hasNext' => false, 'cursor' => null]);
		$github->expects($this->never())->method('addDraft');
		$github->expects($this->once())->method('setStatus')->with('alice', 'P1', 'I1', 'F1', 'O1');
		$sync = new SyncService($boardMaps, $itemMaps, $userMaps, $deck, $github,
			$this->createMock(IUserManager::class), $this->createMock(IUserSession::class), $this->createMock(LoggerInterface::class), $this->createMock(IL10N::class), $this->createMock(ILockingProvider::class));
		$result = $sync->syncBoard($map);
		$this->assertSame([], $result['errors']);
		$this->assertSame(1, $result['deck_to_github']);
		$this->assertSame('', $link->getSyncHash());
	}

	public function testNewDraftIsLinkedBeforeOptionalStatusUpdateFails(): void {
		$map = new BoardMap();
		$map->setId(1);
		$map->setUserId('alice');
		$map->setDeckBoardId(10);
		$map->setGithubProjectId('P1');
		$map->setDirection(BoardMap::DIR_TO_GITHUB);
		$map->setFieldConfig('{}');
		$map->setStatusFieldId('F1');
		$map->setDateFieldId('');

		$boardMaps = $this->createMock(BoardMapMapper::class);
		$itemMaps = $this->createMock(ItemMapMapper::class);
		$itemMaps->method('findByMap')->willReturn([]);
		$itemMaps->method('findByDeckCard')->willReturn(null);
		$itemMaps->method('findByGithubItem')->willReturn(null);
		$linked = null;
		$itemMaps->expects($this->once())->method('insert')->willReturnCallback(static function (ItemMap $item) use (&$linked): ItemMap {
			$linked = $item;
			return $item;
		});
		$itemMaps->expects($this->never())->method('update');
		$userMaps = $this->createMock(UserMapMapper::class);
		$userMaps->method('findByMap')->willReturn([]);

		$deck = $this->createMock(DeckService::class);
		$deck->method('getCards')->willReturn([[
			'id' => 20, 'title' => 'A card', 'description' => 'Body', 'stackId' => 30,
			'duedate' => null, 'labels' => [], 'assignedUsers' => [], 'lastModified' => 1,
		]]);
		$deck->method('getStacks')->willReturn([['id' => 30, 'title' => 'To do']]);

		$github = $this->createMock(GithubProjectService::class);
		$github->method('getFields')->willReturn(['statusFieldId' => 'F1', 'dateFieldId' => '', 'options' => ['To do' => 'O1']]);
		$github->method('ensureStatusOptions')->willReturn(['to do' => 'O1']);
		$github->method('ensureDateFields')->willReturn(['startDateFieldId' => 'S1', 'dateFieldId' => 'D1']);
		$github->method('listItems')->willReturn(['items' => [], 'hasNext' => false, 'cursor' => null]);
		$github->method('addDraft')->willReturn('I1');
		$github->expects($this->once())->method('setStatus')->willReturnCallback(static function () use (&$linked): void {
			self::assertInstanceOf(ItemMap::class, $linked);
			self::assertSame('I1', $linked->getGithubItemId());
			self::assertSame('pending_draft', $linked->getSyncHash());
			throw new \RuntimeException('status update failed');
		});

		$sync = new SyncService($boardMaps, $itemMaps, $userMaps, $deck, $github,
			$this->createMock(IUserManager::class), $this->createMock(IUserSession::class), $this->createMock(LoggerInterface::class), $this->createMock(IL10N::class), $this->createMock(ILockingProvider::class));
		$result = $sync->syncBoard($map);
		$this->assertCount(1, $result['errors']);
		$this->assertSame(0, $result['deck_to_github']);
	}

	public function testExistingStatusOptionsRemainUsableAndCorrectedDueFieldIsSaved(): void {
		$map = new BoardMap();
		$map->setId(1);
		$map->setUserId('alice');
		$map->setDeckBoardId(10);
		$map->setGithubProjectId('P1');
		$map->setDirection(BoardMap::DIR_TO_GITHUB);
		$map->setStatusFieldId('F1');
		$map->setDateFieldId('START');
		$map->setStartFieldId('START');
		$maps = $this->createMock(BoardMapMapper::class);
		$maps->expects($this->once())->method('update')->with($map);
		$items = $this->createMock(ItemMapMapper::class);
		$items->method('findByMap')->willReturn([]);
		$items->method('findByDeckCard')->willReturn(null);
		$items->method('findByGithubItem')->willReturn(null);
		$deck = $this->createMock(DeckService::class);
		$deck->method('getCards')->willReturn([[
			'id' => 20, 'title' => 'A card', 'description' => '', 'stackId' => 30,
			'duedate' => null, 'startdate' => null, 'labels' => [], 'assignedUsers' => [],
		]]);
		$deck->method('getStacks')->willReturn([['id' => 30, 'title' => 'To do']]);
		$github = $this->createMock(GithubProjectService::class);
		$github->method('getFields')->willReturn([
			'fields' => [['id' => 'F1'], ['id' => 'START'], ['id' => 'DUE']],
			'statusFieldId' => 'F1', 'startDateFieldId' => 'START', 'dateFieldId' => 'DUE',
			'options' => ['To do' => 'O1'],
		]);
		$github->method('ensureDateFields')->willReturn(['startDateFieldId' => 'START', 'dateFieldId' => 'DUE']);
		$github->method('ensureStatusOptions')->willThrowException(new \RuntimeException('cannot add options'));
		$github->method('listItems')->willReturn(['items' => [], 'hasNext' => false, 'cursor' => null]);
		$github->method('addDraft')->willReturn('I1');
		$github->expects($this->once())->method('setStatus')->with('alice', 'P1', 'I1', 'F1', 'O1');
		$sync = new SyncService($maps, $items, $this->createMock(UserMapMapper::class), $deck, $github,
			$this->createMock(IUserManager::class), $this->createMock(IUserSession::class), $this->createMock(LoggerInterface::class), $this->createMock(IL10N::class), $this->createMock(ILockingProvider::class));
		$result = $sync->syncBoard($map);
		$this->assertSame([], $result['errors']);
		$this->assertSame('DUE', $map->getDateFieldId());
	}

	public function testChangedGithubFieldIdForcesFullProjectScan(): void {
		$map = new BoardMap();
		$map->setId(1);
		$map->setUserId('alice');
		$map->setDeckBoardId(10);
		$map->setGithubProjectId('P1');
		$map->setDirection(BoardMap::DIR_TO_GITHUB);
		$map->setFieldConfig('{"title":"off","description":"off","status":"off","done":"off","labels":"off","assignees":"off","due":"off","start":"off","comments":"off"}');
		$map->setStatusFieldId('F_OLD');
		$map->setDateFieldId('DUE');
		$map->setStartFieldId('START');
		$map->setLastSync((int)strtotime(gmdate('Y-m-d') . ' 00:00:00 UTC'));

		$link = new ItemMap();
		$link->setMapId(1);
		$link->setDeckCardId(20);
		$link->setGithubItemId('I1');
		$link->setContentType('DraftIssue');
		$link->setDeckHash('old-deck-hash');
		$link->setGithubHash('old-github-hash');

		$maps = $this->createMock(BoardMapMapper::class);
		$maps->expects($this->once())->method('update')->with($map);
		$items = $this->createMock(ItemMapMapper::class);
		$items->method('findByMap')->willReturn([$link]);
		$items->expects($this->once())->method('update')->with($link);
		$users = $this->createMock(UserMapMapper::class);
		$users->method('findByMap')->willReturn([]);
		$deck = $this->createMock(DeckService::class);
		$deck->method('getCards')->willReturn([[
			'id' => 20, 'title' => 'A card', 'description' => 'Body', 'stackId' => 30,
			'duedate' => null, 'startdate' => null, 'labels' => [], 'assignedUsers' => [],
		]]);
		$deck->method('getStacks')->willReturn([['id' => 30, 'title' => 'To do']]);
		$github = $this->createMock(GithubProjectService::class);
		$github->method('getFields')->willReturn([
			'fields' => [['id' => 'F_NEW'], ['id' => 'DUE'], ['id' => 'START']],
			'statusFieldId' => 'F_NEW', 'dateFieldId' => 'DUE', 'startDateFieldId' => 'START',
			'options' => ['To do' => 'O1'],
		]);
		$github->method('ensureDateFields')->willReturn(['dateFieldId' => 'DUE', 'startDateFieldId' => 'START']);
		$github->method('ensureStatusOptions')->willReturn(['to do' => 'O1']);
		$github->expects($this->once())->method('listItems')->with('alice', 'P1', null, null)->willReturn([
			'items' => [['id' => 'I1', 'content' => ['__typename' => 'DraftIssue', 'title' => 'A card', 'body' => 'Body']]],
			'hasNext' => false,
			'cursor' => null,
		]);

		$sync = new SyncService($maps, $items, $users, $deck, $github,
			$this->createMock(IUserManager::class), $this->createMock(IUserSession::class), $this->createMock(LoggerInterface::class), $this->createMock(IL10N::class), $this->createMock(ILockingProvider::class));
		$result = $sync->syncBoard($map);

		$this->assertSame([], $result['errors']);
		$this->assertSame(1, $result['deck_to_github']);
		$this->assertSame('F_NEW', $map->getStatusFieldId());
	}

	public function testGithubItemWithRedactedContentIsSkipped(): void {
		$map = new BoardMap();
		$map->setId(1);
		$map->setUserId('alice');
		$map->setDeckBoardId(10);
		$map->setGithubProjectId('P1');
		$map->setDirection(BoardMap::DIR_TO_DECK);
		$map->setFieldConfig('{}');
		$map->setStatusFieldId('F1');
		$boardMaps = $this->createMock(BoardMapMapper::class);
		$itemMaps = $this->createMock(ItemMapMapper::class);
		$itemMaps->method('findByMap')->willReturn([]);
		$itemMaps->method('findByGithubItem')->willReturn(null);
		$itemMaps->expects($this->never())->method('insert');
		$userMaps = $this->createMock(UserMapMapper::class);
		$userMaps->method('findByMap')->willReturn([]);
		$deck = $this->createMock(DeckService::class);
		$deck->method('getCards')->willReturn([]);
		$deck->method('getStacks')->willReturn([['id' => 30, 'title' => 'To do']]);
		$deck->expects($this->never())->method('createCard');
		$github = $this->createMock(GithubProjectService::class);
		$github->method('getFields')->willReturn([
			'statusFieldId' => 'F1', 'dateFieldId' => '', 'startDateFieldId' => '',
			'options' => ['To do' => 'O1'],
		]);
		$github->method('listItems')->willReturn(['items' => [[
			'id' => 'I1', 'updatedAt' => '2026-09-22T12:00:00Z', 'content' => null,
		]], 'hasNext' => false, 'cursor' => null]);
		$sync = new SyncService($boardMaps, $itemMaps, $userMaps, $deck, $github,
			$this->createMock(IUserManager::class), $this->createMock(IUserSession::class), $this->createMock(LoggerInterface::class), $this->createMock(IL10N::class), $this->createMock(ILockingProvider::class));

		$result = $sync->syncBoard($map);

		$this->assertSame([], $result['errors']);
		$this->assertSame([], $result['warnings']);
		$this->assertSame(0, $result['github_to_deck']);
	}

	public function testCommentFailureWarnsAndRetriesOnNextSync(): void {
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
		$maps->expects($this->exactly(2))->method('update')->with($map);
		$items = $this->createMock(ItemMapMapper::class);
		$items->method('findByMap')->with(1)->willReturn([$link]);
		$items->expects($this->once())->method('update')->with($link);
		$users = $this->createMock(UserMapMapper::class);
		$users->method('findByMap')->willReturn([]);
		$deck = $this->createMock(DeckService::class);
		$deck->method('getCards')->willReturn([$card]);
		$deck->method('getStacks')->willReturn([['id' => 30, 'title' => 'To do']]);
		$deck->method('getComments')->with(20)->willReturn(['Deck comment']);
		$github = $this->createMock(GithubProjectService::class);
		$github->method('getFields')->willReturn([
			'fields' => [], 'statusFieldId' => 'F1', 'dateFieldId' => '',
			'startDateFieldId' => '', 'options' => [],
		]);
		$github->method('ensureDateFields')->willReturn(['startDateFieldId' => '', 'dateFieldId' => '']);
		$github->method('ensureStatusOptions')->willReturn([]);
		$github->expects($this->exactly(2))->method('listItems')->with('alice', 'P1', null, null)->willReturn(['items' => [[
			'id' => 'I1', 'updatedAt' => '2026-09-22T12:00:00Z',
			'content' => [
				'__typename' => 'Issue', 'id' => 'ISSUE1', 'number' => 7,
				'title' => 'Card', 'body' => 'Body', 'closed' => false,
				'repository' => ['nameWithOwner' => 'org/repo'],
				'labels' => ['nodes' => []], 'assignees' => ['nodes' => []],
			],
			'fieldValues' => ['nodes' => []],
		]], 'hasNext' => false, 'cursor' => null]);
		$attempt = 0;
		$github->method('getIssueComments')->willReturnCallback(static function () use (&$attempt): array {
			if (++$attempt === 1) {
				throw new \RuntimeException('comments api down');
			}
			return [];
		});
		$github->expects($this->once())->method('addIssueComment')->with('alice', 'org/repo', 7, '[Deck] Deck comment');
		$sync = new SyncService($maps, $items, $users, $deck, $github,
			$this->createMock(IUserManager::class), $this->createMock(IUserSession::class),
			$this->createMock(LoggerInterface::class), $this->createMock(IL10N::class), $this->createMock(ILockingProvider::class));
		$link->setDeckHash(SyncState::hashDeck($card));

		$result = $sync->syncBoard($map);

		$this->assertSame([], $result['errors']);
		$this->assertNotSame([], $result['warnings']);
		$this->assertSame(0, $result['deck_to_github']);
		$this->assertSame('', $link->getSyncHash());

		$retry = $sync->syncBoard($map);
		$this->assertSame([], $retry['errors']);
		$this->assertSame([], $retry['warnings']);
		$this->assertStringStartsWith('comments:', $link->getSyncHash());
	}

	public function testFailedLabelSyncIsNotRecordedInNewCardDeckHash(): void {
		$map = new BoardMap();
		$map->setId(1);
		$map->setUserId('alice');
		$map->setDeckBoardId(10);
		$map->setGithubProjectId('P1');
		$map->setDirection(BoardMap::DIR_TO_DECK);
		$map->setFieldConfig('{}');
		$map->setStatusFieldId('F1');
		$boardMaps = $this->createMock(BoardMapMapper::class);
		$itemMaps = $this->createMock(ItemMapMapper::class);
		$itemMaps->method('findByMap')->willReturn([]);
		$itemMaps->method('findByDeckCard')->willReturn(null);
		$itemMaps->method('findByGithubItem')->willReturn(null);
		$inserted = null;
		$itemMaps->expects($this->once())->method('insert')->willReturnCallback(static function (ItemMap $link) use (&$inserted): ItemMap {
			$inserted = $link;
			return $link;
		});
		$userMaps = $this->createMock(UserMapMapper::class);
		$userMaps->method('findByMap')->willReturn([]);
		$deck = $this->createMock(DeckService::class);
		$deck->method('getCards')->willReturn([]);
		$deck->method('getStacks')->willReturn([['id' => 30, 'title' => 'To do']]);
		$deck->expects($this->once())->method('createStack')->with('alice', 10, 'In Progress')->willReturn(31);
		$deck->expects($this->once())->method('createCard')->with('alice', 31, 'GitHub issue', 'Description', null, null)->willReturn(20);
		$deck->expects($this->once())->method('setDone')->with('alice', 20, true);
		$deck->method('syncLabels')->willThrowException(new \RuntimeException('deck denied'));
		$deck->method('getComments')->willReturn([]);
		$github = $this->createMock(GithubProjectService::class);
		$github->method('getFields')->willReturn([
			'statusFieldId' => 'F1', 'dateFieldId' => '', 'startDateFieldId' => '',
			'options' => ['To do' => 'O1', 'In Progress' => 'O2'],
		]);
		$github->method('listItems')->willReturn(['items' => [[
			'id' => 'I1', 'updatedAt' => '2026-09-22T12:00:00Z',
			'content' => ['__typename' => 'Issue', 'id' => 'ISSUE1', 'number' => 7,
				'title' => 'GitHub issue', 'body' => 'Description', 'closed' => true,
				'repository' => ['nameWithOwner' => 'org/repo'],
				'labels' => ['nodes' => [['name' => 'bug']]], 'assignees' => ['nodes' => []]],
			'fieldValues' => ['nodes' => [[
				'__typename' => 'ProjectV2ItemFieldSingleSelectValue', 'name' => 'In Progress',
				'field' => ['id' => 'F1', 'name' => 'Status'],
			]]],
		]], 'hasNext' => false, 'cursor' => null]);
		$github->method('getIssueComments')->willReturn([]);
		$sync = new SyncService($boardMaps, $itemMaps, $userMaps, $deck, $github,
			$this->createMock(IUserManager::class), $this->createMock(IUserSession::class), $this->createMock(LoggerInterface::class), $this->createMock(IL10N::class), $this->createMock(ILockingProvider::class));

		$result = $sync->syncBoard($map);

		$this->assertSame([], $result['errors']);
		$this->assertNotSame([], $result['warnings']);
		$this->assertInstanceOf(ItemMap::class, $inserted);
		$this->assertSame(SyncState::hashDeck([
			'title' => 'GitHub issue', 'description' => 'Description', 'stackId' => 31,
			'duedate' => null, 'startdate' => null, 'done' => true,
			'labels' => [], 'assignedUsers' => [],
		]), $inserted->getDeckHash());
	}

	public function testFailedAssigneeSyncIsReportedAsWarningAndNotRecordedInDeckHash(): void {
		$map = new BoardMap();
		$map->setId(1);
		$map->setUserId('alice');
		$map->setDeckBoardId(10);
		$map->setGithubProjectId('P1');
		$map->setDirection(BoardMap::DIR_TO_DECK);
		$map->setFieldConfig('{}');
		$map->setStatusFieldId('F1');
		$boardMaps = $this->createMock(BoardMapMapper::class);
		$itemMaps = $this->createMock(ItemMapMapper::class);
		$itemMaps->method('findByMap')->willReturn([]);
		$itemMaps->method('findByDeckCard')->willReturn(null);
		$itemMaps->method('findByGithubItem')->willReturn(null);
		$inserted = null;
		$itemMaps->expects($this->once())->method('insert')->willReturnCallback(static function (ItemMap $link) use (&$inserted): ItemMap {
			$inserted = $link;
			return $link;
		});
		$alice = new UserMap();
		$alice->setMapId(1);
		$alice->setGithubLogin('alice-gh');
		$alice->setDeckUid('alice');
		$bob = new UserMap();
		$bob->setMapId(1);
		$bob->setGithubLogin('bob-gh');
		$bob->setDeckUid('bob');
		$userMaps = $this->createMock(UserMapMapper::class);
		$userMaps->method('findByMap')->willReturn([$alice, $bob]);
		$deck = $this->createMock(DeckService::class);
		$deck->method('getCards')->willReturn([]);
		$deck->method('getStacks')->willReturn([['id' => 30, 'title' => 'To do']]);
		$deck->expects($this->once())->method('createStack')->with('alice', 10, 'In Progress')->willReturn(31);
		$deck->expects($this->once())->method('createCard')->with('alice', 31, 'GitHub issue', 'Description', null, null)->willReturn(20);
		$deck->expects($this->once())->method('setDone')->with('alice', 20, true);
		$deck->expects($this->once())->method('syncAssignees')->with('alice', 20, ['alice', 'bob'], ['alice', 'bob'])
			->willReturn(['bob' => 'The user is not part of the board']);
		$deck->method('getComments')->willReturn([]);
		$github = $this->createMock(GithubProjectService::class);
		$github->method('getFields')->willReturn([
			'statusFieldId' => 'F1', 'dateFieldId' => '', 'startDateFieldId' => '',
			'options' => ['To do' => 'O1', 'In Progress' => 'O2'],
		]);
		$github->method('listItems')->willReturn(['items' => [[
			'id' => 'I1', 'updatedAt' => '2026-09-22T12:00:00Z',
			'content' => ['__typename' => 'Issue', 'id' => 'ISSUE1', 'number' => 7,
				'title' => 'GitHub issue', 'body' => 'Description', 'closed' => true,
				'repository' => ['nameWithOwner' => 'org/repo'],
				'labels' => ['nodes' => []], 'assignees' => ['nodes' => [['login' => 'alice-gh'], ['login' => 'bob-gh']]]],
			'fieldValues' => ['nodes' => [[
				'__typename' => 'ProjectV2ItemFieldSingleSelectValue', 'name' => 'In Progress',
				'field' => ['id' => 'F1', 'name' => 'Status'],
			]]],
		]], 'hasNext' => false, 'cursor' => null]);
		$github->method('getIssueComments')->willReturn([]);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $params = []): string => $params === [] ? $text : vsprintf($text, $params));
		$sync = new SyncService($boardMaps, $itemMaps, $userMaps, $deck, $github,
			$this->createMock(IUserManager::class), $this->createMock(IUserSession::class), $this->createMock(LoggerInterface::class), $l10n, $this->createMock(ILockingProvider::class));

		$result = $sync->syncBoard($map);

		$this->assertSame([], $result['errors']);
		$this->assertNotSame([], $result['warnings']);
		$warnings = implode("\n", $result['warnings']);
		$this->assertStringContainsString('bob', $warnings);
		$this->assertStringContainsString('The user is not part of the board', $warnings);
		$this->assertInstanceOf(ItemMap::class, $inserted);
		$this->assertSame(SyncState::hashDeck([
			'title' => 'GitHub issue', 'description' => 'Description', 'stackId' => 31,
			'duedate' => null, 'startdate' => null, 'done' => true,
			'labels' => [], 'assignedUsers' => ['alice'],
		]), $inserted->getDeckHash());
	}

	public function testPartialAssigneeFailureOnExistingCardDoesNotOverwriteGithubOnNextRun(): void {
		$map = new BoardMap();
		$map->setId(1);
		$map->setUserId('alice');
		$map->setDeckBoardId(10);
		$map->setGithubProjectId('P1');
		$map->setDirection(BoardMap::DIR_BOTH);
		$map->setFieldConfig('{}');
		$map->setStatusFieldId('F1');

		$cardOld = [
			'id' => 20, 'title' => 'Old title', 'description' => 'Body', 'stackId' => 30,
			'duedate' => null, 'startdate' => null, 'done' => false,
			'labels' => [], 'assignedUsers' => ['alice'], 'lastModified' => 1,
		];
		$cardNew = ['title' => 'New title'] + $cardOld;
		$item = [
			'id' => 'I1', 'updatedAt' => '2026-09-22T12:00:00Z',
			'content' => ['__typename' => 'Issue', 'id' => 'ISSUE1', 'number' => 7,
				'title' => 'New title', 'body' => 'Body', 'closed' => false,
				'repository' => ['nameWithOwner' => 'org/repo'],
				'labels' => ['nodes' => []], 'assignees' => ['nodes' => [['login' => 'alice-gh'], ['login' => 'bob-gh']]]],
			'fieldValues' => ['nodes' => [[
				'__typename' => 'ProjectV2ItemFieldSingleSelectValue', 'name' => 'To do',
				'field' => ['id' => 'F1', 'name' => 'Status'],
			]]],
		];
		$link = new ItemMap();
		$link->setMapId(1);
		$link->setDeckCardId(20);
		$link->setGithubItemId('I1');
		$link->setContentType('Issue');
		$link->setGithubHash('old-github-hash');
		$boardMaps = $this->createMock(BoardMapMapper::class);
		$boardMaps->expects($this->exactly(2))->method('update')->with($map);
		$itemMaps = $this->createMock(ItemMapMapper::class);
		$itemMaps->method('findByMap')->with(1)->willReturn([$link]);
		$itemMaps->expects($this->never())->method('insert');
		$alice = new UserMap();
		$alice->setMapId(1);
		$alice->setGithubLogin('alice-gh');
		$alice->setDeckUid('alice');
		$bob = new UserMap();
		$bob->setMapId(1);
		$bob->setGithubLogin('bob-gh');
		$bob->setDeckUid('bob');
		$userMaps = $this->createMock(UserMapMapper::class);
		$userMaps->method('findByMap')->willReturn([$alice, $bob]);
		$deck = $this->createMock(DeckService::class);
		$deck->method('getCards')->willReturnOnConsecutiveCalls([$cardOld], [$cardNew]);
		$deck->method('getStacks')->willReturn([['id' => 30, 'title' => 'To do']]);
		$deck->expects($this->once())->method('updateCard')->with('alice', 20, ['title' => 'New title']);
		$deck->expects($this->once())->method('syncLabels')->with('alice', 10, 20, [], true);
		$deck->expects($this->once())->method('syncAssignees')->with('alice', 20, ['alice', 'bob'], ['alice', 'bob'])
			->willReturn(['bob' => 'The user is not part of the board']);
		$deck->method('getComments')->willReturn([]);
		$github = $this->createMock(GithubProjectService::class);
		$github->method('getFields')->willReturn([
			'fields' => [['id' => 'F1']],
			'statusFieldId' => 'F1', 'dateFieldId' => '', 'startDateFieldId' => '',
			'options' => ['To do' => 'O1'],
		]);
		$github->method('ensureDateFields')->willReturn(['startDateFieldId' => '', 'dateFieldId' => '']);
		$github->method('ensureStatusOptions')->willReturn(['to do' => 'O1']);
		$github->method('listItems')->willReturn(['items' => [$item], 'hasNext' => false, 'cursor' => null]);
		$github->method('getIssueComments')->willReturn([]);
		$github->expects($this->never())->method('setIssueAssignees');
		$github->expects($this->never())->method('setIssueLabels');
		$github->expects($this->never())->method('setStatus');
		$github->expects($this->never())->method('updateIssueRest');
		$github->expects($this->never())->method('addDraft');
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $params = []): string => $params === [] ? $text : vsprintf($text, $params));
		$sync = new SyncService($boardMaps, $itemMaps, $userMaps, $deck, $github,
			$this->createMock(IUserManager::class), $this->createMock(IUserSession::class), $this->createMock(LoggerInterface::class), $l10n, $this->createMock(ILockingProvider::class));
		$link->setDeckHash(SyncState::hashDeck($cardOld));

		$first = $sync->syncBoard($map);
		$second = $sync->syncBoard($map);

		$this->assertSame([], $first['errors']);
		$this->assertStringContainsString('bob', implode("\n", $first['warnings']));
		$this->assertSame(1, $first['github_to_deck']);
		$this->assertSame([], $second['errors']);
		$this->assertSame([], $second['warnings']);
		$this->assertSame(0, $second['deck_to_github']);
		$this->assertSame(0, $second['github_to_deck']);
	}

	public function testArchivedDeckCardIsSkippedDuringSync(): void {
		$map = new BoardMap();
		$map->setId(1);
		$map->setUserId('alice');
		$map->setDeckBoardId(10);
		$map->setGithubProjectId('P1');
		$map->setDirection(BoardMap::DIR_BOTH);
		$map->setFieldConfig('{}');
		$map->setStatusFieldId('F1');
		$link = new ItemMap();
		$link->setMapId(1);
		$link->setDeckCardId(20);
		$link->setGithubItemId('I1');
		$link->setContentType('Issue');
		$link->setDeckHash('old-deck-hash');
		$link->setGithubHash('old-github-hash');
		$boardMaps = $this->createMock(BoardMapMapper::class);
		$boardMaps->expects($this->once())->method('update')->with($map);
		$itemMaps = $this->createMock(ItemMapMapper::class);
		$itemMaps->method('findByMap')->with(1)->willReturn([$link]);
		$itemMaps->expects($this->never())->method('update');
		$itemMaps->expects($this->never())->method('insert');
		$itemMaps->expects($this->never())->method('delete');
		$userMaps = $this->createMock(UserMapMapper::class);
		$userMaps->method('findByMap')->willReturn([]);
		$deck = $this->createMock(DeckService::class);
		// Archived cards are not part of the active card listing.
		$deck->method('getCards')->willReturn([]);
		$deck->method('getStacks')->willReturn([['id' => 30, 'title' => 'To do']]);
		$deck->expects($this->never())->method('createCard');
		$deck->expects($this->never())->method('updateCard');
		$deck->expects($this->never())->method('setDone');
		$deck->expects($this->never())->method('syncLabels');
		$deck->expects($this->never())->method('syncAssignees');
		$deck->expects($this->never())->method('addComment');
		$github = $this->createMock(GithubProjectService::class);
		$github->method('getFields')->willReturn([
			'fields' => [['id' => 'F1']],
			'statusFieldId' => 'F1', 'dateFieldId' => '', 'startDateFieldId' => '',
			'options' => ['To do' => 'O1'],
		]);
		$github->method('ensureDateFields')->willReturn(['startDateFieldId' => '', 'dateFieldId' => '']);
		$github->method('ensureStatusOptions')->willReturn(['to do' => 'O1']);
		$github->method('listItems')->willReturn(['items' => [[
			'id' => 'I1', 'updatedAt' => '2026-09-22T12:00:00Z',
			'content' => ['__typename' => 'Issue', 'id' => 'ISSUE1', 'number' => 7,
				'title' => 'Changed on GitHub', 'body' => 'New body', 'closed' => false,
				'repository' => ['nameWithOwner' => 'org/repo'],
				'labels' => ['nodes' => [['name' => 'bug']]], 'assignees' => ['nodes' => []]],
			'fieldValues' => ['nodes' => [[
				'__typename' => 'ProjectV2ItemFieldSingleSelectValue', 'name' => 'To do',
				'field' => ['id' => 'F1', 'name' => 'Status'],
			]]],
		]], 'hasNext' => false, 'cursor' => null]);
		$github->expects($this->never())->method('addDraft');
		$github->expects($this->never())->method('setStatus');
		$github->expects($this->never())->method('setIssueLabels');
		$github->expects($this->never())->method('updateIssueRest');
		$github->method('getIssueComments')->willReturn([]);
		$sync = new SyncService($boardMaps, $itemMaps, $userMaps, $deck, $github,
			$this->createMock(IUserManager::class), $this->createMock(IUserSession::class), $this->createMock(LoggerInterface::class), $this->createMock(IL10N::class), $this->createMock(ILockingProvider::class));

		$result = $sync->syncBoard($map);

		$this->assertSame([], $result['errors']);
		$this->assertSame([], $result['warnings']);
		$this->assertSame(0, $result['deck_to_github']);
		$this->assertSame(0, $result['github_to_deck']);
	}
}
