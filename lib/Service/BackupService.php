<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Service;

use OCA\RdeNextcloudAdministration\Core\BackupException;
use OCA\RdeNextcloudAdministration\Core\BackupReader;
use OCA\RdeNextcloudAdministration\Core\BackupVerifier;
use OCA\RdeNextcloudAdministration\Core\BackupWriter;
use OCA\RdeNextcloudAdministration\Core\Database;
use OCA\RdeNextcloudAdministration\Core\Dumper;
use OCA\RdeNextcloudAdministration\Core\Retention;
use OCA\RdeNextcloudAdministration\Core\Schedule;
use OCA\RdeNextcloudAdministration\Db\BackupEntry;
use OCA\RdeNextcloudAdministration\Db\BackupEntryMapper;
use OCA\RdeNextcloudAdministration\Listener\TrashListener;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Cache\IScanner;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IConfig;
use OCP\IDateTimeZone;
use OCP\ITempManager;
use OCP\ServerVersion;
use OCP\Util;
use Psr\Log\LoggerInterface;

class BackupService {
	private const NAME = '/^nextcloud-db_\d{4}-\d\d-\d\d_\d{4}( \(\d+\))?\.rdebak$/';

	public function __construct(
		private readonly BackupSettings $settings,
		private readonly BackupEntryMapper $entries,
		private readonly AlertService $alerts,
		private readonly IConfig $config,
		private readonly ITempManager $temp,
		private readonly ITimeFactory $time,
		private readonly IDateTimeZone $timeZone,
		private readonly ServerVersion $version,
		private readonly LoggerInterface $logger,
	) {
	}

	/** Erledigt, was gerade fällig ist. Wird von Cron-Adresse und Hintergrundjob aufgerufen. */
	public function tick(): void {
		$this->settings->rememberTick();
		if (!$this->settings->isReady()) {
			return;
		}
		$lock = $this->lock();
		if ($lock === null) {
			return;
		}
		$this->closeInterrupted();
		$pending = $this->entries->byStatus(BackupEntry::WRITTEN);
		if ($pending !== []) {
			// Die Prüfung bekommt einen eigenen Aufruf und damit ein volles Zeitlimit.
			$this->verifyEntry($pending[0]);
			return;
		}

		$now = $this->now();
		$times = $this->settings->times();
		$times = [$times['start'], $times['retryUntil'], $times['alarm']];
		$success = $this->entries->byStatus(BackupEntry::OK)[0] ?? null;
		$failures = array_map(static fn (BackupEntry $entry): int => $entry->getCreatedAt(), $this->entries->byStatus(BackupEntry::FAILED));
		switch (Schedule::due($now, ...$times, lastSuccess: $success?->getCreatedAt(), failures: $failures)) {
			case Schedule::BACKUP:
				$this->create($lock);
				break;
			case Schedule::ALARM:
				// Wer das Backup erst heute nach der Startzeit eingerichtet hat, bekommt keine Meldung.
				$start = $now->setTime(...array_map(intval(...), explode(':', $times[0])));
				if ($this->settings->readySince() < $start->getTimestamp()) {
					$this->alerts->problem(AlertService::MISSING, 'Für heute gibt es keine geprüfte Sicherung der Datenbank.');
				}
				break;
		}
	}

	/** „Jetzt sichern“: erstellt und prüft sofort. */
	public function runNow(): BackupEntry {
		$this->settings->refresh();
		$lock = $this->lock() ?? throw new BackupException('Es läuft gerade schon eine Sicherung.');
		try {
			$this->closeInterrupted();
			$entry = $this->create($lock);
			return $entry->getStatus() === BackupEntry::WRITTEN ? $this->verifyEntry($entry) : $entry;
		} finally {
			$lock->unlock();
		}
	}

	/** @throws BackupException */
	public function verify(int $id): BackupEntry {
		$lock = $this->lock() ?? throw new BackupException('Es läuft gerade schon eine Sicherung.');
		$entry = $this->find($id);
		if ($entry->getStatus() !== BackupEntry::WRITTEN) {
			throw new BackupException('Diese Sicherung wartet nicht auf eine Prüfung.');
		}
		return $this->verifyEntry($entry);
	}

	public function setKeep(int $id, bool $keep): BackupEntry {
		$entry = $this->find($id);
		$entry->setKeep($keep ? 1 : 0);
		return $this->entries->update($entry);
	}

