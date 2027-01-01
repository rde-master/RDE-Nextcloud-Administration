<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Tool;

use OCA\RdeNextcloudAdministration\Core\BackupException;
use OCA\RdeNextcloudAdministration\Core\BackupFormat;
use OCA\RdeNextcloudAdministration\Core\BackupReader;
use OCA\RdeNextcloudAdministration\Core\BackupVerifier;
use OCA\RdeNextcloudAdministration\Core\BackupWriter;
use OCA\RdeNextcloudAdministration\Core\Database;
use OCA\RdeNextcloudAdministration\Core\Dumper;
use OCA\RdeNextcloudAdministration\Core\Restorer;

/** Bedienung von restore.php auf der Kommandozeile. */
final class RestoreTool {
	private const HELP = <<<'TEXT'
		Wiederherstellung von Nextcloud-Datenbanksicherungen (.rdebak)

		  php restore.php pruefen    <Sicherung>
		  php restore.php auflisten  <Sicherung oder Ordner>
		  php restore.php entpacken  <Sicherung> <leerer Zielordner>
		  php restore.php einspielen <Sicherung> --nextcloud=<Ordner der Nextcloud>

		Nach dem Einspielen und einer Kontrolle:
		  php restore.php einspielen --zuruecknehmen --nextcloud=<Ordner der Nextcloud>
		  php restore.php einspielen --aufraeumen    --nextcloud=<Ordner der Nextcloud>

		Vor dem Tausch der Tabellen abbrechen:
		  php restore.php einspielen --abbrechen     --nextcloud=<Ordner der Nextcloud>

		Das Passwort wird abgefragt und nie als Parameter angegeben.

		TEXT;

	/** @param list<string> $arguments */
	public static function main(array $arguments): int {
		$options = [];
		$words = [];
		foreach ($arguments as $argument) {
			if (preg_match('/^--([a-z]+)(?:=(.*))?$/s', $argument, $match)) {
				$options[$match[1]] = $match[2] ?? '';
			} else {
				$words[] = $argument;
			}
		}
		try {
			foreach (['sodium', 'zlib', 'mbstring'] as $extension) {
				if (!extension_loaded($extension)) {
					throw new BackupException("Die PHP-Erweiterung $extension fehlt.");
				}
			}
			$unknown = array_diff(array_keys($options), ['nextcloud', 'zuruecknehmen', 'aufraeumen', 'abbrechen', 'ja']);
			if ($unknown !== []) {
				throw new BackupException('Unbekannte Angabe: --' . implode(', --', $unknown));
			}
			return match ([$words[0] ?? '', count($words)]) {
				['pruefen', 2] => self::check($words[1]),
				['auflisten', 2] => is_dir($words[1]) ? self::listFolder($words[1]) : self::listContents($words[1]),
				['entpacken', 3] => self::extract($words[1], $words[2]),
				['einspielen', 1], ['einspielen', 2] => self::restore($words[1] ?? null, $options),
				default => self::help(),
			};
		} catch (BackupException $e) {
			fwrite(STDERR, 'Fehler: ' . $e->getMessage() . "\n");
			return 1;
		} catch (\PDOException $e) {
			// Der volle Text kann Inhalte der Datenbank enthalten.
			fwrite(STDERR, 'Fehler in der Datenbank: ' . $e->getCode() . ' ' . ($e->errorInfo[1] ?? '') . "\n");
			return 1;
		}
	}

	private static function help(): int {
		fwrite(STDERR, self::HELP);
		return 2;
	}

	private static function check(string $file): int {
		$index = BackupVerifier::verify(self::open($file), self::password());
		self::say('In Ordnung: ' . self::summary($index));
		return 0;
	}

	private static function listFolder(string $folder): int {
		$files = glob(rtrim($folder, '/') . '/*.rdebak') ?: [];
		foreach ($files as $file) {
			try {
				$header = (new BackupReader(self::open($file)))->header;
				self::say(sprintf('%s  Nextcloud %s  Passwort %s  %s MB', basename($file), $header['nextcloud'] ?? '?', $header['passwordId'] ?? '?', number_format(filesize($file) / 1e6, 1, ',', '')));
			} catch (BackupException $e) {
				self::say(basename($file) . '  ' . $e->getMessage());
			}
		}
		self::say(count($files) . ' Sicherungen');
		return 0;
	}

	private static function listContents(string $file): int {
		$index = BackupVerifier::verify(self::open($file), self::password());
		foreach ($index['tables'] as $table) {
			self::say(sprintf('%10d  %s%s', $table['rows'], $index['prefix'], $table['name']));
		}
		self::say(self::summary($index));
		return 0;
	}

