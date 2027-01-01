<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Service;

use OCA\RdeNextcloudAdministration\Core\BackupException;
use OCA\RdeNextcloudAdministration\Core\BackupVerifier;
use OCA\RdeNextcloudAdministration\Core\Restorer;
use OCA\RdeNextcloudAdministration\Db\BackupEntry;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\ServerVersion;
use Psr\Log\LoggerInterface;

/** Wiederherstellung in der App: viele kurze Aufrufe statt eines langen. */
class RestoreService {
	private const SECONDS = 8.0;

	public function __construct(
		private readonly BackupService $backup,
		private readonly BackupSettings $settings,
		private readonly IConfig $config,
		private readonly ICacheFactory $caches,
		private readonly ServerVersion $version,
		private readonly LoggerInterface $logger,
	) {
	}

	/** @return array<string, mixed>|null */
	public function status(): ?array {
		if ($this->config->getSystemValueString('dbtype') !== 'mysql') {
			return null;
		}
		$restorer = new Restorer($this->backup->connect(), $this->stateFile());
		$restorer->repair();
		$state = $restorer->state();
		return $state === null ? null : [
			'phase' => $state['phase'],
			'created' => $state['created'],
			'safety' => $state['safety'] ?? null,
			'imported' => $state['imported'],
			'rows' => $state['rows'],
			// Vom Skript begonnene Wiederherstellungen kennt die App nicht genau genug, um sie fortzusetzen.
			'resumable' => isset($state['fileId']),
		];
	}

	/** Prüft Datei, Passwort und Version, bevor irgendetwas geschrieben wird. */
	public function begin(int $backupId, #[\SensitiveParameter] string $password): void {
		$entry = $this->backup->find($backupId);
		if ($entry->getStatus() !== BackupEntry::OK || $entry->getFileId() === null) {
			throw new BackupException('Nur geprüfte Sicherungen lassen sich wiederherstellen.');
		}
		$stream = $this->open($entry->getFileId());
		try {
			$index = BackupVerifier::verify($stream, $password);
		} finally {
			fclose($stream);
		}
		$this->restorer()->begin($index, implode('.', $this->version->getVersion()), [
			'fileId' => $entry->getFileId(),
			'prefix' => $index['prefix'],
		]);
	}

	/** Erledigt das nächste Stück: zuerst die aktuelle Datenbank sichern, dann einspielen. */
	public function step(#[\SensitiveParameter] string $password): void {
		ignore_user_abort(true);
		@set_time_limit(0);
		$state = (new Restorer($this->backup->connect(), $this->stateFile()))->state();
		if (($state['phase'] ?? null) !== Restorer::IMPORT || !isset($state['fileId'])) {
			throw new BackupException('Dieser Schritt ist jetzt nicht möglich.');
		}
		if (!isset($state['safety'])) {
			$entry = $this->backup->runNow();
			if ($entry->getStatus() !== BackupEntry::OK) {
				throw new BackupException('Die aktuelle Datenbank konnte vorher nicht gesichert werden: ' . $entry->getError());
			}
			$this->backup->setKeep((int)$entry->getId(), true);
			$this->restorer()->note(['safety' => $entry->getName()]);
			return;
		}
		$stream = $this->open($state['fileId']);
		try {
			$this->restorer()->import($stream, $password, self::SECONDS);
		} finally {
			fclose($stream);
		}
	}

	public function swap(): void {
		$this->inMaintenance($this->restorer()->swap(...));
		$this->logger->warning('Die Datenbank wurde aus einer Sicherung wiederhergestellt.');
	}

	public function undo(): void {
		$this->inMaintenance($this->restorer()->undo(...));
		$this->logger->warning('Die Wiederherstellung der Datenbank wurde zurückgenommen.');
	}

	public function finish(): void {
		$this->restorer()->finish();
	}

	public function cancel(): void {
		$this->restorer()->cancel();
	}

	private function inMaintenance(\Closure $action): void {
		ignore_user_abort(true);
		@set_time_limit(0);
		try {
			$this->config->setSystemValue('maintenance', true);
		} catch (\Throwable) {
			throw new BackupException('Der Wartungsmodus ließ sich nicht einschalten. Ist die config.php schreibgeschützt?');
		}
		try {
			// Laufende Anfragen noch zu Ende kommen lassen.
			sleep(2);
			$action();
			// Wie occ maintenance:data-fingerprint: Sync-Programme löschen dann keine Dateien, die die alte Datenbank nicht kennt.
			$this->config->setSystemValue('data-fingerprint', md5((string)time()));
			$this->caches->createDistributed()->clear();
			$this->caches->createLocal()->clear();
			$this->caches->createLocking()->clear();
		} finally {
			$this->config->setSystemValue('maintenance', false);
		}
	}

	/** Mit Sperre, damit weder eine Sicherung noch ein zweiter Aufruf dazwischenkommt. */
	private function restorer(): Restorer {
		$database = $this->backup->lock() ?? throw new BackupException('Es läuft gerade eine Sicherung oder Wiederherstellung. Bitte gleich noch einmal versuchen.');
		$restorer = new Restorer($database, $this->stateFile());
		$restorer->repair();
		return $restorer;
	}

	/** @return resource */
	private function open(int $fileId) {
		$file = $this->settings->folder()->getFirstNodeById($fileId);
		$stream = $file instanceof \OCP\Files\File ? $file->fopen('rb') : false;
		return $stream !== false ? $stream : throw new BackupException('Die Datei der Sicherung fehlt oder ist nicht lesbar.');
	}

	/** Im Datenordner, also nicht über das Web erreichbar. Denselben Ort benutzt restore.php. */
	private function stateFile(): string {
		return rtrim($this->config->getSystemValueString('datadirectory'), '/') . '/rde_wiederherstellung/stand.json';
	}
}
