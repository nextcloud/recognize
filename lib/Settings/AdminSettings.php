<?php

/*
 * Copyright (c) 2021-2022 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
declare(strict_types=1);
namespace OCA\Recognize\Settings;

use OCA\Recognize\Service\SettingsService;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IConfig;
use OCP\Settings\ISettings;

final class AdminSettings implements ISettings {
	public function __construct(
		private IInitialState $initialState,
		private SettingsService $settingsService,
		private IAppManager $appManager,
		private IConfig $config,
	) {
	}

	/**
	 * @return TemplateResponse
	 */
	public function getForm(): TemplateResponse {
		$settings = $this->settingsService->getAll();
		$this->initialState->provideInitialState('settings', $settings);

		$modelsPath = __DIR__ . '/../../models';
		$modelsDownloaded = file_exists($modelsPath);
		$this->initialState->provideInitialState('modelsDownloaded', $modelsDownloaded);

		$tagsEnabled = $this->appManager->isEnabledForAnyone('systemtags');
		$this->initialState->provideInitialState('tagsEnabled', $tagsEnabled);

		$this->initialState->provideInitialState('recognizeBackendInstalled', $this->settingsService->isRecognizeBackendInstalled());
		$this->initialState->provideInitialState('faceEmbeddingDimensions', $this->settingsService->getFaceEmbeddingDimensions() ?? 0);

		// 100 = not configured (the server default); values <= 23 are treated as
		// configured by the server (including negative misconfigurations), so
		// pass them through instead of hiding an active window (#1462).
		$maintenanceWindowStart = $this->config->getSystemValueInt('maintenance_window_start', 100);
		$this->initialState->provideInitialState('maintenanceWindowStart', $maintenanceWindowStart <= 23 ? $maintenanceWindowStart : 100);

		return new TemplateResponse('recognize', 'admin');
	}

	/**
	 * @return string the section ID, e.g. 'sharing'
	 */
	public function getSection(): string {
		return 'recognize';
	}

	/**
	 * @return int whether the form should be rather on the top or bottom of the admin section. The forms are arranged in ascending order of the priority values. It is required to return a value between 0 and 100.
	 */
	public function getPriority(): int {
		return 50;
	}
}