	/** @return list<array<string, mixed>> */
	public function list(): array {
		try {
			$folder = $this->settings->folder();
			$this->relink();
		} catch (BackupException) {
			$folder = null;
		}
		return array_map(fn (BackupEntry $entry): array => $entry->jsonSerialize() + [
			'missing' => $entry->getFileId() !== null && ($folder === null || $this->isMissing($folder, $entry)),
			'path' => $folder !== null && $entry->getFileId() !== null ? $folder->getName() . '/' . $entry->getName() : null,
		], $this->entries->byStatus());
	}

	private function isMissing(Folder $folder, BackupEntry $entry): bool {
		return $entry->getFileId() !== null && $folder->getFirstNodeById($entry->getFileId()) === null;
	}

	/**
	 * Nach einer Wiederherstellung kennt Nextcloud neuere Dateien nicht mehr.
	 * Fehlt eine Sicherung, wird der Ordner neu eingelesen und der Eintrag seiner Datei wieder zugeordnet.
	 */
	private function relink(): void {
		$folder = $this->settings->folder();
		$missing = array_filter($this->entries->byStatus(), fn (BackupEntry $entry): bool => $this->isMissing($folder, $entry));
		if ($missing === []) {
			return;
		}
		try {
			$folder->getStorage()->getScanner()->scan($folder->getInternalPath(), IScanner::SCAN_SHALLOW);
			foreach ($missing as $entry) {
				$file = $folder->nodeExists($entry->getName()) ? $folder->get($entry->getName()) : null;
				// Nur eine Datei gleicher Größe ist sicher die eigene: Sie wird später nach der Aufbewahrung gelöscht.
				if ($file instanceof File && (int)$file->getSize() === $entry->getSize()) {
					$entry->setFileId($file->getId());
					$this->entries->update($entry);
				}
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Fehlende Sicherungen wurden nicht wieder zugeordnet', ['exception' => $e]);
		}
	}

	public function lastGood(): ?BackupEntry {
		return $this->entries->byStatus(BackupEntry::OK)[0] ?? null;
	}

	/** Warnung für den Kopf der App, falls gar kein Cronjob mehr läuft. */
	public function warning(): ?string {
		if (!$this->settings->isReady()) {
			return null;
		}
		$day = $this->time->getTime() - 26 * 3600;
		$last = $this->lastGood()?->getCreatedAt() ?? 0;
		if (max($last, $this->settings->readySince()) < $day) {
			return $last === 0 ? 'Es gibt noch keine geprüfte Sicherung der Datenbank.'
				: 'Die letzte geprüfte Sicherung ist vom ' . $this->date($last, 'd.m.Y, H:i') . ' Uhr.';
		}
		if (max($this->settings->lastTick(), $this->settings->readySince()) < $day) {
			return 'Seit über einem Tag hat kein Cronjob die App aufgerufen. Ohne Cronjob gibt es weder Sicherungen noch Meldungen.';
		}
		return null;
	}

	public function connect(): Database {
		return new Database($this->databaseConfig());
	}

	/** Eigene Verbindung, die zugleich die Sperre hält. null, wenn schon ein Lauf aktiv ist. */
	public function lock(): ?Database {
		$database = $this->connect();
		return $database->lock($this->config->getSystemValueString('instanceid')) ? $database : null;
	}

	/** Wer die Sperre hat, weiß: Ein Eintrag „läuft“ stammt von einem abgebrochenen Lauf. */
	private function closeInterrupted(): void {
		foreach ($this->entries->byStatus(BackupEntry::RUNNING) as $entry) {
			$this->fail($entry, 'Die Sicherung wurde abgebrochen. Vermutlich hat der Server sie wegen des Zeitlimits beendet.');
		}
	}

	private function create(Database $database): BackupEntry {
		ignore_user_abort(true);
		$started = microtime(true);
		$checkTime = $this->timeCheck();
		$entry = new BackupEntry();
		$entry->setStatus(BackupEntry::RUNNING);
		$entry->setCreatedAt($this->time->getTime());
		$entry->setNcVersion($this->version->getVersionString());
		$entry->setPasswordId($this->settings->passwordId());
		$entry = $this->entries->insert($entry);

		$path = null;
		try {
			$folder = $this->settings->folder();
			$this->checkSpace($folder, $this->expectedSize());

			$path = $this->temp->getTemporaryFile('.rdebak');
			$stream = $path === false ? false : fopen($path, 'w+b');
			if ($stream === false) {
				throw new BackupException('Es konnte keine temporäre Datei angelegt werden.');
			}
			$meta = [
				'created' => $this->date($entry->getCreatedAt(), \DateTimeInterface::ATOM),
				'nextcloud' => implode('.', $this->version->getVersion()),
				'passwordId' => $entry->getPasswordId(),
			];
			$writer = new BackupWriter($stream, $this->settings->password(), $meta);
			Dumper::dump($database, $writer, $this->configFile(), $meta + [
				'instance' => $this->config->getSystemValueString('instanceid'),
				'prefix' => $database->prefix,
				'database' => $this->config->getSystemValueString('dbtype'),
			], $checkTime);

			$size = (int)ftell($stream);
			$this->checkSpace($folder, $size);
			rewind($stream);
			$name = $folder->getNonExistingName('nextcloud-db_' . $this->date($entry->getCreatedAt(), 'Y-m-d_Hi') . '.rdebak');
			$file = $folder->newFile($name, $stream);
			$entry->setFileId($file->getId());
			$entry->setName($name);
			$entry->setSize($size);
			if ((int)$file->getSize() !== $size) {
				throw new BackupException('Die Sicherung wurde nicht vollständig gespeichert. Vermutlich ist der Speicher voll.');
			}
			$entry->setStatus(BackupEntry::WRITTEN);
			$entry->setSeconds((int)ceil(microtime(true) - $started));
			return $this->entries->update($entry);
		} catch (\Throwable $e) {
			return $this->fail($entry, $this->explain($e), $e);
		} finally {
			if (isset($stream) && is_resource($stream)) {
				fclose($stream);
			}
			if (is_string($path)) {
				@unlink($path);
			}
		}
	}

	private function verifyEntry(BackupEntry $entry): BackupEntry {
		try {
			if ($entry->getPasswordId() !== $this->settings->passwordId()) {
				throw new BackupException('Das Passwort wurde vor der Prüfung gewechselt.');
			}
			$file = $this->settings->folder()->getFirstNodeById((int)$entry->getFileId());
			$stream = $file instanceof File ? $file->fopen('rb') : false;
			if ($stream === false) {
				throw new BackupException('Die fertige Sicherung ist nicht lesbar.');
			}
			try {
				BackupVerifier::verify($stream, $this->settings->password());
			} finally {
				fclose($stream);
			}
		} catch (\Throwable $e) {
			return $this->fail($entry, $this->explain($e), $e);
		}
		$entry->setStatus(BackupEntry::OK);
		$entry->setVerifiedAt($this->time->getTime());
		$entry = $this->entries->update($entry);
		$this->alerts->resolved();
		$this->cleanUp();
		$this->copyTools();
		return $entry;
	}

	/** Läuft nur nach einer geprüften neuen Sicherung. */
	private function cleanUp(): void {
		$this->relink();
		$good = [];
		foreach ($this->entries->byStatus(BackupEntry::OK) as $entry) {
			$good[(int)$entry->getId()] = $entry;
		}
		$times = array_map(static fn (BackupEntry $entry): int => $entry->getCreatedAt(), $good);
		$remove = array_map(static fn (int $id): BackupEntry => $good[$id], Retention::expired($times, $this->timeZone->getDefaultTimeZone()));
		// Gescheiterte Versuche bleiben zum Nachlesen einen Monat im Verlauf, ihre Dateien nicht.
		foreach ($this->entries->byStatus(BackupEntry::FAILED) as $entry) {
			if ($entry->getFileId() !== null || $entry->getCreatedAt() < $this->time->getTime() - 30 * 86400) {
				$remove[] = $entry;
			}
		}
		foreach ($remove as $entry) {
			if ($entry->getKeep() === 1) {
				continue;
			}
			try {
				$this->deleteFile($entry);
				if ($entry->getStatus() === BackupEntry::OK || $entry->getCreatedAt() < $this->time->getTime() - 30 * 86400) {
					$this->entries->delete($entry);
				} else {
					$entry->setFileId(null);
					$this->entries->update($entry);
				}
			} catch (\Throwable $e) {
				$this->logger->error('Alte Sicherung wurde nicht gelöscht', ['exception' => $e]);
			}
		}
	}

	/** Ohne laufende Nextcloud braucht man Skript und Anleitung. Deshalb liegen sie neben den Sicherungen. */
	private function copyTools(): void {
		$app = dirname(__DIR__, 2);
		foreach (['restore.php' => 'tools/restore.php', 'Wiederherstellung.md' => 'docs/Wiederherstellung.md'] as $name => $source) {
			try {
				$content = file_get_contents("$app/$source");
				$folder = $this->settings->folder();
				if ($content === false) {
					continue;
				}
				if (!$folder->nodeExists($name)) {
					$folder->newFile($name, $content);
				} elseif (($file = $folder->get($name)) instanceof File && $file->getContent() !== $content) {
					$file->putContent($content);
				}
			} catch (\Throwable $e) {
				$this->logger->warning('Skript oder Anleitung wurde nicht neben die Sicherungen gelegt', ['exception' => $e]);
			}
		}
	}

	/** Löscht nur, was die App selbst angelegt hat: erkannt an Ordner, Name und Dateikopf. */
	private function deleteFile(BackupEntry $entry): void {
		$file = $entry->getFileId() === null ? null : $this->settings->folder()->getFirstNodeById($entry->getFileId());
		if (!$file instanceof File) {
			return;
		}
		if (!preg_match(self::NAME, $file->getName())) {
			throw new BackupException('Die Datei wurde umbenannt und bleibt deshalb liegen.');
		}
		$stream = $file->fopen('rb');
		if ($stream === false) {
			throw new BackupException('Die Datei ist nicht lesbar.');
		}
		try {
			new BackupReader($stream);
		} finally {
			fclose($stream);
		}
		TrashListener::deleteForGood($file);
	}

	private function fail(BackupEntry $entry, string $message, ?\Throwable $e = null): BackupEntry {
		$this->logger->error('Datenbank-Backup: ' . $message, $e === null ? [] : ['exception' => $e]);
		$entry->setStatus(BackupEntry::FAILED);
		$entry->setError($message);
		$entry = $this->entries->update($entry);
		$space = str_contains($message, 'Speicher voll') || str_contains($message, 'Speicherplatz');
		$this->alerts->problem($space ? AlertService::SPACE : AlertService::FAILED, $message);
		return $entry;
	}

	/** Unerwartete Fehler können Zugangsdaten enthalten und stehen deshalb nur im Protokoll. */
	private function explain(\Throwable $e): string {
		return match (true) {
			$e instanceof BackupException => $e->getMessage(),
			$e instanceof \OCP\Files\NotEnoughSpaceException => 'Der Speicherplatz des Backup-Kontos reicht nicht.',
			$e instanceof \PDOException => 'Die Datenbank hat die Sicherung unterbrochen (Fehler ' . $e->getCode() . ').',
			default => 'Unerwarteter Fehler. Einzelheiten stehen im Protokoll der Nextcloud.',
		};
	}

	private function expectedSize(): int {
		return (int)($this->lastGood()?->getSize() ?? 0);
	}

	private function checkSpace(Folder $folder, int $needed): void {
		$free = $folder->getFreeSpace();
		// Negative Werte bedeuten „unbekannt“ oder „unbegrenzt“.
		if ($free >= 0 && $free < max($needed * 1.1, 1024 * 1024)) {
			throw new BackupException('Der Speicherplatz des Backup-Kontos reicht nicht: frei ' . Util::humanFileSize($free) . ', nötig etwa ' . Util::humanFileSize((int)max($needed * 1.1, 1024 * 1024)) . '.');
		}
	}

	/** Bricht rechtzeitig selbst ab, statt vom Server mittendrin beendet zu werden. */
	private function timeCheck(): \Closure {
		@set_time_limit(0);
		$limit = (int)ini_get('max_execution_time');
		$deadline = $limit > 0 ? ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true)) + $limit * 0.9 : INF;
		return static function () use ($deadline): void {
			if (microtime(true) > $deadline) {
				throw new BackupException('Das Zeitlimit des Servers reicht für die Sicherung nicht aus.');
			}
		};
	}

	/** @return array<string, mixed> */
	private function databaseConfig(): array {
		if ($this->config->getSystemValueString('dbtype') !== 'mysql') {
			throw new BackupException('Das Backup unterstützt nur MySQL und MariaDB.');
		}
		$config = [];
		foreach (['dbhost', 'dbport', 'dbname', 'dbuser', 'dbpassword'] as $key) {
			$config[$key] = $this->config->getSystemValue($key, '');
		}
		$config['dbtableprefix'] = $this->config->getSystemValueString('dbtableprefix', 'oc_');
		$config['dbdriveroptions'] = $this->config->getSystemValue('dbdriveroptions', []);
		return $config;
	}

	/** Den Ort der config.php nennt OCP nicht, deshalb hier der einzige Zugriff auf \OC. */
	private function configFile(): string {
		return rtrim(\OC::$configDir, '/') . '/config.php';
	}

	public function find(int $id): BackupEntry {
		try {
			return $this->entries->find($id);
		} catch (DoesNotExistException) {
			throw new BackupException('Diese Sicherung gibt es nicht.');
		}
	}

	private function now(): \DateTimeImmutable {
		return (new \DateTimeImmutable('@' . $this->time->getTime()))->setTimezone($this->timeZone->getDefaultTimeZone());
	}

	private function date(int $time, string $format): string {
		return (new \DateTimeImmutable('@' . $time))->setTimezone($this->timeZone->getDefaultTimeZone())->format($format);
	}
}
