<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Recognize\Tests\Service;

use OCA\Recognize\Service\ProcessingErrors;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\StorageNotAvailableException;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Log\BeforeMessageLoggedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class ProcessingErrorsTest extends TestCase {
	private array $ids = [];
	private ProcessingErrors $errors;
	private IUserFolder&MockObject $folder;
	private IRootFolder&MockObject $root;

	protected function setUp(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getAppValueArray')->willReturnCallback(fn () => $this->ids);
		$config->method('setAppValueArray')->willReturnCallback(function (string $key, array $value): bool {
			$this->ids = $value;
			return true;
		});
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('admin');
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$this->folder = $this->createMock(IUserFolder::class);
		$this->root = $this->createMock(IRootFolder::class);
		$this->root->expects(self::never())->method('getFirstNodeById');
		$this->errors = new ProcessingErrors($config, $this->root, $session);
	}

	public function testOnlyExplicitBackendFailuresAreRecorded(): void {
		$message = 'Failed to download file 101 for task 42: failed';
		$this->errors->record(new BeforeMessageLoggedEvent('other', 3, ['message' => $message]));
		$this->errors->record(new BeforeMessageLoggedEvent('recognize_backend', 3, ['message' => 'Task 42 done']));
		self::assertSame([], $this->errors->getFiles());

		foreach ([$message, 'Failed to load file 102 for task 42: invalid image', "Processor failed on file 103 (task 42): error\ntrace", $message] as $entry) {
			$this->errors->record(new BeforeMessageLoggedEvent('recognize_backend', 3, ['message' => $entry]));
		}
		self::assertSame([101, 103, 102], $this->ids);
	}

	public function testHistoryIsBounded(): void {
		for ($id = 1; $id <= 55; $id++) {
			$this->errors->record(new BeforeMessageLoggedEvent('recognize_backend', 3, ['message' => "Failed to load file $id for task 42: invalid"]));
		}
		self::assertSame(range(55, 6), $this->ids);
	}

	public function testUnavailableUserFolderStillShowsIds(): void {
		$this->ids = [101];
		$this->root->method('getUserFolder')->willThrowException($this->createStub(StorageNotAvailableException::class));
		self::assertSame([['id' => 101, 'path' => null]], $this->errors->getFiles());
	}

	public function testOnlyReadableFilesHavePaths(): void {
		$this->root->method('getUserFolder')->with('admin')->willReturn($this->folder);
		$this->ids = [11, 12, 13, 14];
		$file = $this->createStub(File::class);
		$file->method('isReadable')->willReturn(true);
		$file->method('getPath')->willReturn('/admin/files/Photos/test.jpg');
		$hidden = $this->createMock(File::class);
		$hidden->method('isReadable')->willReturn(false);
		$hidden->expects(self::never())->method('getPath');
		$unavailable = $this->createStub(StorageNotAvailableException::class);
		$this->folder->method('getFirstNodeById')->willReturnCallback(static fn (int $id) => match ($id) {
			11 => null,
			12 => $hidden,
			13 => throw $unavailable,
			14 => $file,
		});
		$this->folder->method('getRelativePath')->with('/admin/files/Photos/test.jpg')->willReturn('/Photos/test.jpg');
		self::assertSame([
			['id' => 11, 'path' => null],
			['id' => 12, 'path' => null],
			['id' => 13, 'path' => null],
			['id' => 14, 'path' => '/Photos/test.jpg'],
		], $this->errors->getFiles());
	}
}
