<?php

/*
 * Copyright (c) 2022 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
declare(strict_types=1);
namespace OCA\Recognize\Db;

use OCA\Recognize\AuditLog\AuditEventFactory;
use OCA\Recognize\AuditLog\Operation;
use OCA\Recognize\Classifiers\TaskProcessing\ImageFaceRecognitionClassifier;
use OCA\Recognize\Service\FaceClusterAnalyzer;
use OCA\Recognize\Service\SettingsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<FaceDetection>
 */
final class FaceDetectionMapper extends QBMapper {
	private IConfig $config;
	private SettingsService $settingsService;
	private IEventDispatcher $eventDispatcher;
	/** @var array<int, FaceDetection> */
	private array $previewDetectionsByCluster = [];

	public function __construct(IDBConnection $db, IConfig $config, SettingsService $settingsService, IEventDispatcher $eventDispatcher) {
		parent::__construct($db, 'recognize_face_detections', FaceDetection::class);
		$this->db = $db;
		$this->config = $config;
		$this->settingsService = $settingsService;
		$this->eventDispatcher = $eventDispatcher;
	}

	private function getMinDetectionSize(): float {
		if ($this->settingsService->getSetting('taskprocessing.enabled') === 'true') {
			return ImageFaceRecognitionClassifier::MIN_DETECTION_SIZE;
		}
		return FaceClusterAnalyzer::MIN_DETECTION_SIZE;
	}

