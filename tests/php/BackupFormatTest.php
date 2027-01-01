<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Tests;

use OCA\RdeNextcloudAdministration\Core\BackupException;
use OCA\RdeNextcloudAdministration\Core\BackupFormat;
use OCA\RdeNextcloudAdministration\Core\BackupReader;
use OCA\RdeNextcloudAdministration\Core\BackupVerifier;
use OCA\RdeNextcloudAdministration\Core\BackupWriter;
use PHPUnit\Framework\TestCase;

final class BackupFormatTest extends TestCase {
	private const PASSWORD = 'nur-fuer-tests-0123456789';

	/** @return resource */
	private static function stream(string $content = '') {
		$stream = fopen('php://temp', 'r+b');
		fwrite($stream, $content);
		rewind($stream);
		return $stream;
	}

	/** @param list<list<?string>> $rows */
	private static function backup(array $rows, int $wrongCount = 0): string {
		$stream = self::stream();
		$writer = new BackupWriter($stream, self::PASSWORD, ['created' => '2027-01-01T01:30:00+01:00']);
		$writer->record(BackupFormat::META, '{}');
		$writer->record(BackupFormat::TABLE, json_encode(['name' => 't', 'columns' => ['a', 'b'], 'create' => '']));
		$data = implode('', array_map(BackupFormat::packRow(...), $rows));
		$writer->record(BackupFormat::ROWS, $data);
		$writer->record(BackupFormat::TABLE_END, '{}');
		$writer->record(BackupFormat::CONFIG, '<?php');
		$writer->record(BackupFormat::INDEX, json_encode([
			'tables' => [['name' => 't', 'rows' => count($rows) + $wrongCount, 'sha256' => hash('sha256', $data)]],
			'config' => hash('sha256', '<?php'),
		]));
		$writer->finish();
		rewind($stream);
		return stream_get_contents($stream);
	}

	public function testRowsSurviveUnchanged(): void {
		$rows = [['ä😀', null], ['', "\0\1\2\xff"], ['0', random_bytes(700000)], [null, null]];
		$reader = new BackupReader(self::stream(self::backup($rows)));
		$read = [];
		foreach ($reader->records(self::PASSWORD) as [$type, $payload]) {
			if ($type === BackupFormat::ROWS) {
				array_push($read, ...iterator_to_array(BackupFormat::unpackRows($payload, 2), false));
			}
		}
		self::assertTrue($rows === $read);
		self::assertSame('2027-01-01T01:30:00+01:00', $reader->header['created']);
	}

	public function testPlaintextAndPasswordAreNotInTheFile(): void {
		$content = self::backup([['geheimer Inhalt', 'x']]);
		self::assertStringNotContainsString('geheimer Inhalt', $content);
		self::assertStringNotContainsString(self::PASSWORD, $content);
	}

	public function testDamageIsAlwaysNoticed(): void {
		$content = self::backup([['a', random_bytes(600000)]]);
		self::assertSame(1, BackupVerifier::verify(self::stream($content), self::PASSWORD)['tables'][0]['rows']);

		$length = strlen($content);
		$flip = static fn (int $position): string => substr_replace($content, chr(ord($content[$position]) ^ 1), $position, 1);
		$damaged = [
			'Anfang fehlt' => substr($content, 1),
			'Ende fehlt' => substr($content, 0, -1),
			'Hälfte fehlt' => substr($content, 0, intdiv($length, 2)),
			'nur der Kopf' => substr($content, 0, 300),
			'leer' => '',
			'etwas angehängt' => $content . 'x',
			'Zeitangabe im Kopf geändert' => str_replace('01:30:00', '01:31:00', $content),
			'erster Block' => $flip(600),
			'Mitte' => $flip(intdiv($length, 2)),
			'letztes Byte' => $flip($length - 1),
		];
		// Letzten Block sauber abschneiden: Alle übrigen Blöcke sind für sich gültig.
		$position = strlen(BackupFormat::MAGIC);
		$position += 4 + unpack('N', $content, $position)[1] + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;
		while ($position < $length) {
			$last = $position;
			$position += 4 + unpack('N', $content, $position)[1];
		}
		$damaged['letzter Block fehlt'] = substr($content, 0, $last);

		foreach ($damaged as $name => $variant) {
			try {
				BackupVerifier::verify(self::stream($variant), self::PASSWORD);
				self::fail("Nicht bemerkt: $name");
			} catch (BackupException $e) {
				self::assertNotSame('', $e->getMessage());
			}
		}
	}

	public function testWrongPassword(): void {
		$this->expectExceptionMessage('Das Passwort ist falsch');
		BackupVerifier::verify(self::stream(self::backup([])), 'ein-anderes-passwort');
	}

	public function testWrongRowCountIsNoticed(): void {
		$this->expectException(BackupException::class);
		BackupVerifier::verify(self::stream(self::backup([['a', 'b']], 1)), self::PASSWORD);
	}

	public function testFullDiskIsReported(): void {
		if (!is_writable('/dev/full')) {
			self::markTestSkipped('/dev/full fehlt');
		}
		$this->expectExceptionMessage('Speicher voll');
		$stream = fopen('/dev/full', 'wb');
		stream_set_write_buffer($stream, 0);
		(new BackupWriter($stream, self::PASSWORD, []))->finish();
	}
}
