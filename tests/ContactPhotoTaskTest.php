<?php

/*
 * Copyright (c) 2026 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */

use OCA\Recognize\AppInfo\Application;
use OCA\Recognize\Db\ContactFace;
use OCA\Recognize\Db\ContactFaceMapper;
use OCA\Recognize\Service\ContactPhotoAnalyzer;
use OCA\Recognize\Service\ContactPhotoTaskService;
use OCA\Recognize\TaskProcessing\ImageFaceRecognitionTaskType;
use OCP\Files\IRootFolder;
use OCP\TaskProcessing\Task;
use Test\TestCase;

/**
 * @group DB
 */
class ContactPhotoTaskTest extends TestCase {
	public const TEST_USER1 = 'test-user-contact-photo-task';

	private ContactFaceMapper $contactFaceMapper;
	private ContactPhotoTaskService $taskService;
	private ContactPhotoAnalyzer $analyzer;
	private IRootFolder $rootFolder;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$backend = new \Test\Util\User\Dummy();
		$backend->createUser(self::TEST_USER1, self::TEST_USER1);
		\OC::$server->get(\OCP\IUserManager::class)->registerBackend($backend);
	}

	public function setUp(): void {
		parent::setUp();
		$this->contactFaceMapper = \OC::$server->get(ContactFaceMapper::class);
		$this->taskService = \OC::$server->get(ContactPhotoTaskService::class);
		$this->analyzer = \OC::$server->get(ContactPhotoAnalyzer::class);
		$this->rootFolder = \OC::$server->get(IRootFolder::class);
		$this->contactFaceMapper->deleteByUserId(self::TEST_USER1);
	}

	private function createPendingFace(string $uid, string $hash): ContactFace {
		$face = new ContactFace();
		$face->setUserId(self::TEST_USER1);
		$face->setAddressBook('contacts');
		$face->setContactUid($uid);
		$face->setPhotoHash($hash);
		$face->setVector(null);
		$face->setFaceCount(ContactFace::FACE_COUNT_PENDING);
		return $this->contactFaceMapper->insert($face);
	}

	private function handOver(ContactFace $face): int {
		$userFolder = $this->rootFolder->getUserFolder(self::TEST_USER1);
		$folder = $userFolder->nodeExists(ContactPhotoTaskService::FOLDER_NAME)
			? $userFolder->get(ContactPhotoTaskService::FOLDER_NAME)
			: $userFolder->newFolder(ContactPhotoTaskService::FOLDER_NAME);
		return $folder->newFile($face->getId() . '-' . $face->getPhotoHash() . '.jpg', 'jpeg')->getId();
	}

	/**
	 * @param list<int> $fileIds
	 * @param list<string> $results
	 */
	private function createTask(array $fileIds, array $results): Task {
		$task = new Task(ImageFaceRecognitionTaskType::ID, ['input' => $fileIds], Application::APP_ID, self::TEST_USER1, ContactPhotoTaskService::CUSTOM_ID);
		$task->setOutput(['output' => $results]);
		return $task;
	}

	public function testResultIsStoredForThePendingFaceAndFileIsDeleted(): void {
		$vector = array_fill(0, 512, 0.25);
		$face = $this->createPendingFace('alice', sha1('alice'));
		$fileId = $this->handOver($face);

		$this->taskService->handleSuccess($this->createTask([$fileId], [
			json_encode(['x' => 0.1, 'y' => 0.1, 'width' => 0.5, 'height' => 0.5, 'score' => 0.9, 'vector' => $vector]),
		]));

		$stored = $this->contactFaceMapper->findById(self::TEST_USER1, $face->getId());
		$this->assertFalse($stored->isPending());
		$this->assertSame(1, $stored->getFaceCount());
		$this->assertEquals($vector, $stored->getVector());
		$this->assertNull($this->rootFolder->getUserFolder(self::TEST_USER1)->getFirstNodeById($fileId));
	}

	public function testResultForChangedPhotoIsDiscarded(): void {
		$face = $this->createPendingFace('bob', sha1('old photo'));
		$fileId = $this->handOver($face);
		$face->setPhotoHash(sha1('new photo'));
		$this->contactFaceMapper->update($face);

		$this->taskService->handleSuccess($this->createTask([$fileId], [json_encode(array_fill(0, 512, 0.25))]));

		$this->assertTrue($this->contactFaceMapper->findById(self::TEST_USER1, $face->getId())->isPending());
	}

	public function testFailureDeletesTheFilesAndKeepsTheFacePending(): void {
		$face = $this->createPendingFace('carol', sha1('carol'));
		$fileId = $this->handOver($face);

		$this->taskService->handleFailure($this->createTask([$fileId], []));

		$this->assertTrue($this->contactFaceMapper->findById(self::TEST_USER1, $face->getId())->isPending());
		$this->assertNull($this->rootFolder->getUserFolder(self::TEST_USER1)->getFirstNodeById($fileId));
	}

	public function testOtherFilesOfTheUserAreNeverDeleted(): void {
		$file = $this->rootFolder->getUserFolder(self::TEST_USER1)->newFile('holiday-' . uniqid() . '.jpg', 'jpeg');

		$this->taskService->handleFailure($this->createTask([$file->getId()], []));

		$this->assertNotNull($this->rootFolder->getUserFolder(self::TEST_USER1)->getFirstNodeById($file->getId()));
		$file->delete();
	}

	public function testBareVectorIsUsed(): void {
		$vector = array_fill(0, 512, 0.5);
		$result = $this->analyzer->pickFaceFromTaskResult(json_encode($vector));
		$this->assertSame(1, $result['faceCount']);
		$this->assertEquals($vector, $result['vector']);
	}

	public function testSeveralBareVectorsAreAmbiguous(): void {
		$line = json_encode(array_fill(0, 512, 0.5));
		$result = $this->analyzer->pickFaceFromTaskResult($line . "\n" . $line);
		$this->assertSame(2, $result['faceCount']);
		$this->assertNull($result['vector']);
	}

	public function testDominantFaceIsPicked(): void {
		$large = array_fill(0, 512, 0.1);
		$small = array_fill(0, 512, 0.9);
		$result = $this->analyzer->pickFaceFromTaskResult(
			json_encode(['width' => 0.1, 'height' => 0.1, 'score' => 0.9, 'vector' => $small]) . "\n"
			. json_encode(['width' => 0.5, 'height' => 0.5, 'score' => 0.9, 'vector' => $large])
		);
		$this->assertSame(2, $result['faceCount']);
		$this->assertEquals($large, $result['vector']);
	}

	public function testFacesWithLowScoreAreIgnored(): void {
		$result = $this->analyzer->pickFaceFromTaskResult(json_encode(['width' => 0.5, 'height' => 0.5, 'score' => 0.1, 'vector' => array_fill(0, 512, 0.5)]));
		$this->assertSame(0, $result['faceCount']);
		$this->assertNull($result['vector']);
	}
}
