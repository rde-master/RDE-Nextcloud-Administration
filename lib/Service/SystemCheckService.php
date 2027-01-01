<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Service;

use OCA\RdeNextcloudAdministration\Db\BackupEntry;
use OCA\RdeNextcloudAdministration\Db\BackupEntryMapper;
use OCP\AppFramework\Services\IAppConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig as IGlobalAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Util;

/**
 * Sammelt die Voraussetzungen für Sortierer und Backup.
 *
 * PHP im Web und auf der Kommandozeile sind auf gehostetem Webspace oft
 * verschieden. Die Werte der Kommandozeile merkt sich der occ-Befehl.
 */
class SystemCheckService {
	public const OK = 'ok';
	public const WARNING = 'warning';
	public const ERROR = 'error';
	public const INFO = 'info';

	private const CLI_RESULT = 'systemcheck_cli';
	private const EXTENSIONS = ['sodium', 'zlib', 'pdo_mysql', 'mbstring', 'json'];
	private const MIN_MEMORY = 256 * 1024 * 1024;
	private const MIN_FREE = 1024 * 1024 * 1024;

	public function __construct(
		private readonly IConfig $config,
		private readonly IGlobalAppConfig $globalConfig,
		private readonly IAppConfig $appConfig,
		private readonly IDBConnection $db,
		private readonly ITimeFactory $time,
		private readonly BackupEntryMapper $backups,
	) {
	}

	/** @return list<array{id: string, label: string, status: string, value: string, hint: string}> */
	public function run(): array {
		return [
			...$this->phpChecks('web', 'Web', $this->environment()),
			...$this->cliChecks(),
			$this->database(),
			$this->databaseSize(),
			$this->freeSpace(),
			$this->cron(),
			$this->lastBackup(),
		];
	}

	/** Wird nur von occ aufgerufen und hält die Werte der Kommandozeile fest. */
	public function rememberCli(): void {
		$this->appConfig->setAppValueArray(self::CLI_RESULT, $this->environment() + ['time' => $this->time->getTime()]);
	}

	/** @return array{version: string, missing: list<string>, memory: int, timeLimit: int} */
	private function environment(): array {
		return [
			'version' => PHP_VERSION,
			'missing' => array_values(array_filter(self::EXTENSIONS, static fn (string $e): bool => !extension_loaded($e))),
			'memory' => self::bytes((string)ini_get('memory_limit')),
			'timeLimit' => (int)ini_get('max_execution_time'),
		];
	}

	private function cliChecks(): array {
		$cli = $this->appConfig->getAppValueArray(self::CLI_RESULT);
		if (!isset($cli['version'], $cli['missing'], $cli['memory'], $cli['timeLimit'], $cli['time'])) {
			return [self::entry('php_cli', 'PHP (Kommandozeile)', self::INFO, 'Noch nicht geprüft',
				'Per SSH einmal „occ rde:systemcheck“ ausführen.')];
		}
		$checks = $this->phpChecks('cli', 'Kommandozeile', $cli);
		$checks[0]['hint'] = trim($checks[0]['hint'] . ' Geprüft am ' . date('d.m.Y', $cli['time']) . '.');
		return $checks;
	}

	private function phpChecks(string $id, string $name, array $env): array {
		$versionOk = version_compare($env['version'], '8.3', '>=') && version_compare($env['version'], '8.6', '<');
		$memoryOk = $env['memory'] < 0 || $env['memory'] >= self::MIN_MEMORY;
		return [
			self::entry("php_$id", "PHP ($name)", $versionOk ? self::OK : self::ERROR, $env['version'],
				$versionOk ? '' : 'Nötig ist PHP 8.3 bis 8.5.'),
			self::entry("extensions_$id", "PHP-Erweiterungen ($name)", $env['missing'] === [] ? self::OK : self::ERROR,
				$env['missing'] === [] ? 'Vollständig' : 'Fehlt: ' . implode(', ', $env['missing'])),
			self::entry("memory_$id", "Speicherlimit ($name)", $memoryOk ? self::OK : self::WARNING,
				$env['memory'] < 0 ? 'Unbegrenzt' : Util::humanFileSize($env['memory']),
				$memoryOk ? '' : 'Empfohlen sind mindestens 256 MB.'),
			self::entry("time_$id", "Zeitlimit ($name)", self::INFO,
				$env['timeLimit'] === 0 ? 'Unbegrenzt' : $env['timeLimit'] . ' Sekunden'),
		];
	}

