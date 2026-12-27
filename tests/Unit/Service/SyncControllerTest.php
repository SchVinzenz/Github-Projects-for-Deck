<?php

declare(strict_types=1);

namespace OCA\DeckGithubSync\Tests\Unit\Service;

use OCA\DeckGithubSync\Controller\SyncController;
use OCA\DeckGithubSync\Db\BoardMap;
use OCA\DeckGithubSync\Service\SyncService;
use OCP\IRequest;
use OCP\Lock\LockedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SyncControllerTest extends TestCase {
	public function testPreviewRejectsUnknownMappingAndActiveCooldownBeforeReadingProject(): void {
		$map = new BoardMap();
		$map->setCooldownUntil(time() + 300);
		$sync = $this->createMock(SyncService::class);
		$sync->expects($this->exactly(2))->method('findMap')->willReturnCallback(static function ($id, $uid) use ($map): BoardMap {
			self::assertSame('alice', $uid);
			if ($id === 1) {
				throw new \OCP\AppFramework\Db\DoesNotExistException('Not found');
			}
			return $map;
		});
		$sync->expects($this->never())->method('preview');
		$sync->expects($this->never())->method('syncBoard');
		$controller = new SyncController('deckgithubsync', $this->createStub(IRequest::class), $sync, 'alice', $this->createStub(LoggerInterface::class));
		$this->assertSame(404, $controller->preview(1)->getStatus());
		$response = $controller->preview(2);
		$this->assertSame(429, $response->getStatus());
		$this->assertSame(['retryAt' => $map->getCooldownUntil()], $response->getData());
	}

	public function testConcurrentSyncReturnsAcceptedInsteadOfServerError(): void {
		$map = new BoardMap();
		$map->setId(4);
		$sync = $this->createMock(SyncService::class);
		$sync->method('findMap')->with(4, 'alice')->willReturn($map);
		$sync->method('syncBoard')->with($map)->willThrowException(new LockedException('deckgithubsync:map:4'));
		$controller = new SyncController('deckgithubsync', $this->createMock(IRequest::class), $sync, 'alice', $this->createMock(LoggerInterface::class));
		$response = $controller->trigger(4);
		$this->assertSame(202, $response->getStatus());
		$this->assertSame(['busy' => true], $response->getData());
	}
}
