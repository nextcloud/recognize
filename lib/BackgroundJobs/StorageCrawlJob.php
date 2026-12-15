<?php

/*
 * Copyright (c) 2021-2022 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
declare(strict_types=1);
namespace OCA\Recognize\BackgroundJobs;

use OCA\Recognize\Classifiers\Audio\MusicnnClassifier;
use OCA\Recognize\Classifiers\Images\ClusteringFaceClassifier;
use OCA\Recognize\Classifiers\Images\ImagenetClassifier;
use OCA\Recognize\Classifiers\Images\LandmarksClassifier;
use OCA\Recognize\Classifiers\Video\MovinetClassifier;
use OCA\Recognize\Db\QueueFile;
use OCA\Recognize\Service\Logger;
use OCA\Recognize\Service\QueueService;
use OCA\Recognize\Service\StorageService;
use OCA\Recognize\Service\TagManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use OCP\DB\Exception;
use Psr\Log\LoggerInterface;

final class StorageCrawlJob extends QueuedJob {
	public const BATCH_SIZE = 2000;
	private LoggerInterface $logger;
	private QueueService $queue;
	private IJobList $jobList;
	private TagManager $tagManager;
	private StorageService $storageService;

	public function __construct(ITimeFactory $timeFactory, Logger $logger, QueueService $queue, IJobList $jobList, TagManager $tagManager, StorageService $storageService) {
		parent::__construct($timeFactory);
		$this->logger = $logger;
		$this->queue = $queue;
		$this->jobList = $jobList;
		$this->tagManager = $tagManager;
		$this->storageService = $storageService;
	}

	/**
	 * @param array{storage_id:int, root_id:int, override_root:int, last_file_id:int, models?: list<string>} $argument
	 */
	protected function run($argument): void {
		$storageId = $argument['storage_id'];
		$rootId = $argument['root_id'];
		$overrideRoot = $argument['override_root'];
		$lastFileId = $argument['last_file_id'];
		/**
		 * @var list<string> $models
		 */
		$models = $argument['models'] ?? [
			ClusteringFaceClassifier::MODEL_NAME,
			ImagenetClassifier::MODEL_NAME,
			LandmarksClassifier::MODEL_NAME,
			MovinetClassifier::MODEL_NAME,
			MusicnnClassifier::MODEL_NAME,
		];

		// Remove current iteration
		$this->jobList->remove(self::class, $argument);

		// Collect the page first and queue it in batches per model (one
		// existence query and multi-row inserts instead of per-file round
		// trips). The landmarks precondition tags for the whole page are
		// also fetched in one call below.
		/** @var array<string, list<QueueFile>> $byModel */
		$byModel = [];
		/** @var list<QueueFile> $landmarkCandidates */
		$landmarkCandidates = [];
		$lastFileIdOfPage = null;
		foreach ($this->storageService->getFilesInMount($storageId, $overrideRoot, $models, $lastFileId, self::BATCH_SIZE) as $file) {
			$lastFileIdOfPage = $file['fileid'];
			$queueFile = new QueueFile();
			$queueFile->setStorageId($storageId);
			$queueFile->setRootId($rootId);
			$queueFile->setFileId($file['fileid']);
			$queueFile->setUpdate(false);
			if ($file['image']) {
				if (in_array(ImagenetClassifier::MODEL_NAME, $models, true)) {
					$byModel[ImagenetClassifier::MODEL_NAME][] = $queueFile;
				} elseif (in_array(LandmarksClassifier::MODEL_NAME, $models, true)) {
					// Landmarks without Imagenet runs only on files that
					// Imagenet already tagged with a precondition tag.
					$landmarkCandidates[] = $queueFile;
				}
				if (in_array(ClusteringFaceClassifier::MODEL_NAME, $models, true)) {
					$byModel[ClusteringFaceClassifier::MODEL_NAME][] = $queueFile;
				}
			}
			// As before, video/audio queueing is not restricted to $models
			// here; QueueService drops files of disabled models itself.
			if ($file['video']) {
				$byModel[MovinetClassifier::MODEL_NAME][] = $queueFile;
			}
			if ($file['audio']) {
				$byModel[MusicnnClassifier::MODEL_NAME][] = $queueFile;
			}
		}

		$resumeAfterId = $lastFileIdOfPage;
		try {
			if ($landmarkCandidates !== []) {
				$tags = $this->tagManager->getTagsForFiles(array_map(static fn (QueueFile $file): string => (string)$file->getFileId(), $landmarkCandidates));
				foreach ($landmarkCandidates as $queueFile) {
					$fileTags = $tags[$queueFile->getFileId()] ?? [];
					$hasPreconditionTag = false;
					foreach ($fileTags as $tag) {
						if (in_array($tag->getName(), LandmarksClassifier::PRECONDITION_TAGS, true)) {
							$hasPreconditionTag = true;
							break;
						}
					}
					if ($hasPreconditionTag) {
						$byModel[LandmarksClassifier::MODEL_NAME][] = $queueFile;
					}
				}
			}
			foreach ($byModel as $model => $queueFiles) {
				$this->queue->insertIntoQueueBatch($model, $queueFiles);
			}
		} catch (Exception $e) {
			// Don't abort the whole crawl on a transient insert failure
			// (e.g. "database is locked" under WAL contention): resume from
			// before this page so the next run re-processes it (batch
			// inserts deduplicate already-queued files) instead of
			// orphaning all remaining files of the page.
			$this->logger->error('Failed to add files to queue', ['exception' => $e]);
			$resumeAfterId = $lastFileId;
		}

		if ($resumeAfterId !== null) {
			// Schedule next iteration
			$this->jobList->add(self::class, [
				'storage_id' => $storageId,
				'root_id' => $rootId,
				'override_root' => $overrideRoot,
				'last_file_id' => $resumeAfterId,
				'models' => $models,
			]);
		}
	}
}
