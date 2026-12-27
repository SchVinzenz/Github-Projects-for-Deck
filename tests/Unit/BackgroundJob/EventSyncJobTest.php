<?php

declare(strict_types=1);

namespace OCA\DeckGithubSync\Tests\Unit\BackgroundJob;

use OCA\DeckGithubSync\BackgroundJob\EventSyncJob;
use OCA\DeckGithubSync\Db\BoardMap;
use OCA\DeckGithubSync\Db\BoardMapMapper;
use OCA\DeckGithubSync\Service\SyncQueueService;
use OCA\DeckGithubSync\Service\SyncService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Lock\LockedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class EventSyncJobTest extends TestCase {
	public function testSkipsMappingRemovedAfterQueueing(): void {
		$maps = $this->createMock(BoardMapMapper::class);
		$maps->method('findById')->with(7)->willThrowException(new DoesNotExistException('missing'));
		$sync = $this->createMock(SyncService::class);
		$sync->expects($this->never())->method('syncBoard');
		$queue = $this->createMock(SyncQueueService::class);
		$queue->expects($this->never())->method('queueMap');

		$this->invokeRun($this->job($maps, $sync, $queue, $this->createMock(LoggerInterface::class)), 7);
	}

	public function testSkipsMappingDuringRateLimitCooldown(): void {
		$map = $this->map(1);
		$map->setCooldownUntil(time() + 60);
		$maps = $this->createMock(BoardMapMapper::class);
		$maps->method('findById')->with(1)->willReturn($map);
		$sync = $this->createMock(SyncService::class);
		$sync->expects($this->never())->method('syncBoard');
		$queue = $this->createMock(SyncQueueService::class);
		$queue->expects($this->never())->method('queueMap');

		$this->invokeRun($this->job($maps, $sync, $queue, $this->createMock(LoggerInterface::class)), 1);
	}

	public function testRequeuesMappingWhenSyncIsLocked(): void {
		$map = $this->map(1);
		$maps = $this->createMock(BoardMapMapper::class);
		$maps->method('findById')->with(1)->willReturn($map);
		$sync = $this->createMock(SyncService::class);
		$sync->expects($this->once())->method('syncBoard')->with($map)
			->willThrowException(new LockedException('deckgithubsync:map:1'));
		$queue = $this->createMock(SyncQueueService::class);
		$queue->expects($this->once())->method('queueMap')->with($map);

		$this->invokeRun($this->job($maps, $sync, $queue, $this->createMock(LoggerInterface::class)), 1);
	}

	public function testLogsReturnedSyncErrors(): void {
		$map = $this->map(3);
		$maps = $this->createMock(BoardMapMapper::class);
		$maps->method('findById')->with(3)->willReturn($map);
		$sync = $this->createMock(SyncService::class);
		$sync->expects($this->once())->method('syncBoard')->willReturn([
			'deck_to_github' => 0, 'github_to_deck' => 0,
			'errors' => ['github: down'], 'warnings' => [],
		]);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with('deckgithubsync event sync failed', $this->callback(
				static fn (array $context): bool => ($context['map'] ?? null) === 3 && ($context['errors'] ?? null) === ['github: down']
			));
		$queue = $this->createMock(SyncQueueService::class);
		$queue->expects($this->never())->method('queueMap');

		$this->invokeRun($this->job($maps, $sync, $queue, $logger), 3);
	}

	public function testLogsUnexpectedExceptionWithoutRequeueing(): void {
		$map = $this->map(4);
		$maps = $this->createMock(BoardMapMapper::class);
		$maps->method('findById')->with(4)->willReturn($map);
		$sync = $this->createMock(SyncService::class);
		$sync->expects($this->once())->method('syncBoard')->willThrowException(new \RuntimeException('unexpected'));
		$queue = $this->createMock(SyncQueueService::class);
		$queue->expects($this->never())->method('queueMap');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with('deckgithubsync event sync failed', $this->callback(
				static fn (array $context): bool => ($context['exception'] ?? null) instanceof \RuntimeException
			));

		$this->invokeRun($this->job($maps, $sync, $queue, $logger), 4);
	}

	private function map(int $id): BoardMap {
		$map = new BoardMap();
		$map->setId($id);
		return $map;
	}

	private function job(BoardMapMapper $maps, SyncService $sync, SyncQueueService $queue, LoggerInterface $logger): EventSyncJob {
		return new EventSyncJob($this->createMock(ITimeFactory::class), $maps, $sync, $queue, $logger);
	}

	private function invokeRun(EventSyncJob $job, int $mapId): void {
		(new \ReflectionMethod($job, 'run'))->invoke($job, $mapId);
	}
}