	private static function extract(string $file, string $folder): int {
		if (is_dir($folder) ? count(scandir($folder)) > 2 : !@mkdir($folder, 0700, true)) {
			throw new BackupException('Der Zielordner muss leer sein oder sich anlegen lassen.');
		}
		$password = self::password();
		// Erst alles prüfen, dann schreiben.
		$index = BackupVerifier::verify(self::open($file), $password);
		umask(0077);
		$sql = fopen($folder . '/datenbank.sql', 'xb');
		self::write($sql, "SET NAMES utf8mb4;\nSET time_zone = '+00:00', sql_mode = 'NO_AUTO_VALUE_ON_ZERO', foreign_key_checks = 0, unique_checks = 0;\n");
		$table = null;
		foreach ((new BackupReader(self::open($file)))->records($password) as [$type, $payload]) {
			if ($type === BackupFormat::TABLE) {
				$table = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
				self::write($sql, "\n" . $table['create'] . ";\n");
			} elseif ($type === BackupFormat::ROWS) {
				$start = 'INSERT INTO ' . Database::quote($index['prefix'] . $table['name']) . ' (' . implode(', ', array_map(Database::quote(...), $table['columns'])) . ') VALUES ';
				foreach (BackupFormat::unpackRows($payload, count($table['columns'])) as $row) {
					self::write($sql, $start . '(' . implode(',', array_map(self::literal(...), $row)) . ");\n");
				}
			} elseif ($type === BackupFormat::CONFIG) {
				$config = fopen($folder . '/config.php', 'xb');
				self::write($config, $payload);
				fclose($config);
			}
		}
		fclose($sql);
		self::say('Entpackt: ' . self::summary($index));
		self::say('Achtung: Die Dateien in ' . $folder . ' sind unverschlüsselt und enthalten Zugangsdaten. Bitte nach Gebrauch löschen.');
		return 0;
	}

	/** Ohne Datenbankverbindung: Anführungszeichen nach den Regeln von MySQL. */
	private static function literal(?string $value): string {
		return match (true) {
			$value === null => 'NULL',
			$value === '' => "''",
			!mb_check_encoding($value, 'UTF-8') => '0x' . bin2hex($value),
			default => "'" . strtr($value, ['\\' => '\\\\', "'" => "\\'", "\0" => '\\0', "\n" => '\\n', "\r" => '\\r', "\x1a" => '\\Z']) . "'",
		};
	}

	/** @param array<string, string> $options */
	private static function restore(?string $file, array $options): int {
		$root = rtrim($options['nextcloud'] ?? '', '/');
		$configFile = (getenv('NEXTCLOUD_CONFIG_DIR') ?: $root . '/config') . '/config.php';
		if ($root === '' || !is_file($configFile)) {
			throw new BackupException('Mit --nextcloud=… bitte den Ordner angeben, in dem config/config.php liegt.');
		}
		\OC::$SERVERROOT = (string)realpath($root);
		\OC::$configDir = dirname($configFile) . '/';
		$config = self::readConfig($configFile);
		if (($config['dbtype'] ?? '') !== 'mysql') {
			throw new BackupException('Unterstützt werden nur MySQL und MariaDB.');
		}
		$database = new Database($config);
		if (!$database->lock((string)($config['instanceid'] ?? ''))) {
			throw new BackupException('Es läuft gerade eine Sicherung oder Wiederherstellung.');
		}
		// Derselbe Ort wie in der App, damit beide Wege voneinander wissen.
		$restorer = new Restorer($database, rtrim($config['datadirectory'] ?? $root . '/data', '/') . '/rde_wiederherstellung/stand.json');
		$restorer->repair();
		$maintenance = dirname($configFile) . '/rde-wartung.config.php';

		if (isset($options['abbrechen'])) {
			$restorer->cancel();
			self::say('Abgebrochen. An der Nextcloud wurde nichts geändert.');
			return 0;
		}
		if (isset($options['zuruecknehmen'])) {
			self::confirm('Alles, was seit dem Einspielen passiert ist, geht in der Datenbank verloren.', $options);
			self::inMaintenance($maintenance, $restorer->undo(...));
			self::say('Zurückgenommen. Die Datenbank ist wieder auf dem Stand vor dem Einspielen.');
			return 0;
		}
		if (isset($options['aufraeumen'])) {
			self::confirm('Die alten Tabellen werden endgültig gelöscht. Danach ist Zurücknehmen nicht mehr möglich.', $options);
			$restorer->finish();
			self::say('Die alten Tabellen sind gelöscht.');
			return 0;
		}
		if ($file === null) {
			return self::help();
		}

		$password = self::password();
		if ($restorer->state() === null) {
			self::say('Die Sicherung wird geprüft …');
			$index = BackupVerifier::verify(self::open($file), $password);
			Restorer::checkVersion($index, (string)($config['version'] ?? '0'));
			self::say(self::summary($index));
			self::confirm('Alles, was seit dieser Sicherung passiert ist, geht in der Datenbank verloren.', $options);
			if ($database->tables() !== []) {
				self::say('Die aktuelle Datenbank wird vorher gesichert, mit demselben Passwort …');
				self::safetyBackup($config, $configFile, dirname($file), $password);
			}
			$restorer->begin($index, (string)($config['version'] ?? '0'), ['prefix' => $index['prefix']]);
		} else {
			self::say('Eine angefangene Wiederherstellung wird fortgesetzt.');
		}
		if ($restorer->state()['phase'] === Restorer::SWAPPED) {
			throw new BackupException('Die Tabellen sind schon getauscht. Möglich sind jetzt --zuruecknehmen oder --aufraeumen.');
		}
		while ($restorer->state()['phase'] === Restorer::IMPORT && !$restorer->import(self::open($file), $password, 30)) {
			self::say(sprintf('  %d von %d Zeilen', $restorer->state()['imported'], $restorer->state()['rows']));
		}
		self::inMaintenance($maintenance, $restorer->swap(...));
		self::say("Fertig. Bitte die Nextcloud jetzt kontrollieren.\nDanach entweder --aufraeumen oder --zuruecknehmen.");
		self::say("Außerdem im Nextcloud-Ordner ausführen, damit neuere Dateien wieder erscheinen und Sync-Programme nichts löschen:\n  php occ maintenance:data-fingerprint\n  php occ files:scan --all");
		return 0;
	}

