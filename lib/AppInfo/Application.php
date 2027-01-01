<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\AppInfo;

use OCA\RdeNextcloudAdministration\Listener\NavigationListener;
use OCA\RdeNextcloudAdministration\Listener\TrashListener;
use OCA\RdeNextcloudAdministration\Middleware\SortAccountMiddleware;
use OCA\RdeNextcloudAdministration\Notification\Notifier;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Navigation\Events\LoadAdditionalEntriesEvent;

final class Application extends App implements IBootstrap {
	public const APP_ID = 'rde_nextcloud_administration';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(LoadAdditionalEntriesEvent::class, NavigationListener::class);
		$context->registerEventListener(TrashListener::EVENT, TrashListener::class);
		$context->registerNotifierService(Notifier::class);
		$context->registerMiddleware(SortAccountMiddleware::class);
	}

	public function boot(IBootContext $context): void {
	}
}
