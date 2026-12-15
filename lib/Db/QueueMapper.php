<?php

/*
 * Copyright (c) 2022 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
declare(strict_types=1);
namespace OCA\Recognize\Db;

use OCA\Recognize\Classifiers\Audio\MusicnnClassifier;
use OCA\Recognize\Classifiers\Images\ClusteringFaceClassifier;
use OCA\Recognize\Classifiers\Images\ImagenetClassifier;
use OCA\Recognize\Classifiers\Images\LandmarksClassifier;
use OCA\Recognize\Classifiers\Video\MovinetClassifier;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<QueueFile>
 */
final class QueueMapper extends QBMapper {
	public const MODELS = [
		ImagenetClassifier::MODEL_NAME,
		ClusteringFaceClassifier::MODEL_NAME,
		LandmarksClassifier::MODEL_NAME,
		MovinetClassifier::MODEL_NAME,
		MusicnnClassifier::MODEL_NAME
	];

	/**
	 * @var IDBConnection $db
	 */
	protected $db;

	public function __construct(IDBConnection $db) {
		parent::__construct($db, '', QueueFile::class);
	}

	public function getTableName():string {
		throw new \Exception('Invalid invocation: This class handles multiple tables');
	}

	private function getQueueTable(string $model): string {
		return 'recognize_queue_'.$model;
	}