	/** Nextcloud liest jede *.config.php mit. So bleibt die config.php selbst unberührt. */
	private static function inMaintenance(string $file, \Closure $action): void {
		if (@file_put_contents($file, "<?php\n\$CONFIG = ['maintenance' => true];\n") === false) {
			throw new BackupException('Der Wartungsmodus ließ sich nicht einschalten: Der Ordner config ist nicht beschreibbar.');
		}
		chmod($file, 0644);
		try {
			// Laufende Anfragen noch zu Ende kommen lassen.
			sleep(3);
			$action();
		} finally {
			unlink($file);
		}
	}

	private static function safetyBackup(array $config, string $configFile, string $folder, #[\SensitiveParameter] string $password): void {
		$path = $folder . '/vor-wiederherstellung_' . date('Y-m-d_His') . '.rdebak';
		umask(0077);
		$stream = @fopen($path, 'x+b');
		if ($stream === false) {
			throw new BackupException('Neben der Sicherung konnte keine Datei angelegt werden.');
		}
		$meta = ['created' => date(DATE_ATOM), 'nextcloud' => (string)$config['version'], 'passwordId' => ''];
		// Eigene Verbindung, weil die Momentaufnahme eine eigene Transaktion braucht.
		$database = new Database($config);
		Dumper::dump($database, new BackupWriter($stream, $password, $meta), $configFile, $meta + [
			'instance' => (string)($config['instanceid'] ?? ''), 'prefix' => $database->prefix, 'database' => 'mysql',
		], static function (): void {
		});
		rewind($stream);
		BackupVerifier::verify($stream, $password);
		fclose($stream);
		self::say('  ' . $path);
	}

	/** @return array<string, mixed> */
	private static function readConfig(string $main): array {
		$all = [];
		foreach ([$main, ...(glob(dirname($main) . '/*.config.php') ?: [])] as $file) {
			$CONFIG = [];
			try {
				include $file;
			} catch (\Throwable $e) {
				throw new BackupException('Die Konfigurationsdatei ' . basename($file) . ' ist nicht lesbar: ' . $e->getMessage());
			}
			$all = array_merge($all, $CONFIG);
		}
		return $all;
	}

	/** @param array<string, string> $options */
	private static function confirm(string $warning, array $options): void {
		self::say('ACHTUNG: ' . $warning);
		if (isset($options['ja'])) {
			return;
		}
		echo 'Zum Fortfahren „ja“ eingeben: ';
		if (trim((string)fgets(STDIN)) !== 'ja') {
			throw new BackupException('Abgebrochen.');
		}
	}

	private static function password(): string {
		$terminal = stream_isatty(STDIN);
		$hidden = false;
		if ($terminal) {
			echo 'Backup-Passwort: ';
			if (function_exists('shell_exec')) {
				@shell_exec('stty -echo 2>/dev/null');
				$hidden = true;
			}
		}
		try {
			$password = rtrim((string)fgets(STDIN), "\r\n");
		} finally {
			if ($hidden) {
				@shell_exec('stty echo 2>/dev/null');
			}
		}
		if ($terminal) {
			echo "\n";
		}
		return $password;
	}

	/** @return resource */
	private static function open(string $file) {
		$stream = is_file($file) ? @fopen($file, 'rb') : false;
		return $stream !== false ? $stream : throw new BackupException("Die Datei $file ist nicht lesbar.");
	}

	/** @param resource $stream */
	private static function write($stream, string $data): void {
		if (@fwrite($stream, $data) !== strlen($data)) {
			throw new BackupException('Schreiben ist fehlgeschlagen. Vermutlich ist der Speicher voll.');
		}
	}

	/** @param array<string, mixed> $index */
	private static function summary(array $index): string {
		return sprintf('Sicherung vom %s, Nextcloud %s, %d Tabellen, %d Zeilen', $index['created'], $index['nextcloud'], count($index['tables']), array_sum(array_column($index['tables'], 'rows')));
	}

	private static function say(string $text): void {
		echo $text, "\n";
	}
}

exit(RestoreTool::main(array_slice($argv, 1)));
