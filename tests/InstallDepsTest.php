<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
namespace OCA\Recognize\Tests;

use OCA\Recognize\Migration\InstallDeps;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Http\Client\IClientService;
use OCP\IBinaryFinder;
use OCP\IConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Exercises InstallDeps::run() with a fake node binary that records every
 * install script it is asked to execute instead of downloading anything.
 */
final class InstallDepsTest extends TestCase {
	private string $appRoot;
	private string $logFile;
	private string $fakeNode;

	private IAppConfig&MockObject $appConfig;
	private IOutput&MockObject $output;

	protected function setUp(): void {
		parent::setUp();
		$this->appRoot = \dirname(__DIR__);
		$this->logFile = \tempnam(\sys_get_temp_dir(), 'recognize-installdeps-');
		$this->fakeNode = \tempnam(\sys_get_temp_dir(), 'recognize-fakenode-');
		$script = <<<'SCRIPT'
#!/bin/sh
if [ "$1" = "--version" ]; then
	echo "fake-node 1.0.0"
	exit 0
fi
echo "$PWD :: $*" >> "LOGFILE_PATH"
case "$*" in
	*tfjs-node-gpu*)
		if [ "$RECOGNIZE_TEST_GPU_FAIL" = "1" ]; then
			exit 1
		fi
		;;
	*tfjs-node/scripts/install.js*)
		if [ "$RECOGNIZE_TEST_CPU_FAIL" = "1" ]; then
			exit 1
		fi
		;;
