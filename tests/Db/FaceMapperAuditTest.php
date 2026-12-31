<?php

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Recognize\Tests\Db;

use OCA\Recognize\Dav\Faces\FaceRoot;
use OCA\Recognize\Db\FaceCluster;
use OCA\Recognize\Db\FaceClusterMapper;
use OCA\Recognize\Db\FaceDetection;
use OCA\Recognize\Db\FaceDetectionMapper;
use OCA\Recognize\Service\SettingsService;
use OCA\Recognize\Tests\AuditLog\AuditLogTestHelper;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IPreview;
use OCP\ITagManager;
use OCP\IUser;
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

	public function testFindClusterDetectionCountsByUserId(): void {
		$this->createDetection('user1', 1, 7);
		$this->createDetection('user1', 2, 7);
		$this->createDetection('user1', 3, 8);
		$this->createDetection('user2', 4, 7);
		$this->createDetection('user1', 5, null);
		$this->createDetection('user1', 6, -1);

		$this->assertSame([7 => 2, 8 => 1], $this->detectionMapper->findClusterDetectionCountsByUserId('user1'));
		$this->assertSame([7 => 1], $this->detectionMapper->findClusterDetectionCountsByUserId('user2'));
		$this->assertSame([], $this->detectionMapper->findClusterDetectionCountsByUserId('nobody'));
	}

	public function testFindByUserIdReturnsOnlyNonEmptyUserClusters(): void {
		$empty = new FaceCluster();
		$empty->setUserId('user1');
		$empty->setTitle('');
		$this->clusterMapper->insert($empty);
		$filled = new FaceCluster();
		$filled->setUserId('user1');
		$filled->setTitle('');
		$this->clusterMapper->insert($filled);
		$other = new FaceCluster();
		$other->setUserId('user2');
		$other->setTitle('');
		$this->clusterMapper->insert($other);
		$this->createDetection('user1', 1, $filled->getId());
		$this->createDetection('user2', 2, $other->getId());

		$found = $this->clusterMapper->findByUserId('user1');

		$this->assertCount(1, $found);
		$this->assertSame($filled->getId(), $found[0]->getId());
	}

	public function testFindByFileIdsWithTitleWithoutFaceVector(): void {
		$cluster = new FaceCluster();
		$cluster->setUserId('user1');
		$cluster->setTitle('Alice');
		$this->clusterMapper->insert($cluster);
		$this->createDetection('user1', 10, $cluster->getId());
		$this->createDetection('user1', 10, null);
		$this->createDetection('user2', 10, $cluster->getId());

		$full = $this->detectionMapper->findByFileIdsWithTitle([10], 'user1');
		$light = $this->detectionMapper->findByFileIdsWithTitleWithoutFaceVector([10], 'user1');
		$toArrays = function (array $entities): array {
			$rows = array_map(fn ($detection) => $detection->toArray(), $entities);
			usort($rows, fn ($a, $b) => $a['id'] <=> $b['id']);
			return $rows;
		};

		// Same API output as the full query (toArray() never exposed the vector).
		$this->assertSame($toArrays($full), $toArrays($light));
		$this->assertContains('Alice', array_map(fn ($detection) => $detection->getTitle(), $light));
		$this->assertCount(2, $light);
		$vector = new \ReflectionProperty(FaceDetection::class, 'faceVector');
		$vector->setAccessible(true);
		foreach ($light as $detection) {
			$this->assertNull($vector->getValue($detection));
			$this->assertArrayNotHasKey('faceVector', $detection->toArray());
		}
		$this->assertCount(2, $this->detectionMapper->findByFileIdWithTitleWithoutFaceVector(10, 'user1'));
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



	public function testFindFileIdsByClusterId(): void {
		$this->createDetection('user1', 42, 7);
		$this->createDetection('user1', 42, 7);
		$this->createDetection('user1', 43, 8);

		// One entry per detection, duplicates included (counting semantics).
		$this->assertEqualsCanonicalizing([42, 42], $this->detectionMapper->findFileIdsByClusterId(7));
		$this->assertSame([], $this->detectionMapper->findFileIdsByClusterId(999));
	}

	public function testFindWithoutFaceVector(): void {
		$detection = $this->createDetection('user1', 42, 7);

		$found = $this->detectionMapper->findWithoutFaceVector($detection->getId());

		$this->assertSame($detection->getId(), $found->getId());
		$this->assertSame(42, $found->getFileId());
		$this->assertSame(7, $found->getClusterId());
		$vector = new \ReflectionProperty(FaceDetection::class, 'faceVector');
		$vector->setAccessible(true);
		$this->assertNull($vector->getValue($found));
	}

	public function testFindRejectedFileIdsByUserId(): void {
		$this->createDetection('user1', 1, -1);
		$this->createDetection('user1', 2, 7);
		$this->createDetection('user2', 3, -1);

		$this->assertSame([1], $this->detectionMapper->findRejectedFileIdsByUserId('user1'));
	}

	public function testFindDetectionForPreviewImageIsMemoizedAndLight(): void {
		$small = $this->createDetection('user1', 1, 7);
		$small->setX(0.3);
		$small->setY(0.3);
		$small->setWidth(0.2);
		$small->setHeight(0.2);
		$this->detectionMapper->update($small);
		$bigInvalid = $this->createDetection('user1', 2, 7);
		$bigInvalid->setX(0.5);
		$bigInvalid->setY(0.5);
		$bigInvalid->setWidth(0.8);
		$bigInvalid->setHeight(0.8);
		$this->detectionMapper->update($bigInvalid);

		$first = $this->detectionMapper->findDetectionForPreviewImageByClusterId(7);
		// The fully-inside detection wins over the larger clipped one.
		$this->assertSame(1, $first->getFileId());
		// Memoized per mapper instance: no second query, same object.
		$this->assertSame($first, $this->detectionMapper->findDetectionForPreviewImageByClusterId(7));
		// The vector column is not loaded for previews.
		$vector = new \ReflectionProperty(FaceDetection::class, 'faceVector');
		$vector->setAccessible(true);
		$this->assertNull($vector->getValue($first));
	}

	public function testFindDetectionForPreviewImageFallsBackToLargest(): void {
		$small = $this->createDetection('user1', 1, 9);
		$small->setX(0.5);
		$small->setY(0.5);
		$small->setWidth(0.8);
		$small->setHeight(0.8);
		$this->detectionMapper->update($small);
		$big = $this->createDetection('user1', 2, 9);
		$big->setX(0.9);
		$big->setY(0.9);
		$big->setWidth(0.9);
		$big->setHeight(0.9);
		$this->detectionMapper->update($big);

		// No detection fits fully into the photo: largest face wins.
		$this->assertSame(2, $this->detectionMapper->findDetectionForPreviewImageByClusterId(9)->getFileId());
	}

	public function testFindDetectionForPreviewImageFallsBackToLargestArea(): void {
		$tall = $this->createDetection('user1', 1, 11);
		$tall->setX(0.9);
		$tall->setY(0.9);
		$tall->setWidth(0.2);
		$tall->setHeight(0.9);
		$this->detectionMapper->update($tall);
		$wide = $this->createDetection('user1', 2, 11);
		$wide->setX(0.9);
		$wide->setY(0.9);
		$wide->setWidth(0.8);
		$wide->setHeight(0.6);
		$this->detectionMapper->update($wide);

		// Neither face fits in the image; the wider face has the larger area.
		$this->assertSame(2, $this->detectionMapper->findDetectionForPreviewImageByClusterId(11)->getFileId());
	}

	public function testPreviewDetectionReferenceIsPersistedAndRecomputedWhenStale(): void {
		$cluster = new FaceCluster();
		$cluster->setUserId('user1');
		$cluster->setTitle('');
		$this->clusterMapper->insert($cluster);

		$valid = $this->createDetection('user1', 1, $cluster->getId());
		$valid->setX(0.3);
		$valid->setY(0.3);
		$valid->setWidth(0.2);
		$valid->setHeight(0.2);
		$this->detectionMapper->update($valid);
		$clipped = $this->createDetection('user1', 2, $cluster->getId());
		$clipped->setWidth(0.8);
		$clipped->setHeight(0.8);
		$this->detectionMapper->update($clipped);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');
		$root = new FaceRoot(
			$this->clusterMapper,
			$cluster,
			$user,
			$this->detectionMapper,
			$this->createMock(IRootFolder::class),
			$this->createMock(ITagManager::class),
			$this->createMock(IPreview::class),
		);

		$preview = json_decode($root->getPreviewImage(), true, 512, \JSON_THROW_ON_ERROR);
		$this->assertSame(1, $preview['fileid']);
		$this->assertSame($valid->getId(), $this->clusterMapper->find($cluster->getId())->getPreviewDetectionId());

		// Move the referenced detection to another cluster: the stored
		// reference no longer belongs to this cluster and is recomputed.
		$valid->setClusterId(999);
		$this->detectionMapper->update($valid);
		$reloadedCluster = $this->clusterMapper->find($cluster->getId());
		$rootAfterMove = new FaceRoot(
			$this->clusterMapper,
			$reloadedCluster,
			$user,
			$this->detectionMapper,
			$this->createMock(IRootFolder::class),
			$this->createMock(ITagManager::class),
			$this->createMock(IPreview::class),
		);

		$previewAfterMove = json_decode($rootAfterMove->getPreviewImage(), true, 512, \JSON_THROW_ON_ERROR);
		$this->assertSame(2, $previewAfterMove['fileid']);
		$this->assertSame($clipped->getId(), $this->clusterMapper->find($cluster->getId())->getPreviewDetectionId());
	}

	/**
	 * @param list<int> $accessibleFileIds
	 * @return \OCP\Files\Folder
	 */
	private function createFolderMock(array $accessibleFileIds): \OCP\Files\Folder {
		// IRootFolder::getUserFolder() returns IUserFolder on newer
		// Nextcloud versions and Folder on older ones; mock whichever
		// interface this server declares.
		$folderClass = interface_exists(\OCP\Files\IUserFolder::class) ? \OCP\Files\IUserFolder::class : \OCP\Files\Folder::class;
		$folder = $this->createMock($folderClass);
		$folder->method('getById')
			->willReturnCallback(function (int $id) use ($accessibleFileIds): array {
				if (!in_array($id, $accessibleFileIds, true)) {
					return [];
				}
				$file = $this->createMock(\OCP\Files\File::class);
				$file->method('isReadable')->willReturn(true);
				return [$file];
			});
		return $folder;
	}

	public function testFaceRootChildCountCountsAccessibleDetections(): void {
		$cluster = new FaceCluster();
		$cluster->setUserId('user1');
		$cluster->setTitle('');
		$this->clusterMapper->insert($cluster);
		$this->createDetection('user1', 1, $cluster->getId());
		$this->createDetection('user1', 1, $cluster->getId());
		$this->createDetection('user1', 2, $cluster->getId());
		$this->createDetection('user1', 3, $cluster->getId());

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->willReturn($this->createFolderMock([1, 3]));

		$root = new FaceRoot(
			$this->clusterMapper,
			$cluster,
			$user,
			$this->detectionMapper,
			$rootFolder,
			$this->createMock(ITagManager::class),
			$this->createMock(IPreview::class),
		);

		// Files 1 (twice) and 3 are accessible, file 2 is not: 3 detections.
		$this->assertSame(3, $root->getChildCount());
	}

	public function testFaceRootUsesPreloadedDetectionCount(): void {
		$cluster = new FaceCluster();
		$cluster->setUserId('user1');
		$cluster->setTitle('');
		$this->clusterMapper->insert($cluster);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->willReturn($this->createFolderMock([]));

		$root = new FaceRoot(
			$this->clusterMapper,
			$cluster,
			$user,
			$this->detectionMapper,
			$rootFolder,
			$this->createMock(ITagManager::class),
			$this->createMock(IPreview::class),
			2,
		);

		// FacesHome preloads counts in one grouped query; the value is used
		// without walking all detection file ids.
		$this->assertSame(2, $root->getChildCount());
	}

	public function testUnassignedFacesHomeChildCountCountsAccessibleDetections(): void {
		$this->createDetection('user1', 1, -1);
		$this->createDetection('user1', 2, -1);
		$this->createDetection('user1', 2, -1);
		$this->createDetection('user2', 3, -1);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->willReturn($this->createFolderMock([2]));

		$home = new \OCA\Recognize\Dav\Faces\UnassignedFacesHome(
			$user,
			$this->detectionMapper,
			$rootFolder,
			$this->createMock(ITagManager::class),
			$this->createMock(IPreview::class),
		);

		$this->assertSame(2, $home->getChildCount());
	}

	public function testDeleteAllDetectionsWithoutDetectionsIsNotLogged(): void {
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');

		$this->detectionMapper->deleteAll();
	}
}
