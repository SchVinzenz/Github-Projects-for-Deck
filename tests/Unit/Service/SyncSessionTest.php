<?php

declare(strict_types=1);

namespace OCA\DeckGithubSync\Tests\Unit\Service;

use OCA\DeckGithubSync\Db\BoardMap;
use OCA\DeckGithubSync\Db\BoardMapMapper;
use OCA\DeckGithubSync\Db\ItemMapMapper;
use OCA\DeckGithubSync\Db\UserMapMapper;
use OCA\DeckGithubSync\Service\DeckService;
use OCA\DeckGithubSync\Service\GithubProjectService;
use OCA\DeckGithubSync\Service\GithubRateLimitException;
use OCA\DeckGithubSync\Service\SyncService;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SyncSessionTest extends TestCase {
	public function testBackgroundSyncRestoresAnonymousSessionAndReleasesLock(): void {
		$alice = $this->user('alice');
		$state = new \stdClass();
		$state->user = null;
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturnCallback(static fn () => $state->user);
		$session->expects($this->once())->method('setUser')->with(null)
			->willReturnCallback(static function ($user) use ($state): void {
				$state->user = $user;
			});

		$deck = $this->createMock(DeckService::class);
		$deck->method('getCards')->willReturnCallback(static function () use ($state, $alice): array {
			$state->user = $alice;
			self::assertTrue(SyncService::isRunning());
			return [];
		});
		$deck->method('getStacks')->willReturn([]);
		$deck->method('createStack')->willReturn(31);

		$locks = $this->createMock(ILockingProvider::class);
		$locks->expects($this->once())->method('acquireLock')->with('deckgithubsync:map:1', ILockingProvider::LOCK_EXCLUSIVE);
		$locks->expects($this->once())->method('releaseLock')->with('deckgithubsync:map:1', ILockingProvider::LOCK_EXCLUSIVE);

		$map = $this->map(1);
		$sync = $this->syncService($deck, $this->githubWithEmptyResult(), $session, $locks);
		$result = $sync->syncBoard($map);

		$this->assertSame([], $result['errors']);
		$this->assertNull($state->user);
		$this->assertFalse(SyncService::isRunning());
	}

	public function testManualSyncRestoresPreviousSessionUser(): void {
		$alice = $this->user('alice');
		$bob = $this->user('bob');
		$state = new \stdClass();
		$state->user = $bob;
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturnCallback(static fn () => $state->user);
		$session->expects($this->once())->method('setUser')->with($bob)
			->willReturnCallback(static function ($user) use ($state): void {
				$state->user = $user;
			});
		$userManager = $this->createMock(IUserManager::class);
		$userManager->expects($this->once())->method('get')->with('bob')->willReturn($bob);

		$deck = $this->createMock(DeckService::class);
		$deck->method('getCards')->willReturnCallback(static function () use ($state, $alice): array {
			$state->user = $alice;
			return [];
		});
		$deck->method('getStacks')->willReturn([]);
		$deck->method('createStack')->willReturn(31);

		$sync = $this->syncService($deck, $this->githubWithEmptyResult(), $session, $this->createMock(ILockingProvider::class), $userManager);
		$result = $sync->syncBoard($this->map(1));

		$this->assertSame([], $result['errors']);
		$this->assertSame($bob, $state->user);
		$this->assertFalse(SyncService::isRunning());
	}

	public function testRateLimitedBackgroundSyncRestoresSessionAndReleasesLock(): void {
		$alice = $this->user('alice');
		$state = new \stdClass();
		$state->user = null;
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturnCallback(static fn () => $state->user);
		$session->expects($this->once())->method('setUser')->with(null)
			->willReturnCallback(static function ($user) use ($state): void {
				$state->user = $user;
			});

		$map = $this->map(1);
		$map->setDirection(BoardMap::DIR_TO_GITHUB);
		$maps = $this->createMock(BoardMapMapper::class);
		$maps->expects($this->once())->method('update')->with($map);

		$retryAt = time() + 300;
		$deck = $this->createMock(DeckService::class);
		$deck->method('getCards')->willReturnCallback(static function () use ($state, $alice): array {
			$state->user = $alice;
			return [];
		});
		$deck->method('getStacks')->willReturn([]);
		$github = $this->createMock(GithubProjectService::class);
		$github->expects($this->once())->method('getFields')->willThrowException(new GithubRateLimitException($retryAt));

		$locks = $this->createMock(ILockingProvider::class);
		$locks->expects($this->once())->method('releaseLock')->with('deckgithubsync:map:1', ILockingProvider::LOCK_EXCLUSIVE);

		$sync = new SyncService($maps, $this->createMock(ItemMapMapper::class), $this->createMock(UserMapMapper::class),
			$deck, $github, $this->createMock(IUserManager::class), $session, $this->createMock(LoggerInterface::class),
			$this->createMock(IL10N::class), $locks);
		$result = $sync->syncBoard($map);

		$this->assertCount(1, $result['errors']);
		$this->assertSame($retryAt, $result['retryAt']);
		$this->assertSame($retryAt, $map->getCooldownUntil());
		$this->assertNull($state->user);
		$this->assertFalse(SyncService::isRunning());
	}

	private function map(int $id): BoardMap {
		$map = new BoardMap();
		$map->setId($id);
		$map->setUserId('alice');
		$map->setDeckBoardId(10);
		$map->setGithubProjectId('P1');
		$map->setDirection(BoardMap::DIR_TO_DECK);
		$map->setFieldConfig('{}');
		return $map;
	}

	private function user(string $uid): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
	}

	private function githubWithEmptyResult(): GithubProjectService {
		$github = $this->createMock(GithubProjectService::class);
		$github->method('getFields')->willReturn([
			'fields' => [], 'statusFieldId' => '', 'dateFieldId' => '',
			'startDateFieldId' => '', 'options' => [],
		]);
		$github->method('listItems')->willReturn(['items' => [], 'hasNext' => false, 'cursor' => null]);
		return $github;
	}

	private function syncService(
		DeckService $deck,
		GithubProjectService $github,
		IUserSession $session,
		ILockingProvider $locks,
		?IUserManager $userManager = null,
	): SyncService {
		return new SyncService(
			$this->createMock(BoardMapMapper::class),
			$this->createMock(ItemMapMapper::class),
			$this->createMock(UserMapMapper::class),
			$deck,
			$github,
			$userManager ?? $this->createMock(IUserManager::class),
			$session,
			$this->createMock(LoggerInterface::class),
			$this->createMock(IL10N::class),
			$locks,
		);
	}
}
