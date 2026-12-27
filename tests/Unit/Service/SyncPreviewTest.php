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
use OCA\DeckGithubSync\Service\SyncPreview;
use OCA\DeckGithubSync\Service\SyncService;
use OCA\DeckGithubSync\Service\SyncState;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SyncPreviewTest extends TestCase {
	public static function conflicts(): array {
		return [
			['deck', 1, 'push'],
			['github', 100, 'pull'],
			['newest', 1, 'pull'],
			['newest', 100, 'push'],
		];
	}

	#[DataProvider('conflicts')]
	public function testPreviewAndExecutionAgreeOnConflict(string $policy, int $modified, string $action): void {
		$map = new BoardMap();
		$map->setId(1);
		$map->setUserId('alice');
		$map->setDeckBoardId(10);
		$map->setGithubProjectId('P1');
		$map->setStatusFieldId('F1');
		$map->setFieldConfig(json_encode(['_conflict' => $policy]));
		$card = ['id' => 20, 'title' => 'Local', 'description' => '', 'stackId' => 30, 'lastModified' => $modified];
		$item = ['id' => 'I1', 'updatedAt' => '@50', 'content' => ['__typename' => 'DraftIssue', 'id' => 'D1', 'title' => 'Remote', 'body' => '']];
		$link = new ItemMap();
		$link->setDeckCardId(20);
		$link->setGithubItemId('I1');
		$link->setDeckHash('before');
		$link->setGithubHash('before');

		$links = $this->createMock(ItemMapMapper::class);
		$links->method('findByMap')->willReturn([$link]);
		$links->expects($this->once())->method('update');
		$deck = $this->createMock(DeckService::class);
		$deck->method('getCards')->willReturn([$card]);
		$deck->method('getStacks')->willReturn([['id' => 30, 'title' => 'Open']]);
		$deck->expects($this->exactly((int)($action === 'pull')))->method('updateCard')->with('alice', 20, ['title' => 'Remote']);
		$github = $this->createMock(GithubProjectService::class);
		$github->method('getFields')->willReturn(['statusFieldId' => 'F1', 'options' => ['Open' => 'O1']]);
		$github->method('listItems')->willReturn(['items' => [$item], 'hasNext' => false]);
		$github->expects($this->once())->method('ensureDateFields')->willReturn(['startDateFieldId' => '', 'dateFieldId' => '']);
		$github->expects($this->once())->method('ensureStatusOptions')->willReturn([]);
		$github->expects($this->exactly((int)($action === 'push')))->method('updateDraft')->with('alice', 'I1', 'D1', 'Local', '');
		$sync = new SyncService($this->createMock(BoardMapMapper::class), $links, $this->createStub(UserMapMapper::class),
			$deck, $github, $this->createStub(IUserManager::class), $this->createStub(IUserSession::class),
			$this->createStub(LoggerInterface::class), $this->createStub(IL10N::class), $this->createStub(ILockingProvider::class));
		$this->assertSame([['action' => $action, 'title' => 'Local', 'conflict' => true]], $sync->preview($map)['changes']);
		$this->assertSame('before', $link->getDeckHash());
		$result = $sync->syncBoard($map);
		$this->assertSame([], $result['errors']);
		$this->assertSame((int)($action === 'push'), $result['deck_to_github']);
		$this->assertSame((int)($action === 'pull'), $result['github_to_deck']);
		$item['content']['__typename'] = 'PullRequest';
		$this->assertSame('github', SyncState::winner($map, $link, $card, $item));
	}

	public function testPaginationAndMatchingDoNotCreateOrLinkItems(): void {
		$map = new BoardMap();
		$map->setId(1);
		$map->setGithubRepository('org/repo');
		$deck = $this->createMock(DeckService::class);
		$deck->method('getCards')->willReturn([['id' => 1, 'title' => 'Same'], ['id' => 2, 'title' => 'New']]);
		$deck->expects($this->never())->method('createStack');
		$deck->expects($this->never())->method('createCard');
		$links = $this->createMock(ItemMapMapper::class);
		$links->expects($this->never())->method('insert');
		$github = $this->createMock(GithubProjectService::class);
		$github->expects($this->never())->method('addDraft');
		$github->expects($this->never())->method('convertDraftToIssue');
		$github->expects($this->exactly(2))->method('listItems')->willReturn(
			['items' => [['id' => 'A', 'content' => ['__typename' => 'Issue', 'title' => 'Other']]], 'hasNext' => true, 'cursor' => 'next'],
			['items' => [['id' => 'B', 'content' => ['__typename' => 'Issue', 'title' => ' SAME ']], ['id' => 'C', 'content' => null]], 'hasNext' => false],
		);
		$preview = (new SyncPreview($deck, $github, $links))->build($map);
		$this->assertSame(['stack', 'link', 'issue', 'card'], array_column($preview['changes'], 'action'));
	}
}
