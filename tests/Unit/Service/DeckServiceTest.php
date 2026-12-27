<?php

declare(strict_types=1);

namespace OCA\DeckGithubSync\Tests\Unit\Service;

use OCA\DeckGithubSync\Service\DeckService;
use OCP\Comments\ICommentsManager;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class DeckServiceTest extends TestCase {
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		// Deck may be absent in CI. DeckService only
		// checks that BoardService exists before resolving the mocked services.
		if (!class_exists('OCA\\Deck\\Service\\BoardService')) {
			eval('namespace OCA\\Deck\\Service; class BoardService {}');
		}
	}

	public function testSyncLabelsReadsLabelsWithoutCardServiceFind(): void {
		$findCalls = 0;
		$removed = [];
		$assigned = [];
		$created = [];
		$cardService = $this->createMock(CardServiceStub::class);
		$cardService->method('find')->willReturnCallback(static function () use (&$findCalls): never {
			$findCalls++;
			throw new \TypeError('CardService::find must not run in background jobs');
		});
		$cardService->method('removeLabel')->willReturnCallback(static function (int $cardId, int $labelId) use (&$removed): void {
			$removed[] = [$cardId, $labelId];
		});
		$cardService->method('assignLabel')->willReturnCallback(static function (int $cardId, int $labelId) use (&$assigned): void {
			$assigned[] = [$cardId, $labelId];
		});
		$cardMapper = $this->createMock(CardMapperStub::class);
		$cardMapper->expects($this->once())->method('find')->with(20)->willReturn($this->card(labels: [
			self::label(1, 'bug'),
			self::label(2, 'old'),
		]));
		$labelMapper = $this->createMock(LabelMapperStub::class);
		$labelMapper->method('findAll')->with(10)->willReturn([self::label(3, 'bug')]);
		$labelService = $this->createMock(LabelServiceStub::class);
		$labelService->method('create')->willReturnCallback(static function (string $title, string $color, int $boardId) use (&$created): object {
			$created[] = [$title, $color, $boardId];
			return self::label(4, $title);
		});
		$this->registerDeckServices([
			'OCA\\Deck\\Service\\BoardService' => $this->boardService(),
			'OCA\\Deck\\Service\\CardService' => $cardService,
			'OCA\\Deck\\Db\\CardMapper' => $cardMapper,
			'OCA\\Deck\\Db\\LabelMapper' => $labelMapper,
			'OCA\\Deck\\Service\\LabelService' => $labelService,
		]);
		$deck = $this->deckService();

		$deck->syncLabels('alice', 10, 20, ['bug', 'new'], true);

		$this->assertSame(0, $findCalls, 'syncLabels must not call CardService::find()');
		$this->assertSame([[20, 2]], $removed);
		$this->assertSame([[20, 3], [20, 4]], $assigned);
		$this->assertSame([['new', '000000', 10]], $created);
	}

	public function testSyncLabelsSkipsExistingAssignmentsAndCollapsesDuplicates(): void {
		$removed = [];
		$assigned = [];
		$cardService = $this->createMock(CardServiceStub::class);
		$cardService->method('removeLabel')->willReturnCallback(static function (int $cardId, int $labelId) use (&$removed): void {
			$removed[] = [$cardId, $labelId];
		});
		$cardService->method('assignLabel')->willReturnCallback(static function (int $cardId, int $labelId) use (&$assigned): void {
			$assigned[] = [$cardId, $labelId];
		});
		$cardMapper = $this->createMock(CardMapperStub::class);
		$cardMapper->expects($this->once())->method('find')->with(20)->willReturn($this->card(labels: [
			self::label(1, 'bug'),
			self::label(1, 'bug'),
			self::label(1, 'bug'),
		]));
		$labelMapper = $this->createMock(LabelMapperStub::class);
		$labelMapper->method('findAll')->with(10)->willReturn([self::label(1, 'bug')]);
		$labelService = $this->createMock(LabelServiceStub::class);
		$labelService->expects($this->never())->method('create');
		$this->registerDeckServices([
			'OCA\\Deck\\Service\\BoardService' => $this->boardService(),
			'OCA\\Deck\\Service\\CardService' => $cardService,
			'OCA\\Deck\\Db\\CardMapper' => $cardMapper,
			'OCA\\Deck\\Db\\LabelMapper' => $labelMapper,
			'OCA\\Deck\\Service\\LabelService' => $labelService,
		]);

		$this->deckService()->syncLabels('alice', 10, 20, ['bug'], true);

		$this->assertSame([[20, 1]], $removed, 'duplicate rows are removed once per label');
		$this->assertSame([[20, 1]], $assigned, 'existing label is reassigned once and not duplicated');
	}

	public function testSyncAssigneesReadsAssignmentsWithoutCardServiceFind(): void {
		$findCalls = 0;
		$unassigned = [];
		$assigned = [];
		$assignmentMapper = $this->createMock(AssignmentMapperStub::class);
		$assignmentMapper->expects($this->once())->method('findAll')->with(20)->willReturn([
			self::assignment('alice'),
			self::assignment('bob'),
			self::assignment('carol'),
		]);
		$assignmentService = $this->createMock(AssignmentServiceStub::class);
		$assignmentService->method('unassignUser')->willReturnCallback(static function (int $cardId, string $uid) use (&$unassigned): void {
			$unassigned[] = [$cardId, $uid];
		});
		$assignmentService->method('assignUser')->willReturnCallback(static function (int $cardId, string $uid) use (&$assigned): void {
			$assigned[] = [$cardId, $uid];
		});
		$cardService = $this->createMock(CardServiceStub::class);
		$cardService->method('find')->willReturnCallback(static function () use (&$findCalls): mixed {
			$findCalls++;
			return null;
		});
		$this->registerDeckServices([
			'OCA\\Deck\\Service\\BoardService' => $this->boardService(),
			'OCA\\Deck\\Service\\CardService' => $cardService,
			'OCA\\Deck\\Db\\AssignmentMapper' => $assignmentMapper,
			'OCA\\Deck\\Service\\AssignmentService' => $assignmentService,
		]);
		$deck = $this->deckService();

		$deck->syncAssignees('alice', 20, ['alice', 'dave'], ['alice', 'bob']);

		$this->assertSame(0, $findCalls, 'syncAssignees must not call CardService::find()');
		$this->assertSame([[20, 'bob']], $unassigned);
		$this->assertSame([[20, 'dave']], $assigned);
	}

	public function testSyncAssigneesReportsFailedAssignmentsAfterTryingAllUsers(): void {
		$assigned = [];
		$assignmentMapper = $this->createMock(AssignmentMapperStub::class);
		$assignmentMapper->expects($this->once())->method('findAll')->with(20)->willReturn([self::assignment('alice')]);
		$assignmentService = $this->createMock(AssignmentServiceStub::class);
		$assignmentService->expects($this->never())->method('unassignUser');
		$assignmentService->method('assignUser')->willReturnCallback(static function (int $cardId, string $uid) use (&$assigned): void {
			$assigned[] = [$cardId, $uid];
			if ($uid === 'bob') {
				throw new \RuntimeException('The user is not part of the board');
			}
		});
		$this->registerDeckServices([
			'OCA\\Deck\\Service\\BoardService' => $this->boardService(),
			'OCA\\Deck\\Service\\AssignmentService' => $assignmentService,
			'OCA\\Deck\\Db\\AssignmentMapper' => $assignmentMapper,
		]);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'deckgithubsync: assignee assignment failed',
			$this->callback(static fn (array $context): bool => $context['card'] === 20 && $context['user'] === 'bob'),
		);

		$failed = $this->deckService($logger)->syncAssignees('alice', 20, [' alice ', 'bob', 'carol', 'carol'], ['alice']);

		$this->assertSame(['bob' => 'The user is not part of the board'], $failed, 'failed assignments are reported');
		$this->assertSame([[20, 'bob'], [20, 'carol']], $assigned, 'every user is tried once, even after a failure');
	}

	public function testGetCardsSkipsArchivedAndTrashedCards(): void {
		$board = new class {
			public function getId(): int {
				return 10;
			}
		};
		$stack = new class {
			public function getId(): int {
				return 30;
			}

			public function getTitle(): string {
				return 'To do';
			}
		};
		$cardMapper = $this->createMock(CardMapperStub::class);
		$cardMapper->expects($this->once())->method('findAllForStacks')->with([30])->willReturn([30 => [
			$this->card(id: 20, title: 'Active'),
			$this->card(id: 21, title: 'Archived', archived: true),
			$this->card(id: 22, title: 'Trashed', deletedAt: 123),
		]]);
		$labelMapper = $this->createMock(LabelMapperStub::class);
		$labelMapper->method('findAssignedLabelsForCards')->willReturn([]);
		$assignmentMapper = $this->createMock(AssignmentMapperStub::class);
		$assignmentMapper->method('findIn')->willReturn([]);
		$boardService = $this->boardService();
		$boardService->method('find')->with(10)->willReturn($board);
		$stackMapper = $this->createMock(StackMapperStub::class);
		$stackMapper->method('findAll')->with(10)->willReturn([$stack]);
		$this->registerDeckServices([
			'OCA\\Deck\\Service\\BoardService' => $boardService,
			'OCA\\Deck\\Db\\StackMapper' => $stackMapper,
			'OCA\\Deck\\Db\\CardMapper' => $cardMapper,
			'OCA\\Deck\\Db\\LabelMapper' => $labelMapper,
			'OCA\\Deck\\Db\\AssignmentMapper' => $assignmentMapper,
		]);

		$cards = $this->deckService()->getCards('alice', 10);

		$this->assertSame([20], array_column($cards, 'id'));
		$this->assertSame(['Active'], array_column($cards, 'title'));
	}

	public function testCardStateChangesUseCardMapperWithoutCardServiceFind(): void {
		$findCalls = 0;
		$updates = [];
		$doneCalls = [];
		$undoneCalls = [];
		$current = $this->card(
			title: 'Old title',
			description: 'Old description',
			stackId: 30,
			order: 5,
			duedate: '2026-01-02T00:00:00+00:00',
			startdate: '2026-01-01T00:00:00+00:00',
			owner: 'alice',
			type: 'plain',
		);
		$cardMapper = $this->createMock(CardMapperStub::class);
		// One lookup each for updateCard, setDone and moveCard.
		$cardMapper->expects($this->exactly(3))->method('find')->with(20)->willReturn($current);
		$cardService = $this->createMock(CardServiceStub::class);
		$cardService->method('find')->willReturnCallback(static function () use (&$findCalls): mixed {
			$findCalls++;
			return null;
		});
		$cardService->method('update')->willReturnCallback(static function (...$args) use (&$updates): void {
			$updates[] = $args;
		});
		$cardService->method('done')->willReturnCallback(static function (int $cardId) use (&$doneCalls): void {
			$doneCalls[] = $cardId;
		});
		$cardService->method('undone')->willReturnCallback(static function (int $cardId) use (&$undoneCalls): void {
			$undoneCalls[] = $cardId;
		});
		$this->registerDeckServices([
			'OCA\\Deck\\Service\\BoardService' => $this->boardService(),
			'OCA\\Deck\\Service\\CardService' => $cardService,
			'OCA\\Deck\\Db\\CardMapper' => $cardMapper,
		]);
		$deck = $this->deckService();

		$deck->updateCard('alice', 20, ['title' => 'New title']);
		$deck->setDone('alice', 20, true);
		$deck->moveCard('alice', 20, 31);

		$this->assertSame(0, $findCalls, 'Card changes must not call CardService::find()');
		$this->assertCount(2, $updates);
		$this->assertSame('New title', $updates[0][1]);
		$this->assertSame(30, $updates[0][2]);
		$this->assertSame('2026-01-02T00:00:00+00:00', $updates[0][7]);
		$this->assertSame('2026-01-01T00:00:00+00:00', $updates[0][11]);
		$this->assertSame('Old title', $updates[1][1]);
		$this->assertSame(31, $updates[1][2]);
		$this->assertSame(999, $updates[1][6]);
		$this->assertSame([20], $doneCalls);
		$this->assertSame([], $undoneCalls);
	}

	/** @param array<string, object> $services */
	private function registerDeckServices(array $services): void {
		foreach ($services as $name => $service) {
			// Nextcloud resolves installed apps through their own container first.
			$container = \OC::$server->getAppContainerForService($name) ?? \OC::$server;
			$container->registerService($name, static fn () => $service);
		}
	}

	private function boardService(): BoardServiceStub {
		return $this->createMock(BoardServiceStub::class);
	}

	private function deckService(?LoggerInterface $logger = null): DeckService {
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->willReturn(null);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		return new DeckService(
			$logger ?? $this->createMock(LoggerInterface::class),
			$this->createMock(ICommentsManager::class),
			$userManager,
			$session,
		);
	}

	private function card(
		string $title = 'Card',
		string $description = '',
		int $stackId = 30,
		int $order = 0,
		?string $duedate = null,
		?string $startdate = null,
		string $owner = 'alice',
		string $type = 'plain',
		?int $done = null,
		array $labels = [],
		int $id = 20,
		bool $archived = false,
		int $deletedAt = 0,
	): object {
		return new class($title, $description, $stackId, $order, $duedate, $startdate, $owner, $type, $done, $labels, $id, $archived, $deletedAt) {
			public function __construct(
				private string $title,
				private string $description,
				private int $stackId,
				private int $order,
				private ?string $duedate,
				private ?string $startdate,
				private string $owner,
				private string $type,
				private ?int $done,
				private array $labels,
				private int $id,
				private bool $archived,
				private int $deletedAt,
			) {
			}

			public function getId(): int {
				return $this->id;
			}

			public function getArchived(): bool {
				return $this->archived;
			}

			public function getDeletedAt(): int {
				return $this->deletedAt;
			}

			public function getLastModified(): int {
				return 1;
			}

			public function getTitle(): string {
				return $this->title;
			}

			public function getDescription(): string {
				return $this->description;
			}

			public function getStackId(): int {
				return $this->stackId;
			}

			public function getOrder(): int {
				return $this->order;
			}

			public function getDuedate(): ?string {
				return $this->duedate;
			}

			public function getStartdate(): ?string {
				return $this->startdate;
			}

			public function getOwner(): string {
				return $this->owner;
			}

			public function getType(): string {
				return $this->type;
			}

			public function getDone(): ?int {
				return $this->done;
			}

			/** @return array<int, object> */
			public function getLabels(): array {
				return $this->labels;
			}
		};
	}

	private static function label(int $id, string $title): object {
		return new class($id, $title) {
			public function __construct(
				private int $id,
				private string $title,
			) {
			}

			public function getId(): int {
				return $this->id;
			}

			public function getTitle(): string {
				return $this->title;
			}
		};
	}

	private static function assignment(string $participant): object {
		return new class($participant) {
			public function __construct(private string $participant) {
			}

			public function getParticipant(): string {
				return $this->participant;
			}
		};
	}
}