esac
exit 0
SCRIPT;
		\file_put_contents($this->fakeNode, \str_replace('LOGFILE_PATH', $this->logFile, $script));
		\chmod($this->fakeNode, 0755);

		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appConfig->method('getAppValueString')->willReturnCallback(
			fn (string $key): string => $key === 'node_binary' ? $this->fakeNode : '',
		);
		$this->output = $this->createMock(IOutput::class);
	}

	protected function tearDown(): void {
		\unlink($this->logFile);
		\unlink($this->fakeNode);
		parent::tearDown();
	}

	private function createRepairStep(): InstallDeps {
		$systemConfig = $this->createMock(IConfig::class);
		$systemConfig->method('getSystemValueString')->willReturn('');
		$binaryFinder = $this->createMock(IBinaryFinder::class);
		$binaryFinder->method('findBinaryPath')->willReturn(false);

		return new InstallDeps(
			$this->appConfig,
			$systemConfig,
			$this->createMock(IClientService::class),
			$this->createMock(LoggerInterface::class),
			$binaryFinder,
		);
	}

	/**
	 * @return list<string> the install scripts that were executed, one per line
	 */
	private function executedInstallScripts(): array {
		if (!\is_file($this->logFile)) {
			return [];
		}
		$lines = \file($this->logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
		return \array_values(\array_filter($lines, static fn (string $line): bool => \str_contains($line, 'install.js')));
	}

	private const BINDING_FIXTURE = '/lib/9.9.9/tfjs_binding.node';
	// A name no real install uses, so that cleaning up never removes a real library
	private const LIBRARY_FIXTURE = '/deps/lib/libtensorflow.recognize-test-fixture.so';

	private function createBinding(string $moduleDir): void {
		$this->createFixtureFile($this->appRoot . '/node_modules/' . $moduleDir . self::BINDING_FIXTURE);
	}

	private function createTensorflowLibrary(string $moduleDir): void {
		$this->createFixtureFile($this->appRoot . '/node_modules/' . $moduleDir . self::LIBRARY_FIXTURE);
	}

	private function createFixtureFile(string $path): void {
		if (!\is_dir(\dirname($path))) {
			\mkdir(\dirname($path), 0755, true);
		}
		\file_put_contents($path, '');
	}

	/**
	 * @return list<string> the fixture files of a complete TensorFlow.js install of the module
	 */
	private function tfjsFixtures(string $moduleDir): array {
		return [
			$this->appRoot . '/node_modules/' . $moduleDir . self::BINDING_FIXTURE,
			$this->appRoot . '/node_modules/' . $moduleDir . self::LIBRARY_FIXTURE,
		];
	}

	private function createFfmpegBinary(): void {
		$ffmpeg = $this->appRoot . '/node_modules/ffmpeg-static/ffmpeg';
		\file_put_contents($ffmpeg, "#!/bin/sh\nexit 0\n");
		\chmod($ffmpeg, 0755);
	}

	/**
	 * Remove a fixture file and any directories the test created for it.
	 */
	private function removeFixture(string $path): void {
		if (\is_file($path)) {
			\unlink($path);
		}
		$dir = \dirname($path);
		while ($dir !== $this->appRoot . '/node_modules' && \is_dir($dir) && \count(\scandir($dir)) === 2) {
			if (!\rmdir($dir)) {
				break;
			}
			$dir = \dirname($dir);
		}
	}

	private function assertAllArtifactsMissing(): void {
		if ($this->tfjsExists('@tensorflow/tfjs-node')
			|| $this->tfjsExists('@tensorflow/tfjs-node-gpu')
			|| $this->ffmpegExists()) {
			$this->markTestSkipped('Binaries are already installed in this environment');
		}
	}

	public function testAllInstallersRunWhenArtifactsAreMissing(): void {
		$this->assertAllArtifactsMissing();

		$this->createRepairStep()->run($this->output);

		$scripts = $this->executedInstallScripts();
		$this->assertCount(3, $scripts);
		$this->assertStringContainsString('tfjs-node/scripts/install.js', $scripts[0]);
		$this->assertStringContainsString('tfjs-node-gpu/scripts/install.js', $scripts[1]);
		$this->assertStringContainsString('ffmpeg-static/install.js', $scripts[2]);
	}

	public function testGpuFailureDoesNotPreventFfmpegInstall(): void {
		$this->assertAllArtifactsMissing();
		\putenv('RECOGNIZE_TEST_GPU_FAIL=1');

		try {
			$this->createRepairStep()->run($this->output);
		} finally {
			\putenv('RECOGNIZE_TEST_GPU_FAIL');
		}

		$scripts = $this->executedInstallScripts();
		$this->assertCount(3, $scripts, 'A failing GPU install must not prevent the ffmpeg install');
		$this->assertStringContainsString('tfjs-node-gpu/scripts/install.js', $scripts[1]);
		$this->assertStringContainsString('ffmpeg-static/install.js', $scripts[2]);
	}

	public function testCpuFailureDoesNotPreventOtherInstalls(): void {
		$this->assertAllArtifactsMissing();
		\putenv('RECOGNIZE_TEST_CPU_FAIL=1');

		try {
			$this->createRepairStep()->run($this->output);
		} finally {
			\putenv('RECOGNIZE_TEST_CPU_FAIL');
		}

		$scripts = $this->executedInstallScripts();
		$this->assertCount(3, $scripts, 'A failing CPU install must not prevent the GPU and ffmpeg installs');
		$this->assertStringContainsString('tfjs-node-gpu/scripts/install.js', $scripts[1]);
		$this->assertStringContainsString('ffmpeg-static/install.js', $scripts[2]);
	}

	public function testInstalledArtifactsAreNotDownloadedAgain(): void {
		$fixtures = [
			...$this->tfjsFixtures('@tensorflow/tfjs-node'),
			...$this->tfjsFixtures('@tensorflow/tfjs-node-gpu'),
			$this->appRoot . '/node_modules/ffmpeg-static/ffmpeg',
		];
		try {
			$this->createBinding('@tensorflow/tfjs-node');
			$this->createTensorflowLibrary('@tensorflow/tfjs-node');
			$this->createBinding('@tensorflow/tfjs-node-gpu');
			$this->createTensorflowLibrary('@tensorflow/tfjs-node-gpu');
			$this->createFfmpegBinary();

			$this->createRepairStep()->run($this->output);

			$this->assertSame([], $this->executedInstallScripts(), 'Installed artifacts must not be downloaded again');
		} finally {
			foreach ($fixtures as $fixture) {
				$this->removeFixture($fixture);
			}
		}
	}

	public function testOnlyMissingGpuBindingIsDownloaded(): void {
		if ($this->tfjsExists('@tensorflow/tfjs-node-gpu')) {
			$this->markTestSkipped('GPU binaries are already installed in this environment');
		}
		$fixtures = [
			...$this->tfjsFixtures('@tensorflow/tfjs-node'),
			$this->appRoot . '/node_modules/ffmpeg-static/ffmpeg',
		];
		try {
			$this->createBinding('@tensorflow/tfjs-node');
			$this->createTensorflowLibrary('@tensorflow/tfjs-node');
			$this->createFfmpegBinary();

			$this->createRepairStep()->run($this->output);

			$scripts = $this->executedInstallScripts();
			$this->assertCount(1, $scripts);
			$this->assertStringContainsString('tfjs-node-gpu/scripts/install.js', $scripts[0]);
		} finally {
			foreach ($fixtures as $fixture) {
				$this->removeFixture($fixture);
			}
		}
	}

	public function testBindingWithoutTensorflowLibraryIsInstalledAgain(): void {
		if ($this->tfjsExists('@tensorflow/tfjs-node')
			|| $this->libraryExists('@tensorflow/tfjs-node')) {
			$this->markTestSkipped('TensorFlow.js CPU binaries are already installed in this environment');
		}
		$fixture = $this->appRoot . '/node_modules/@tensorflow/tfjs-node' . self::BINDING_FIXTURE;
		try {
			$this->createBinding('@tensorflow/tfjs-node');

			$this->createRepairStep()->run($this->output);

			$scripts = $this->executedInstallScripts();
			$this->assertNotEmpty($scripts);
			$this->assertStringContainsString('tfjs-node/scripts/install.js', $scripts[0], 'A binding without libtensorflow must be installed again');
		} finally {
			$this->removeFixture($fixture);
		}
	}

	private function tfjsExists(string $moduleDir): bool {
		$bindings = \glob($this->appRoot . '/node_modules/' . $moduleDir . '/lib/*/tfjs_binding.node');
		return $bindings !== false && \count($bindings) > 0 && $this->libraryExists($moduleDir);
	}

	private function libraryExists(string $moduleDir): bool {
		$libraries = \glob($this->appRoot . '/node_modules/' . $moduleDir . '/deps/lib/*tensorflow*');
		return $libraries !== false && \count($libraries) > 0;
	}

	private function ffmpegExists(): bool {
		$ffmpeg = $this->appRoot . '/node_modules/ffmpeg-static/ffmpeg';
		return \is_file($ffmpeg) && \is_executable($ffmpeg);
	}
}
