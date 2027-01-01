<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\BackgroundJob;

use OCA\RdeNextcloudAdministration\Service\BackupService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/** Zweiter Weg neben der Cron-Adresse. Die Sperre verhindert doppelte Läufe. */
final class BackupJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly BackupService $backup,
	) {
		parent::__construct($time);
		$this->setInterval(300);
		$this->setAllowParallelRuns(false);
	}

	protected function run($argument): void {
		$this->backup->tick();
	}
}
