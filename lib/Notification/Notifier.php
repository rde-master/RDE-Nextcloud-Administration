<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Notification;

use OCA\RdeNextcloudAdministration\AppInfo\Application;
use OCP\IURLGenerator;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

final class Notifier implements INotifier {
	public function __construct(
		private readonly IURLGenerator $urls,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return 'RDE-Administration';
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID || $notification->getSubject() !== 'backup') {
			throw new UnknownNotificationException();
		}
		return $notification
			->setParsedSubject((string)($notification->getSubjectParameters()['title'] ?? ''))
			->setParsedMessage((string)($notification->getMessageParameters()['text'] ?? ''))
			->setIcon($this->urls->getAbsoluteURL($this->urls->imagePath(Application::APP_ID, 'app-dark.svg')));
	}
}