	private function isMysql(): bool {
		return in_array($this->db->getDatabaseProvider(), [IDBConnection::PLATFORM_MYSQL, IDBConnection::PLATFORM_MARIADB], true);
	}

	private function database(): array {
		if (!$this->isMysql()) {
			return self::entry('database', 'Datenbank', self::ERROR, $this->db->getDatabaseProvider(),
				'Das Backup unterstützt nur MySQL und MariaDB.');
		}
		$version = (string)$this->db->executeQuery('SELECT VERSION()')->fetchOne();
		return self::entry('database', 'Datenbank', self::OK, $version);
	}

	private function databaseSize(): array {
		if (!$this->isMysql()) {
			return self::entry('database_size', 'Größe der Datenbank', self::INFO, 'Unbekannt');
		}
		$prefix = $this->config->getSystemValueString('dbtableprefix', 'oc_');
		$size = (int)$this->db->executeQuery(
			'SELECT SUM(data_length + index_length) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE ?',
			[$this->db->escapeLikeParameter($prefix) . '%'],
		)->fetchOne();
		return self::entry('database_size', 'Größe der Datenbank', self::INFO, Util::humanFileSize($size));
	}

	private function freeSpace(): array {
		$directory = $this->config->getSystemValueString('datadirectory');
		$free = function_exists('disk_free_space') ? @disk_free_space($directory) : false;
		if ($free === false) {
			return self::entry('free_space', 'Freier Platz', self::INFO, 'Unbekannt', 'Der Anbieter gibt den Wert nicht heraus.');
		}
		$ok = $free >= self::MIN_FREE;
		return self::entry('free_space', 'Freier Platz', $ok ? self::OK : self::WARNING, Util::humanFileSize($free),
			$ok ? 'Wert des Servers. Das Kontingent des Webspace kann kleiner sein.' : 'Weniger als 1 GB frei.');
	}

	private function cron(): array {
		$mode = $this->globalConfig->getValueString('core', 'backgroundjobs_mode', 'ajax');
		$last = $this->globalConfig->getValueInt('core', 'lastcron');
		$names = ['cron' => 'Cron (Kommandozeile)', 'webcron' => 'Webcron', 'ajax' => 'AJAX'];
		$value = $names[$mode] ?? $mode;
		if ($mode === 'ajax') {
			return self::entry('cron', 'Hintergrundjobs', self::WARNING, $value, 'Bitte auf Cron oder Webcron umstellen.');
		}
		if ($last < $this->time->getTime() - 3600) {
			return self::entry('cron', 'Hintergrundjobs', self::WARNING, $value, 'Seit über einer Stunde nicht gelaufen.');
		}
		return self::entry('cron', 'Hintergrundjobs', self::OK, $value);
	}

	private function lastBackup(): array {
		$last = $this->backups->byStatus(BackupEntry::OK)[0] ?? null;
		if ($last === null) {
			return self::entry('last_backup', 'Letzte Sicherung', self::INFO, 'Noch keine Sicherung');
		}
		$limit = (int)ini_get('max_execution_time');
		$slow = PHP_SAPI !== 'cli' && $limit > 0 && $last->getSeconds() > $limit / 2;
		return self::entry('last_backup', 'Dauer der letzten Sicherung', $slow ? self::WARNING : self::OK, $last->getSeconds() . ' Sekunden',
			$slow ? "Das ist mehr als die Hälfte des Zeitlimits von $limit Sekunden. Wird es überschritten, bricht die Sicherung ab." : '');
	}

	/** Wandelt Angaben wie „512M“ um; -1 bedeutet unbegrenzt. */
	public static function bytes(string $value): int {
		$value = trim($value);
		if ($value === '' || $value === '-1') {
			return -1;
		}
		return (int)$value * match (strtolower(substr($value, -1))) {
			'g' => 1024 ** 3,
			'm' => 1024 ** 2,
			'k' => 1024,
			default => 1,
		};
	}

	private static function entry(string $id, string $label, string $status, string $value, string $hint = ''): array {
		return ['id' => $id, 'label' => $label, 'status' => $status, 'value' => $value, 'hint' => $hint];
	}
}