interface BoardServiceStub {
	public function setUserId(string $userId): void;

	public function find(int $boardId): object;
}

interface StackMapperStub {
	/** @return array<int, object> */
	public function findAll(int $boardId): array;
}

interface CardServiceStub {
	public function find(int $cardId): mixed;

	public function removeLabel(int $cardId, int $labelId): void;

	public function assignLabel(int $cardId, int $labelId): void;

	public function update(int $id, string $title, int $stackId, string $type, string $owner, ?string $description = null, int $order = 0, ?string $duedate = null, ?int $deletedAt = null, ?bool $archived = null, mixed $done = null, ?string $startdate = null): mixed;

	public function done(int $cardId): void;

	public function undone(int $cardId): void;
}

interface CardMapperStub {
	public function find(int $cardId): mixed;

	/** @param int[] $stackIds @return array<int, array<int, object>> */
	public function findAllForStacks(array $stackIds): array;
}

interface LabelMapperStub {
	/** @return array<int, object> */
	public function findAll(int $boardId): array;

	/** @param int[] $cardIds @return array<int, object> */
	public function findAssignedLabelsForCards(array $cardIds): array;
}

interface LabelServiceStub {
	public function create(string $title, string $color, int $boardId): object;
}

interface AssignmentMapperStub {
	/** @return array<int, object> */
	public function findAll(int $cardId): array;

	/** @param int[] $cardIds @return array<int, object> */
	public function findIn(array $cardIds): array;
}

interface AssignmentServiceStub {
	public function assignUser(int $cardId, string $userId): void;

	public function unassignUser(int $cardId, string $userId): void;
}
