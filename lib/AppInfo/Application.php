<?php

/*
 * Copyright (c) 2021-2022 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
declare(strict_types=1);
namespace OCA\Recognize\AppInfo;

use OCA\DAV\Connector\Sabre\Principal;
use OCA\DAV\Events\SabrePluginAddEvent;
use OCA\Files_Trashbin\Events\MoveToTrashEvent;
use OCA\Recognize\Capabilities;
use OCA\Recognize\Dav\Faces\PropFindPlugin;
use OCA\Recognize\Hooks\ContactPhotoTrashListener;
use OCA\Recognize\Hooks\FileListener;
use OCA\Recognize\Hooks\UserDeletedListener;
use OCA\Recognize\Service\ProcessingErrors;
use OCA\Recognize\TaskProcessing\AudioClassificationTaskType;
use OCA\Recognize\TaskProcessing\ImageClassificationTaskType;
use OCA\Recognize\TaskProcessing\ImageFaceRecognitionTaskType;
use OCA\Recognize\TaskProcessing\TaskResultListener;
use OCA\Recognize\TaskProcessing\VideoClassificationTaskType;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Cache\CacheEntryInsertedEvent;
use OCP\Files\Events\Node\BeforeNodeDeletedEvent;
use OCP\Files\Events\Node\BeforeNodeRenamedEvent;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\Events\NodeRemovedFromCache;
use OCP\IRequest;
use OCP\Log\BeforeMessageLoggedEvent;
use OCP\TaskProcessing\Events\TaskFailedEvent;
use OCP\TaskProcessing\Events\TaskSuccessfulEvent;
use OCP\User\Events\UserDeletedEvent;

final class Application extends App implements IBootstrap {
	public const APP_ID = 'recognize';

	public function __construct() {
		parent::__construct(self::APP_ID);
		/**
		 * @var IEventDispatcher $dispatcher
		 */
		$dispatcher = $this->getContainer()->get(IEventDispatcher::class);
		$dispatcher->addServiceListener(BeforeNodeDeletedEvent::class, FileListener::class);
		$dispatcher->addServiceListener(NodeDeletedEvent::class, FileListener::class);
		$dispatcher->addServiceListener(NodeCreatedEvent::class, FileListener::class);
		$dispatcher->addServiceListener(NodeRenamedEvent::class, FileListener::class);
		$dispatcher->addServiceListener(BeforeNodeRenamedEvent::class, FileListener::class);
		$dispatcher->addServiceListener(CacheEntryInsertedEvent::class, FileListener::class);
		$dispatcher->addServiceListener(NodeRemovedFromCache::class, FileListener::class);
		$dispatcher->addServiceListener('OCP\Files\Config\Event\UserMountAddedEvent', FileListener::class);
		$dispatcher->addServiceListener('OCP\Files\Config\Event\UserMountRemovedEvent', FileListener::class);
		// it is not fired as of now, Added and Removed events are fired instead in that order
		// $context->addServiceListener('OCP\Files\Config\Event\UserMountUpdatedEvent', FileListener::class);

		$dispatcher->addServiceListener(TaskSuccessfulEvent::class, TaskResultListener::class);
		$dispatcher->addServiceListener(TaskFailedEvent::class, TaskResultListener::class);
	}

	public function register(IRegistrationContext $context): void {
		@include_once __DIR__ . '/../../vendor/autoload.php';
		@include_once __DIR__ . '/../../vendor/rubix/ml/src/functions.php';
		@include_once __DIR__ . '/../../vendor/rubix/ml/src/constants.php';

		/** Register $principalBackend for the DAV collection */
		$context->registerServiceAlias('principalBackend', Principal::class);

		$context->registerCapability(Capabilities::class);

		$context->registerEventListener(UserDeletedEvent::class, UserDeletedListener::class);
		$context->registerEventListener(MoveToTrashEvent::class, ContactPhotoTrashListener::class);

		$context->registerTaskProcessingTaskType(ImageClassificationTaskType::class);
		$context->registerTaskProcessingTaskType(VideoClassificationTaskType::class);
		$context->registerTaskProcessingTaskType(AudioClassificationTaskType::class);
		$context->registerTaskProcessingTaskType(ImageFaceRecognitionTaskType::class);
	}

	/**
	 * @throws \Throwable
	 */
	public function boot(IBootContext $context): void {
		$eventDispatcher = \OCP\Server::get(IEventDispatcher::class);
		// Only listen during requests from the ExApp, not on every Nextcloud request.
		if (\OCP\Server::get(IRequest::class)->getHeader('ex-app-id') === 'recognize_backend') {
			$eventDispatcher->addListener(BeforeMessageLoggedEvent::class, function (BeforeMessageLoggedEvent $event): void {
				if ($event->getApp() === 'recognize_backend') {
					$this->getContainer()->get(ProcessingErrors::class)->record($event);
				}
			});
		}
		$eventDispatcher->addListener(SabrePluginAddEvent::class, function (SabrePluginAddEvent $event): void {
			$server = $event->getServer();

			// We have to register the PropFindPlugin here and not info.xml,
			// because info.xml plugins are loaded, after the
			// beforeMethod:* hook has already been emitted.
			$server->addPlugin($this->getContainer()->get(PropFindPlugin::class));
		});
	}
}
