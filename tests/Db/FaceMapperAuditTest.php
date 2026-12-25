<?php

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Recognize\Tests\Db;

use OCA\Recognize\Db\FaceCluster;
use OCA\Recognize\Db\FaceClusterMapper;
use OCA\Recognize\Db\FaceDetection;
use OCA\Recognize\Db\FaceDetectionMapper;
use OCA\Recognize\Service\SettingsService;
use OCA\Recognize\Tests\AuditLog\AuditLogTestHelper;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Server;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

// Not \Test\TestCase: its tearDownAfterClass() clears the file hooks that ClassifierTest relies on
/**
 * @group DB
 */
final class FaceMapperAuditTest extends TestCase {
	private IDBConnection $db;
	private IEventDispatcher&MockObject $eventDispatcher;
	private FaceClusterMapper $clusterMapper;
	private FaceDetectionMapper $detectionMapper;

	protected function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->clusterMapper = new FaceClusterMapper($this->db, $this->eventDispatcher);
		$this->detectionMapper = new FaceDetectionMapper($this->db, Server::get(IConfig::class), Server::get(SettingsService::class), $this->eventDispatcher);
		$this->db->getQueryBuilder()->delete('recognize_face_clusters')->executeStatement();
		$this->db->getQueryBuilder()->delete('recognize_face_detections')->executeStatement();
	}

	protected function tearDown(): void {
		$this->db->getQueryBuilder()->delete('recognize_face_clusters')->executeStatement();
		$this->db->getQueryBuilder()->delete('recognize_face_detections')->executeStatement();
		parent::tearDown();
	}

	public function testDeleteAllClustersIsLogged(): void {
		foreach (['user1', 'user2'] as $userId) {
			$cluster = new FaceCluster();
			$cluster->setUserId($userId);
			$cluster->setTitle('');
			$this->clusterMapper->insert($cluster);
		}

		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->callback(function (CriticalActionPerformedEvent $event): bool {
				$this->assertSame('Deleted all %s Recognize face clusters', $event->getLogMessage());
				$this->assertSame(['count' => 2], $event->getParameters());
				$this->assertTrue(AuditLogTestHelper::hasOperation($event, 'recognize.face_clusters.deleted_all'));
				return true;
			}));

		$this->clusterMapper->deleteAll();
	}

	public function testDeleteAllClustersWithoutClustersIsNotLogged(): void {
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');

		$this->clusterMapper->deleteAll();
	}

	public function testDeleteAllDetectionsIsLogged(): void {
		for ($i = 0; $i < 3; $i++) {
			$detection = new FaceDetection();
			$detection->setUserId('user' . $i);
			$detection->setX(0.1 * $i);
			$detection->setY(0.1 * $i);
			$detection->setHeight(0.5);
			$detection->setWidth(0.5);
			$detection->setFileId($i);
			$detection->setThreshold(0.5);
			$detection->setVector([1, 2, 3, 4, 5, 6, 7, 8, 9, 0]);
			$this->detectionMapper->insertWithoutDeduplication($detection);
		}

		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->callback(function (CriticalActionPerformedEvent $event): bool {
				$this->assertSame('Deleted all %s Recognize face detections', $event->getLogMessage());
				$this->assertSame(['count' => 3], $event->getParameters());
				$this->assertTrue(AuditLogTestHelper::hasOperation($event, 'recognize.face_detections.deleted_all'));
				return true;
			}));

		$this->detectionMapper->deleteAll();
	}

	private function createDetection(string $userId, int $fileId, ?int $clusterId): FaceDetection {
		$detection = new FaceDetection();
		$detection->setUserId($userId);
		$detection->setX(0.5);
		$detection->setY(0.5);
		$detection->setHeight(0.5);
		$detection->setWidth(0.5);
		$detection->setFileId($fileId);
		$detection->setThreshold(0.0);
		$detection->setClusterId($clusterId);
		$detection->setVector([1, 2, 3, 4]);
		$this->detectionMapper->insertWithoutDeduplication($detection);
		return $detection;
	}

	public function testCountByClusterId(): void {
		$this->createDetection('user1', 1, 7);
		$this->createDetection('user1', 2, 7);
		$this->createDetection('user2', 3, 7);
		$this->createDetection('user1', 4, 8);
		$this->createDetection('user1', 5, null);

		$this->assertSame(3, $this->detectionMapper->countByClusterId(7));
		$this->assertSame(1, $this->detectionMapper->countByClusterId(8));
		$this->assertSame(0, $this->detectionMapper->countByClusterId(999));
	}

	public function testFindByClusterIdWithoutFaceVector(): void {
		$this->createDetection('user1', 42, 7);
		$this->createDetection('user1', 43, 8);

		$found = $this->detectionMapper->findByClusterIdWithoutFaceVector(7);

		$this->assertCount(1, $found);
		$this->assertSame(42, $found[0]->getFileId());
		$this->assertSame(7, $found[0]->getClusterId());
		// The vector column is intentionally not loaded for listings.
		$vector = new \ReflectionProperty(FaceDetection::class, 'faceVector');
		$vector->setAccessible(true);
		$this->assertNull($vector->getValue($found[0]));
	}

	public function testFindRejectedByUserIdWithoutFaceVector(): void {
		$this->createDetection('user1', 1, -1);
		$this->createDetection('user1', 2, 7);
		$this->createDetection('user2', 3, -1);

		$found = $this->detectionMapper->findRejectedByUserIdWithoutFaceVector('user1');

		$this->assertCount(1, $found);
		$this->assertSame(1, $found[0]->getFileId());
		$this->assertSame(-1, $found[0]->getClusterId());
	}

	public function testDeleteAllDetectionsWithoutDetectionsIsNotLogged(): void {
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');

		$this->detectionMapper->deleteAll();
	}
}