	/**
	 * @param string $model
	 * @param int $storageId
	 * @param int $n
	 * @return list<\OCA\Recognize\Db\QueueFile>
	 * @throws \OCP\DB\Exception
	 */
	public function getFromQueue(string $model, int $storageId, int $rootId, int $n) : array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(QueueFile::$columns)
			->from($this->getQueueTable($model))
			->where($qb->expr()->eq('storage_id', $qb->createPositionalParameter($storageId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('root_id', $qb->createPositionalParameter($rootId, IQueryBuilder::PARAM_INT)))
			// FIFO: oldest queued file first. Without an ORDER BY the
			// database returns batches in arbitrary order, and a file that
			// keeps losing the race can be starved by newer arrivals.
			->orderBy('id', 'ASC')
			->setMaxResults($n);

		return $this->findEntities($qb);
	}

	/**
	 * @param string $model
	 * @param \OCA\Recognize\Db\QueueFile $file
	 * @return void
	 * @throws \OCP\DB\Exception
	 */
	public function removeFromQueue(string $model, QueueFile $file) : void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getQueueTable($model))
			->where($qb->expr()->eq('id', $qb->createPositionalParameter($file->getId())))
			->executeStatement();
	}

	/**
	 * Remove multiple queue items in a single statement per chunk.
	 *
	 * Deleting files one-by-one issues one write transaction per file, which on
	 * SQLite serializes against every other DB user and can stall for minutes
	 * when a large batch is dropped. Batching keeps it to a handful of writes.
	 *
	 * @param string $model
	 * @param list<int> $ids
	 * @return void
	 * @throws \OCP\DB\Exception
	 */
	public function removeFromQueueByIds(string $model, array $ids) : void {
		if (count($ids) === 0) {
			return;
		}
		// Chunk to stay well below SQLite's bound-parameter limit
		foreach (array_chunk($ids, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($this->getQueueTable($model))
				->where($qb->expr()->in('id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();
		}
	}

	/**
	 * @param int $fileId
	 * @return void
	 * @throws \OCP\DB\Exception
	 */
	public function removeFileFromAllQueues(int $fileId) : void {
		foreach (self::MODELS as $model) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($this->getQueueTable($model))
				->where($qb->expr()->eq('file_id', $qb->createPositionalParameter($fileId)))
				->executeStatement();
		}
	}

	/**
	 * @param string $model
	 * @param \OCA\Recognize\Db\QueueFile $file
	 * @return bool
	 */
	public function existsQueueItem(string $model, QueueFile $file) : bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select(QueueFile::$columns)
			->from($this->getQueueTable($model))
			->where($qb->expr()->eq('file_id', $qb->createPositionalParameter($file->getFileId(), IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);

		try {
			$this->findEntity($qb);
			return true;
		} catch (DoesNotExistException $e) {
			return false;
		} catch (MultipleObjectsReturnedException $e) {
			return true;
		} catch (Exception $e) {
			return false;
		}
	}

	/**
	 * @param string $model
	 * @param \OCA\Recognize\Db\QueueFile $file
	 * @return \OCA\Recognize\Db\QueueFile
	 * @throws \OCP\DB\Exception
	 */
	/**
	 * File ids of the given ids that are already in the queue of the model,
	 * in one query per chunk (instead of one EXISTS query per file).
	 *
	 * @param string $model
	 * @param list<int> $fileIds
	 * @return list<int>
	 * @throws \OCP\DB\Exception
	 */
	public function findExistingFileIds(string $model, array $fileIds) : array {
		$fileIds = array_values(array_unique(array_map('intval', $fileIds)));
		if ($fileIds === []) {
			return [];
		}
		$found = [];
		// Chunk to stay well below SQLite's bound-parameter limit
		foreach (array_chunk($fileIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$result = $qb->selectDistinct('file_id')
				->from($this->getQueueTable($model))
				->where($qb->expr()->in('file_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->executeQuery();
			/** @var list<int|string> $rows */
			$rows = $result->fetchAll(\PDO::FETCH_COLUMN);
			$result->closeCursor();
			$found = array_merge($found, array_map('intval', $rows));
		}
		return array_values(array_unique($found));
	}

	/**
	 * Insert multiple queue items in multi-row INSERT statements
	 * (one statement per chunk instead of one per file).
	 *
	 * Callers are responsible for filtering out files that are already
	 * queued (see findExistingFileIds()).
	 *
	 * @param string $model
	 * @param list<\OCA\Recognize\Db\QueueFile> $files
	 * @throws \OCP\DB\Exception
	 */
	public function insertIntoQueueBatch(string $model, array $files) : void {
		// Chunk rows to stay well below SQLite's bound-parameter limit
		// (4 parameters per row).
		// The query builder's values() only supports a single row per
		// INSERT on the DBAL version Nextcloud ships, so build one
		// multi-row statement per chunk and bind it through prepare().
		// (*PREFIX* is replaced by the connection, as for raw queries
		// elsewhere in Nextcloud core.)
		foreach (array_chunk($files, 100) as $chunk) {
			$rows = [];
			$values = [];
			foreach ($chunk as $i => $file) {
				$rows[] = "(:qf$i, :qs$i, :qr$i, :qu$i)";
				$values["qf$i"] = [$file->getFileId(), IQueryBuilder::PARAM_INT];
				$values["qs$i"] = [$file->getStorageId(), IQueryBuilder::PARAM_INT];
				$values["qr$i"] = [$file->getRootId(), IQueryBuilder::PARAM_INT];
				$values["qu$i"] = [$file->getUpdate(), IQueryBuilder::PARAM_BOOL];
			}
			$statement = $this->db->prepare(
				'INSERT INTO `*PREFIX*' . $this->getQueueTable($model) . '` (`file_id`, `storage_id`, `root_id`, `update`) VALUES ' . implode(', ', $rows)
			);
			foreach ($values as $name => [$value, $type]) {
				$statement->bindValue(':' . $name, $value, $type);
			}
			$statement->execute()->closeCursor();
		}
	}

	public function insertIntoQueue(string $model, QueueFile $file) : QueueFile {
		$qb = $this->db->getQueryBuilder();
		$qb->insert($this->getQueueTable($model))
			->values([
				'file_id' => $qb->createPositionalParameter($file->getFileId(), IQueryBuilder::PARAM_INT),
				'storage_id' => $qb->createPositionalParameter($file->getStorageId(), IQueryBuilder::PARAM_INT),
				'root_id' => $qb->createPositionalParameter($file->getRootId(), IQueryBuilder::PARAM_INT),
				'update' => $qb->createPositionalParameter($file->getUpdate(), IQueryBuilder::PARAM_BOOL)
			])
			->executeStatement();
		$insertedFile = clone $file;
		$insertedFile->setId($qb->getLastInsertId());
		return $insertedFile;
	}

	/**
	 * @return int the number of removed queue entries
	 * @throws \OCP\DB\Exception
	 */
	public function clearQueue(string $model): int {
		$qb = $this->db->getQueryBuilder();
		return $qb->delete($this->getQueueTable($model))->executeStatement();
	}

	/**
	 * @param string $model
	 *
	 * @throws \OCP\DB\Exception
	 */
	public function count(string $model): int {
		$qb = $this->db->getQueryBuilder();
		$result = $qb->select($qb->func()->count('id'))
			->from($this->getQueueTable($model))
			->executeQuery();
		return (int)$result->fetchOne();
	}
}