	/**
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function find(int $id): FaceDetection {
		$qb = $this->db->getQueryBuilder();
		$qb
			->select(FaceDetection::$columns)
			->from('recognize_face_detections')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));

		return $this->findEntity($qb);
	}

	/**
	 * @param FaceDetection $entity
	 * @throws \OCP\DB\Exception
	 */
	public function insert(Entity $entity): FaceDetection {
		/** @var FaceDetection $entity */
		$qb = $this->db->getQueryBuilder();
		$qb->select(FaceDetection::$columns)
			->from('recognize_face_detections')
			->where($qb->expr()->eq('file_id', $qb->createPositionalParameter($entity->getFileId(), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createPositionalParameter($entity->getUserId(), IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('x', $qb->createPositionalParameter($entity->getX(), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('y', $qb->createPositionalParameter($entity->getY(), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('height', $qb->createPositionalParameter($entity->getHeight(), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('width', $qb->createPositionalParameter($entity->getWidth(), IQueryBuilder::PARAM_INT)));
		$duplicates = $this->findEntities($qb);

		if (empty($duplicates)) {
			return parent::insert($entity);
		}

		return $duplicates[0];
	}

	/**
	 * @throws Exception
	 */
	public function insertWithoutDeduplication(Entity $entity): FaceDetection {
		/** @var FaceDetection $entity */
		return parent::insert($entity);
	}

	/**
	 * @throws \OCP\DB\Exception
	 */
	public function deleteAll(): void {
		$qb = $this->db->getQueryBuilder();
		$count = $qb->delete('recognize_face_detections')
			->executeStatement();
		if ($count > 0) {
			$this->eventDispatcher->dispatchTyped(AuditEventFactory::create(
				Operation::FaceDetectionsDeletedAll,
				'Deleted all %s Recognize face detections',
				['count' => $count],
			));
		}
	}

	/**
	 * @param int $clusterId
	 * @return list<\OCA\Recognize\Db\FaceDetection>
	 * @throws \OCP\DB\Exception
	 */
	public function findByClusterId(int $clusterId) : array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(FaceDetection::$columns)
			->from('recognize_face_detections')
			->where($qb->expr()->eq('cluster_id', $qb->createPositionalParameter($clusterId)));
		return $this->findEntities($qb);
	}

	/**
	 * The largest faces of a cluster, by area.
	 *
	 * @throws \OCP\DB\Exception
	 * @return list<\OCA\Recognize\Db\FaceDetection>
	 */
	public function findLargestByClusterId(int $clusterId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(FaceDetection::$columns)
			->from('recognize_face_detections')
			->where($qb->expr()->eq('cluster_id', $qb->createPositionalParameter($clusterId)))
			->orderBy($qb->createFunction('width * height'), 'DESC')
			->addOrderBy('id', 'ASC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/**
	 * Like findByClusterId(), but without the face vector column. For DAV
	 * listings, where only ids and geometry are needed; the vector is by far
	 * the largest column. Callers that need the vector (e.g. for centroid
	 * calculations) must reload the full detection with find().
	 *
	 * @param int $clusterId
	 * @return list<\OCA\Recognize\Db\FaceDetection>
	 * @throws \OCP\DB\Exception
	 */
	public function findByClusterIdWithoutFaceVector(int $clusterId) : array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(array_values(array_diff(FaceDetection::$columns, ['face_vector'])))
			->from('recognize_face_detections')
			->where($qb->expr()->eq('cluster_id', $qb->createPositionalParameter($clusterId)));
		return $this->findEntities($qb);
	}

	/**
	 * @throws \OCP\DB\Exception
	 */
	public function countByClusterId(int $clusterId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))
			->from('recognize_face_detections')
			->where($qb->expr()->eq('cluster_id', $qb->createPositionalParameter($clusterId)));
		$result = $qb->executeQuery();
		/** @var int|string $count */
		$count = $result->fetch(\PDO::FETCH_COLUMN);
		$result->closeCursor();
		return (int) $count;
	}

	/**
	 * Number of stored detections per cluster of a user, in one grouped query.
	 * Used to prefill the nbItems property of the faces overview without one
	 * query and one permission check per detection during the propfind.
	 *
	 * @return array<int, int> cluster id => detection count
	 * @throws \OCP\DB\Exception
	 */
	public function findClusterDetectionCountsByUserId(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('cluster_id')
			->selectAlias($qb->func()->count('id'), 'detection_count')
			->from('recognize_face_detections')
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId)))
			->andWhere($qb->expr()->gt('cluster_id', $qb->createPositionalParameter(0, IQueryBuilder::PARAM_INT)))
			->groupBy('cluster_id');
		$result = $qb->executeQuery();
		$counts = [];
		foreach ($result->fetchAll() as $row) {
			$counts[(int)$row['cluster_id']] = (int)$row['detection_count'];
		}
		$result->closeCursor();
		return $counts;
	}

	/**
	 * @throws \OCP\DB\Exception
	 * @return list<\OCA\Recognize\Db\FaceDetection>
	 */
	public function findByUserId(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(FaceDetection::$columns)
			->from('recognize_face_detections')
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId)));
		return $this->findEntities($qb);
	}

	/**
	 * @throws \OCP\DB\Exception
	 * @return list<\OCA\Recognize\Db\FaceDetection>
	 */
	public function findByFileId(int $fileId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(FaceDetection::$columns)
			->from('recognize_face_detections')
			->where($qb->expr()->eq('file_id', $qb->createPositionalParameter($fileId, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}

	/**
	 * Which of the given files already have at least one face detection (for any user)
	 *
	 * @param list<int> $fileIds
	 * @return list<int>
	 * @throws \OCP\DB\Exception
	 */
	public function findFileIdsWithDetections(array $fileIds): array {
		$found = [];
		foreach (array_chunk(array_values(array_unique($fileIds)), 1000) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->selectDistinct('file_id')
				->from('recognize_face_detections')
				->where($qb->expr()->in('file_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$result = $qb->executeQuery();
			/** @var list<array{file_id: int|string}> $rows */
			$rows = $result->fetchAll();
			$result->closeCursor();
			foreach ($rows as $row) {
				$found[] = (int)$row['file_id'];
			}
		}
		return $found;
	}

	/**
	 * @throws \OCP\DB\Exception
	 * @return \OCA\Recognize\Db\FaceDetection[]
	 */
	public function findByFileIdAndUser(int $fileId, string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(FaceDetection::$columns)
			->from('recognize_face_detections')
			->where($qb->expr()->eq('file_id', $qb->createPositionalParameter($fileId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)));
		return $this->findEntities($qb);
	}

	/**
	 * @throws \OCP\DB\Exception
	 */
	public function copyDetectionsForFileFromUserToUser(int $fileId, string $fromUser, string $toUser) : void {
		$detections = $this->findByFileIdAndUser($fileId, $fromUser);
		foreach ($detections as $detection) {
			$detectionCopy = new FaceDetection();
			$detectionCopy->setX($detection->getX());
			$detectionCopy->setY($detection->getY());
			$detectionCopy->setVector($detection->getVector());
			$detectionCopy->setFileId($detection->getFileId());
			$detectionCopy->setHeight($detection->getHeight());
			$detectionCopy->setWidth($detection->getWidth());
			$detectionCopy->setUserId($toUser);
			$this->insert($detectionCopy);
		}
	}

	/**
	 * @param int $fileId
	 * @param string[] $userIds
	 * @return void
	 * @throws \OCP\DB\Exception
	 */
	public function removeDetectionsForFileFromUsersNotInList(int $fileId, array $userIds) : void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('recognize_face_detections')
			->where($qb->expr()->eq('file_id', $qb->createPositionalParameter($fileId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->notIn('user_id', $qb->createPositionalParameter($userIds, IQueryBuilder::PARAM_STR_ARRAY)));
		$qb->executeStatement();
	}

	/**
	 * @param \OCA\Recognize\Db\FaceDetection $faceDetection
	 * @param \OCA\Recognize\Db\FaceCluster $faceCluster
	 * @return void
	 * @throws \OCP\DB\Exception
	 */
	public function assocWithCluster(FaceDetection $faceDetection, FaceCluster $faceCluster) {
		$faceDetection->setClusterId($faceCluster->getId());
		$this->update($faceDetection);
	}

	/**
	 * @param int $fileId
	 * @param string $userId
	 * @return list<\OCA\Recognize\Db\FaceDetectionWithTitle>
	 * @throws \OCP\DB\Exception
	 */
	public function findByFileIdWithTitle(int $fileId, string $userId) : array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(array_merge(array_map(fn ($col) => 'd.'.$col, FaceDetection::$columns), ['c.title']))
			->from('recognize_face_detections', 'd')
			->where($qb->expr()->eq('file_id', $qb->createPositionalParameter($fileId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('d.user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)))
			->leftJoin('d', 'recognize_face_clusters', 'c', $qb->expr()->eq('d.cluster_id', 'c.id'));
		/** @var list<\OCA\Recognize\Db\FaceDetectionWithTitle> $entities */
		$entities = $this->findEntities($qb);
		return $entities;
	}

	/**
	 * @param list<int> $fileIds
	 * @param string $userId
	 * @return list<\OCA\Recognize\Db\FaceDetectionWithTitle>
	 * @throws \OCP\DB\Exception
	 */
	public function findByFileIdsWithTitle(array $fileIds, string $userId) : array {
		$entities = [];
		// Chunk to stay well below SQLite's bound-parameter limit
		foreach (array_chunk($fileIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select(array_merge(array_map(fn ($col) => 'd.'.$col, FaceDetection::$columns), ['c.title']))
				->from('recognize_face_detections', 'd')
				->where($qb->expr()->in('file_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($qb->expr()->eq('d.user_id', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)))
				->leftJoin('d', 'recognize_face_clusters', 'c', $qb->expr()->eq('d.cluster_id', 'c.id'));
			/** @var list<\OCA\Recognize\Db\FaceDetectionWithTitle> $chunkEntities */
			$chunkEntities = $this->findEntities($qb);
			array_push($entities, ...$chunkEntities);
		}
		return $entities;
	}

	/**
	 * Like findByFileIdsWithTitle(), but without the face vector column.
	 * The DAV face-detections property does not expose vectors (toArray()
	 * skips them), so DAV listings must not load them from the database.
	 *
	 * @param list<int> $fileIds
	 * @param string $userId
	 * @return list<\OCA\Recognize\Db\FaceDetectionWithTitle>
	 * @throws \OCP\DB\Exception
	 */
	public function findByFileIdsWithTitleWithoutFaceVector(array $fileIds, string $userId) : array {
		$entities = [];
		$columns = array_merge(array_map(fn ($col) => 'd.'.$col, array_values(array_diff(FaceDetection::$columns, ['face_vector']))), ['c.title']);
		// Chunk to stay well below SQLite's bound-parameter limit
		foreach (array_chunk($fileIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select($columns)
				->from('recognize_face_detections', 'd')
				->where($qb->expr()->in('file_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($qb->expr()->eq('d.user_id', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)))
				->leftJoin('d', 'recognize_face_clusters', 'c', $qb->expr()->eq('d.cluster_id', 'c.id'));
			/** @var list<\OCA\Recognize\Db\FaceDetectionWithTitle> $chunkEntities */
			$chunkEntities = $this->findEntities($qb);
			array_push($entities, ...$chunkEntities);
		}
		return $entities;
	}

	/**
	 * @param int $fileId
	 * @param string $userId
	 * @return list<\OCA\Recognize\Db\FaceDetectionWithTitle>
	 * @throws \OCP\DB\Exception
	 */
	public function findByFileIdWithTitleWithoutFaceVector(int $fileId, string $userId) : array {
		return $this->findByFileIdsWithTitleWithoutFaceVector([$fileId], $userId);
	}

	/**
	 * @return list<string>
	 * @throws \OCP\DB\Exception
	 */
	public function findUserIds() :array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('d.user_id')
			->from('recognize_face_detections', 'd');
		/** @var list<string> */
		$list = $qb->executeQuery()->fetchAll(\PDO::FETCH_COLUMN);
		return $list;
	}

	/**
	 * @param string $userId
	 * @return \OCA\Recognize\Db\FaceDetection[]
	 * @throws \OCP\DB\Exception
	 */
	public function findUnclusteredByUserId(string $userId, int $limit = 0, float $minHeight = 0, float $minWidth = 0) : array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(FaceDetection::$columns)
			->from('recognize_face_detections')
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId)))
			->andWhere($qb->expr()->gte('height', $qb->createPositionalParameter($minHeight)))
			->andWhere($qb->expr()->gte('width', $qb->createPositionalParameter($minWidth)))
			->andWhere($qb->expr()->isNull('cluster_id'));
		if ($limit > 0) {
			$qb->setMaxResults($limit);
		}
		return $this->findEntities($qb);
	}

	/**
	 * @param string $userId
	 * @return \OCA\Recognize\Db\FaceDetection[]
	 * @throws \OCP\DB\Exception
	 */
	public function findRejectedByUserId(string $userId) : array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(FaceDetection::$columns)
			->from('recognize_face_detections')
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId)))
			->andWhere($qb->expr()->eq('cluster_id', $qb->createPositionalParameter(-1)));
		return $this->findEntities($qb);
	}

	/**
	 * Like findRejectedByUserId(), but without the face vector column.
	 * For DAV listings; see findByClusterIdWithoutFaceVector().
	 *
	 * @param string $userId
	 * @return \OCA\Recognize\Db\FaceDetection[]
	 * @throws \OCP\DB\Exception
	 */
	public function findRejectedByUserIdWithoutFaceVector(string $userId) : array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(array_values(array_diff(FaceDetection::$columns, ['face_vector'])))
			->from('recognize_face_detections')
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId)))
			->andWhere($qb->expr()->eq('cluster_id', $qb->createPositionalParameter(-1)));
		return $this->findEntities($qb);
	}

	/**
	 * @param int $clusterId
	 * @param int $n
	 * @param int $minHeight
	 * @param int $minWidth
	 * @return FaceDetection[]
	 * @throws \OCP\DB\Exception
	 */
	public function findClusterSample(int $clusterId, int $n, int $minHeight = 0, int $minWidth = 0): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(FaceDetection::$columns)
			->from('recognize_face_detections', 'd')
			->where($qb->expr()->eq('cluster_id', $qb->createPositionalParameter($clusterId)))
			->andWhere($qb->expr()->gte('height', $qb->createPositionalParameter($minHeight)))
			->andWhere($qb->expr()->gte('width', $qb->createPositionalParameter($minWidth)))
			->orderBy(
				$qb->createFunction(
					$this->config->getSystemValue('dbtype', 'sqlite') === 'mysql'
						? 'RAND()'
						: 'RANDOM()'
				)
			)
			->setMaxResults($n);
		return $this->findEntities($qb);
	}

	/**
	 * @param string $userId
	 * @param int $n
	 * @param float $minHeight
	 * @param float $minWidth
	 * @return FaceDetection[]
	 * @throws \OCP\DB\Exception
	 */
	public function sampleRejectedDetectionsByUserId(string $userId, int $n, float $minHeight = 0, float $minWidth = 0): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(FaceDetection::$columns)
			->from('recognize_face_detections', 'd')
			->where($qb->expr()->eq('cluster_id', $qb->createPositionalParameter(-1)))
			->andWhere($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId)))
			->andWhere($qb->expr()->gte('height', $qb->createPositionalParameter($minHeight)))
			->andWhere($qb->expr()->gte('width', $qb->createPositionalParameter($minWidth)))
			->orderBy(
				$qb->createFunction(
					$this->config->getSystemValue('dbtype', 'sqlite') === 'mysql'
						? 'RAND()'
						: 'RANDOM()'
				)
			)
			->setMaxResults($n);
		return $this->findEntities($qb);
	}

	public function removeAllClusters(): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('recognize_face_detections')
			->set('cluster_id', $qb->createPositionalParameter(null))
			->where($qb->expr()->isNotNull('cluster_id'));
		$qb->executeStatement();
	}

	/**
	 * Like find(), but without the face vector column. For validating
	 * references to a detection (e.g. a stored preview reference) without
	 * loading the largest column.
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function findWithoutFaceVector(int $id) : FaceDetection {
		$qb = $this->db->getQueryBuilder();
		$qb->select(array_values(array_diff(FaceDetection::$columns, ['face_vector'])))
			->from('recognize_face_detections')
			->where($qb->expr()->eq('id', $qb->createPositionalParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/**
	 * The best detection for a person's preview image: largest face that
	 * fits fully into the photo, falling back to the largest face overall.
	 *
	 * The result is memoized per mapper instance (per request): a person's
	 * overview asks for every cluster's preview, and repeated propfinds in
	 * the same request must not re-run the query. The face vector is not
	 * loaded; callers only need geometry and ids.
	 *
	 * @throws \OCP\DB\Exception
	 */
	public function findDetectionForPreviewImageByClusterId(int $clusterId) : FaceDetection {
		if (isset($this->previewDetectionsByCluster[$clusterId])) {
			return $this->previewDetectionsByCluster[$clusterId];
		}

		$columns = array_map(fn ($col) => 'd.'.$col, array_values(array_diff(FaceDetection::$columns, ['face_vector'])));
		// No GROUP BY: grouping by the primary key was a no-op and breaks
		// on MariaDB/MySQL with ONLY_FULL_GROUP_BY when not every column
		// is functionally dependent on it.
		$qb = $this->db->getQueryBuilder();
		$qb->select($columns)
			->from('recognize_face_detections', 'd')
			->where($qb->expr()->eq('d.cluster_id', $qb->createPositionalParameter($clusterId)))
			->andWhere($qb->expr()->gt($qb->createFunction('d.x - d.width * 0.5'), $qb->createFunction('0')))
			->andWhere($qb->expr()->gt($qb->createFunction('d.y - d.height * 0.5'), $qb->createFunction('0')))
			->andWhere($qb->expr()->gt($qb->createFunction('1 - (d.x + d.width) - d.width * 0.5'), $qb->createFunction('0')))
			->andWhere($qb->expr()->gt($qb->createFunction('1 - (d.y + d.height) - d.height * 0.5'), $qb->createFunction('0')))
			->addOrderBy($qb->createFunction('d.width * d.height'), 'DESC')
			->addOrderBy('d.id', 'ASC')
			->setMaxResults(1);
		try {
			$detection = $this->findEntity($qb);
		} catch (DoesNotExistException $e) {
			$qb = $this->db->getQueryBuilder();
			$qb->select($columns)
				->from('recognize_face_detections', 'd')
				->where($qb->expr()->eq('d.cluster_id', $qb->createPositionalParameter($clusterId)))
				->addOrderBy($qb->createFunction('d.width * d.height'), 'DESC')
				->addOrderBy('d.id', 'ASC')
				->setMaxResults(1);
			$detection = $this->findEntity($qb);
		}

		$this->previewDetectionsByCluster[$clusterId] = $detection;
		return $detection;
	}

	/**
	 * Drop the memoized preview detection of a cluster so the next lookup
	 * re-runs the selection query. Used when a stored preview reference
	 * turned out to be stale (its detection moved or was deleted).
	 */
	public function invalidatePreviewDetectionCache(int $clusterId): void {
		unset($this->previewDetectionsByCluster[$clusterId]);
	}

	/**
	 * File ids of all detections of a cluster, one entry per detection.
	 * For permission-checked counting without loading entities.
	 *
	 * @return list<int>
	 * @throws \OCP\DB\Exception
	 */
	public function findFileIdsByClusterId(int $clusterId) : array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('file_id')
			->from('recognize_face_detections')
			->where($qb->expr()->eq('cluster_id', $qb->createPositionalParameter($clusterId)));
		$result = $qb->executeQuery();
		/** @var list<int|string> $fileIds */
		$fileIds = $result->fetchAll(\PDO::FETCH_COLUMN);
		$result->closeCursor();
		return array_map('intval', $fileIds);
	}

	/**
	 * File ids of all rejected detections of a user, one entry per detection.
	 *
	 * @return list<int>
	 * @throws \OCP\DB\Exception
	 */
	public function findRejectedFileIdsByUserId(string $userId) : array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('file_id')
			->from('recognize_face_detections')
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId)))
			->andWhere($qb->expr()->eq('cluster_id', $qb->createPositionalParameter(-1)));
		$result = $qb->executeQuery();
		/** @var list<int|string> $fileIds */
		$fileIds = $result->fetchAll(\PDO::FETCH_COLUMN);
		$result->closeCursor();
		return array_map('intval', $fileIds);
	}

	public function countUnclustered(): int {
		$minDetectionSize = $this->getMinDetectionSize();
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))
			->from('recognize_face_detections')
			->where($qb->expr()->isNull('cluster_id'))
			->andWhere($qb->expr()->gte('height', $qb->createPositionalParameter($minDetectionSize)))
			->andWhere($qb->expr()->gte('width', $qb->createPositionalParameter($minDetectionSize)));
		$result = $qb->executeQuery();
		/** @var int|string $count */
		$count = $result->fetch(\PDO::FETCH_COLUMN);
		$result->closeCursor();
		return (int) $count;
	}

	/**
	 * @return array<string>
	 * @throws \OCP\DB\Exception
	 */
	public function getUsersForUnclustered(): array {
		$minDetectionSize = $this->getMinDetectionSize();
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('user_id')
			->from('recognize_face_detections')
			->where($qb->expr()->isNull('cluster_id'))
			->andWhere($qb->expr()->gte('height', $qb->createPositionalParameter($minDetectionSize)))
			->andWhere($qb->expr()->gte('width', $qb->createPositionalParameter($minDetectionSize)));
		$result = $qb->executeQuery();
		/** @var array<string> $users */
		$users = $result->fetchAll(\PDO::FETCH_COLUMN);
		$result->closeCursor();
		return $users;
	}

	protected function mapRowToEntity(array $row): Entity {
		try {
			return parent::mapRowToEntity($row);
		} catch (\Exception $e) {
			$entity = FaceDetectionWithTitle::fromRow($row);
			if ($entity->getTitle() === '') {
				$entity->setTitle((string) $entity->getClusterId());
			}
			return $entity;
		}
	}
}
