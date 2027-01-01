<?php

/** Fügt den Kern der App und die Bedienung zu einer einzigen Datei restore.php zusammen. */

declare(strict_types=1);

$root = dirname(__DIR__);
$parts = [];
foreach (['BackupException', 'BackupFormat', 'BackupWriter', 'BackupReader', 'BackupVerifier', 'Database', 'Dumper', 'Restorer'] as $class) {
	$parts[] = "$root/lib/Core/$class.php";
}
$parts[] = "$root/tools/restore/main.php";

$code = <<<'PHP'
	<?php

	/**
	 * Stellt Nextcloud-Datenbanken aus .rdebak-Dateien wieder her.
	 * Erzeugt aus dem Quellcode von RDE-Nextcloud-Administration. Lizenz: MIT
	 */

	declare(strict_types=1);

	namespace {
		if (PHP_SAPI !== 'cli') {
			http_response_code(404);
			exit;
		}
		if (PHP_VERSION_ID < 80300) {
			fwrite(STDERR, "Nötig ist PHP 8.3 oder neuer, hier läuft " . PHP_VERSION . ".\n");
			exit(1);
		}

		/** Manche Konfigurationsdateien fragen Nextcloud nach ihrem Ordner. Hier läuft aber keine Nextcloud. */
		final class OC {
			public static string $SERVERROOT = '';
			public static string $WEBROOT = '';
			public static string $configDir = '';
			public static bool $CLI = true;
		}
	}

	PHP;
foreach ($parts as $file) {
	$source = file_get_contents($file);
	if (!preg_match('/^<\?php\s+declare\(strict_types=1\);\s+namespace ([\w\\\\]+);\n(.*)$/s', $source, $match)) {
		throw new RuntimeException("Unerwarteter Aufbau: $file");
	}
	$code .= "\nnamespace {$match[1]} {\n" . rtrim($match[2]) . "\n}\n";
}
file_put_contents($argv[1], $code);
