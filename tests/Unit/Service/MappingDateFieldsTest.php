<?php

declare(strict_types=1);

namespace OCA\DeckGithubSync\Tests\Unit\Service;

use OCA\DeckGithubSync\Controller\SettingsController;
use OCA\DeckGithubSync\Db\BoardMap;
use OCA\DeckGithubSync\Db\BoardMapMapper;
use OCA\DeckGithubSync\Db\ItemMapMapper;
use OCA\DeckGithubSync\Db\UserMapMapper;
use OCA\DeckGithubSync\Service\DeckService;
use OCA\DeckGithubSync\Service\GithubClientService;
use OCA\DeckGithubSync\Service\GithubProjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

class MappingDateFieldsTest extends TestCase {
	public function testOnlyOwnedMappingReachesGithub(): void {
		$maps = $this->createStub(BoardMapMapper::class);
		$maps->method('findById')->willReturnCallback(static function (int $id): BoardMap {
			if ($id === 1) {
				throw new DoesNotExistException('Missing mapping');
			}
			$map = new BoardMap();
			$map->setUserId($id === 2 ? 'bob' : 'alice');
			$map->setGithubProjectId('P' . $id);
			return $map;
		});
		$projects = $this->createMock(GithubProjectService::class);
		$projects->expects($this->once())->method('getFields')->with('alice', 'P3')
			->willThrowException(new \RuntimeException('GitHub unavailable'));
		$controller = new SettingsController('deckgithubsync', $this->createStub(IRequest::class),
			$this->createStub(IConfig::class), $this->createStub(IDBConnection::class), $maps,
			$this->createStub(ItemMapMapper::class), $this->createStub(UserMapMapper::class), $projects,
			$this->createStub(GithubClientService::class), $this->createStub(DeckService::class),
			$this->createStub(IURLGenerator::class), $this->createStub(IL10N::class), 'alice');

		$this->assertSame(404, $controller->mappingDateFields(1)->getStatus());
		$this->assertSame(404, $controller->mappingDateFields(2)->getStatus());
		$this->assertSame(502, $controller->mappingDateFields(3)->getStatus());
	}
}
