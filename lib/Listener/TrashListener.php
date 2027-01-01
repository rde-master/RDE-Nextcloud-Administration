<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Listener;

use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\File;

/**
 * Hält aufgeräumte Sicherungen aus dem Papierkorb heraus.
 *
 * Dafür gibt es keine Schnittstelle in OCP. Der Papierkorb fragt aber mit
 * einem Ereignis nach. Der Klassenname steht hier nur als Text, damit die App
 * auch ohne Papierkorb läuft. Entfällt das Ereignis einmal, landen gelöschte
 * Sicherungen im Papierkorb, sonst ändert sich nichts.
 *
 * @template-implements IEventListener<Event>
 */
final class TrashListener implements IEventListener {
	public const EVENT = 'OCA\Files_Trashbin\Events\MoveToTrashEvent';

	private static ?int $fileId = null;

	public static function deleteForGood(File $file): void {
		self::$fileId = $file->getId();
		try {
			$file->delete();
		} finally {
			self::$fileId = null;
		}
	}

	public function handle(Event $event): void {
		if (self::$fileId !== null && is_a($event, self::EVENT) && $event->getNode()->getId() === self::$fileId) {
			$event->disableTrashBin();
		}
	}
}
