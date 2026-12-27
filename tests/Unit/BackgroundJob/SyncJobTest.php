<?php

declare(strict_types=1);

namespace OCA\DeckGithubSync\Tests\Unit\BackgroundJob;

use OCA\DeckGithubSync\BackgroundJob\SyncJob;
use OCA\DeckGithubSync\Db\BoardMap;
use OCA\DeckGithubSync\Db\BoardMapMapper;
use OCA\DeckGithubSync\Service\SyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SyncJobTest extends TestCase {
	public function testRunsAllDueMappingsWithConfiguredInterval(): void {
		$maps = $this->createMock(BoardMapMapper::class);
		$dueMaps = [$this->map(1), $this->map(2)];
		$maps->expects($this->once())->method('findAllDue')
			->with($this->callback(static fn (int $cutoff): bool => abs($cutoff - (time() - 900)) <= 2))
			->willReturn($dueMaps);
		$synced = [];
		$sync = $this->createMock(SyncService::class);
		$sync->expects($this->exactly(2))->method('syncBoard')
			->willReturnCallback(static function (BoardMap $map) use (&$synced): array {
				$synced[] = $map->getId();
				return ['deck_to_github' => 0, 'github_to_deck' => 0, 'errors' => [], 'warnings' => []];
			});

		$job = $this->job($maps, $sync, $this->config('900'), $this->createMock(LoggerInterface::class));
		$this->assertSame(900, $job->getInterval());
		$this->invokeRun($job);

		$this->assertSame([1, 2], $synced);
	}

	public function testIntervalNeverGoesBelowFiveMinutes(): void {
		$maps = $this->createMock(BoardMapMapper::class);
		$maps->expects($this->once())->method('findAllDue')
			->with($this->callback(static fn (int $cutoff): bool => abs($cutoff - (time() - 300)) <= 2))
			->willReturn([]);
		$sync = $this->createMock(SyncService::class);
		$sync->expects($this->never())->method('syncBoard');

		$job = $this->job($maps, $sync, $this->config('10'), $this->createMock(LoggerInterface::class));
		$this->assertSame(300, $job->getInterval());
		$this->invokeRun($job);
	}

	public function testFailingMappingDoesNotBlockRemainingMappings(): void {
		$maps = $this->createMock(BoardMapMapper::class);
		$maps->method('findAllDue')->willReturn([$this->map(1), $this->map(2), $this->map(3)]);
		$calls = [];
		$sync = $this->createMock(SyncService::class);
		$sync->expects($this->exactly(3))->method('syncBoard')
			->willReturnCallback(static function (BoardMap $map) use (&$calls): array {
				$calls[] = $map->getId();
				if ($map->getId() === 1) {
					throw new \RuntimeException('boom');
				}
				return ['deck_to_github' => 0, 'github_to_deck' => 0, 'errors' => [], 'warnings' => []];
			});
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with('deckgithubsync background sync failed', $this->callback(
				static fn (array $context): bool => ($context['exception'] ?? null) instanceof \RuntimeException
			));

		$job = $this->job($maps, $sync, $this->config('900'), $logger);
		$this->invokeRun($job);

		$this->assertSame([1, 2, 3], $calls);
	}

	public function testNoDueMappingsDoesNotSync(): void {
		$maps = $this->createMock(BoardMapMapper::class);
		$maps->expects($this->once())->method('findAllDue')->willReturn([]);
		$sync = $this->createMock(SyncService::class);
		$sync->expects($this->never())->method('syncBoard');

		$job = $this->job($maps, $sync, $this->config('900'), $this->createMock(LoggerInterface::class));
		$this->invokeRun($job);
	}

	private function map(int $id): BoardMap {
		$map = new BoardMap();
		$map->setId($id);
		return $map;
	}

	private function config(string $interval): IConfig {
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->with('deckgithubsync', 'sync_interval', '900')->willReturn($interval);
		return $config;
	}

	private function job(BoardMapMapper $maps, SyncService $sync, IConfig $config, LoggerInterface $logger): SyncJob {
		return new SyncJob($this->createMock(ITimeFactory::class), $maps, $sync, $config, $logger);
	}

	private function invokeRun(SyncJob $job): void {
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
	}
}
