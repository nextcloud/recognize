<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
namespace OCA\Recognize\Tests\Service;

use OCA\Recognize\Service\StorageService;
use PHPUnit\Framework\TestCase;

final class StorageServiceLikePatternTest extends TestCase {
	/**
	 * @dataProvider patternProvider
	 */
	public function testIgnorePathLikePattern(string $path, string $expected): void {
		$method = new \ReflectionMethod(StorageService::class, 'ignorePathLikePattern');
		$method->setAccessible(true);
		$this->assertSame($expected, $method->invoke(null, $path));
	}

	/**
	 * @return iterable<string, array{string, string}>
	 */
	public static function patternProvider(): iterable {
		yield 'plain folder' => ['folder', 'folder/%'];
		yield 'nested folder' => ['a/b/c', 'a/b/c/%'];
		yield 'root marker excludes everything' => ['', '%'];
		yield 'percent is escaped' => ['100%_done', '100\\%\\_done/%'];
		yield 'underscore is escaped' => ['under_score', 'under\\_score/%'];
		yield 'backslash is escaped' => ['a\\b', 'a\\\\b/%'];
	}
}
