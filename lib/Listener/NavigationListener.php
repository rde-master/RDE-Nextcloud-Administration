<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Listener;

use OCA\RdeNextcloudAdministration\AppInfo\Application;
use OCA\RdeNextcloudAdministration\Service\AccessService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use OCP\Navigation\Events\LoadAdditionalEntriesEvent;

/** @template-implements IEventListener<LoadAdditionalEntriesEvent> */
final class NavigationListener implements IEventListener {
	public function __construct(
		private readonly INavigationManager $navigation,
		private readonly IURLGenerator $urls,
		private readonly AccessService $access,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof LoadAdditionalEntriesEvent || !$this->access->mayOpenApp()) {
			return;
		}
		$this->navigation->add([
			'id' => Application::APP_ID,
			'app' => Application::APP_ID,
			'order' => 80,
			'href' => $this->urls->linkToRoute(Application::APP_ID . '.page.index'),
			'icon' => $this->urls->imagePath(Application::APP_ID, 'app.svg'),
			'name' => 'RDE-Administration',
		]);
	}
}
