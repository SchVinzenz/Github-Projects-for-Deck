<?php

declare(strict_types=1);

namespace OCA\DeckGithubSync\Tests\Integration;

use OCA\Deck\Service\BoardService;
use OCA\DeckGithubSync\Db\BoardMap;
use OCA\DeckGithubSync\Db\BoardMapMapper;
use OCA\DeckGithubSync\Db\ItemMapMapper;
use OCA\DeckGithubSync\Db\UserMapMapper;
use OCA\DeckGithubSync\Service\DeckService;
use OCA\DeckGithubSync\Service\GithubProjectService;
use OCA\DeckGithubSync\Service\SyncHistory;
use OCA\DeckGithubSync\Service\SyncService;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class DeckSyncTest extends TestCase {
	public function testRepeatedImportAndCommentExport(): void {
		$uid = getenv('DECK_SYNC_TEST_USER');
		if (!$uid) {
			$this->markTestSkipped('Set DECK_SYNC_TEST_USER on a disposable Nextcloud instance with Deck.');
		}
		$users = Server::get(IUserManager::class);
		$this->assertNotNull($users->get($uid));
		$session = Server::get(IUserSession::class);
		$previous = $session->getUser();
		$db = Server::get(IDBConnection::class);
		$db->beginTransaction();
		try {
			$deck = Server::get(DeckService::class);
			$deck->getBoards($uid);
			$board = Server::get(BoardService::class)->create('Sync test', $uid, '0082c9');
			$maps = Server::get(BoardMapMapper::class);
			$items = Server::get(ItemMapMapper::class);
			$map = new BoardMap();
			$map->setUserId($uid);
			$map->setDeckBoardId($board->getId());
			$map->setGithubOwner('example');
			$map->setGithubNumber(1);
			$map->setGithubProjectId(uniqid('test-'));
			$map->setDirection(BoardMap::DIR_TO_DECK);
			$maps->insert($map);

			$github = $this->createMock(GithubProjectService::class);
			$github->method('getFields')->willReturn(['statusFieldId' => 'F1', 'options' => ['Open' => 'O1']]);
			$github->method('ensureDateFields')->willReturn(['startDateFieldId' => '', 'dateFieldId' => '']);
			$github->method('ensureStatusOptions')->willReturn(['open' => 'O1']);
			$github->method('listItems')->willReturn(['items' => [[
				'id' => 'I1', 'updatedAt' => '2026-01-01T00:00:00Z',
				'content' => [
					'__typename' => 'Issue', 'id' => 'ISSUE1', 'number' => 7,
					'title' => 'Test issue', 'body' => 'Description', 'closed' => true,
					'repository' => ['nameWithOwner' => 'example/repo'],
					'labels' => ['nodes' => [['name' => 'bug']]], 'assignees' => ['nodes' => []],
				],
				'fieldValues' => ['nodes' => [[
					'__typename' => 'ProjectV2ItemFieldSingleSelectValue', 'name' => 'Open',
					'field' => ['id' => 'F1', 'name' => 'Status'],
				]]],
			]], 'hasNext' => false, 'cursor' => null]);
			$github->method('getIssueComments')->willReturn([['body' => 'Hello', 'user' => 'bob']]);
			$github->expects($this->once())->method('addIssueComment')->with($uid, 'example/repo', 7, '[Deck] Reply');
			$sync = new SyncService($maps, $items, Server::get(UserMapMapper::class), $deck, $github,
				$users, $session, Server::get(LoggerInterface::class), $this->createStub(IL10N::class), Server::get(ILockingProvider::class), Server::get(SyncHistory::class));

			$preview = $sync->preview($map);
			$this->assertSame(['stack', 'card'], array_column($preview['changes'], 'action'));
			$this->assertSame([], $deck->getStacks($uid, $board->getId()));
			$this->assertSame([], $items->findByMap($map->getId()));
			$this->assertSame([], $sync->history($map));
			$this->assertSame(0, $maps->findById($map->getId())->getLastSync());

			foreach ([1, 0] as $expected) {
				$result = $sync->syncBoard($maps->findById($map->getId()));
				$this->assertSame([], $result['errors']);
				$this->assertSame([], $result['warnings']);
				$this->assertSame($expected, $result['github_to_deck']);
			}
			$this->assertSame([], $sync->preview($map)['changes']);
			$this->assertSame([0, 1], array_column(Server::get(SyncService::class)->history($map), 'github_to_deck'));
			$this->assertCount(1, $items->findByMap($map->getId()));
			$cards = $deck->getCards($uid, $board->getId());
			$this->assertCount(1, $cards);
			$this->assertTrue($cards[0]['done']);
			$this->assertSame(['bug'], $cards[0]['labels']);
			$id = $cards[0]['id'];
			$this->assertSame(['[GitHub bob] Hello'], array_values($deck->getComments($id)));
			$deck->addComment($uid, $id, 'Reply');
			$map = $maps->findById($map->getId());
			$map->setDirection(BoardMap::DIR_BOTH);
			$result = $sync->syncBoard($map);
			$this->assertSame([], $result['errors']);
			$this->assertSame([], $result['warnings']);
		} finally {
			$db->rollBack();
			$session->setUser($previous);
		}
	}
}
