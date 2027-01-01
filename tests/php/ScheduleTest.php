<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Tests;

use OCA\RdeNextcloudAdministration\Core\Retention;
use OCA\RdeNextcloudAdministration\Core\Schedule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScheduleTest extends TestCase {
	public static function moments(): array {
		return [
			'zu früh' => ['01:29', null, [], Schedule::NOTHING],
			'pünktlich' => ['01:30', null, [], Schedule::BACKUP],
			'verspäteter erster Versuch' => ['02:40', null, [], Schedule::BACKUP],
			'heute schon gesichert' => ['01:35', '01:31', [], Schedule::NOTHING],
			'gestern gesichert' => ['01:30', '-1 day 01:31', [], Schedule::BACKUP],
			'kurz nach einem Fehler' => ['01:35', null, ['01:30'], Schedule::NOTHING],
			'zweiter Versuch' => ['01:40', null, ['01:30'], Schedule::BACKUP],
			'dritter Versuch' => ['01:50', null, ['01:30', '01:40'], Schedule::BACKUP],
			'kein vierter Versuch' => ['02:10', null, ['01:30', '01:40', '01:50'], Schedule::NOTHING],
			'nach der Frist' => ['02:31', null, ['01:30'], Schedule::NOTHING],
			'Fehler von gestern zählen nicht' => ['01:30', null, ['-1 day 01:30', '-1 day 01:40', '-1 day 01:50'], Schedule::BACKUP],
			'Sicherung fehlt' => ['02:45', '-1 day 01:31', ['01:30'], Schedule::ALARM],
			'rechtzeitig gesichert' => ['02:45', '01:55', ['01:30'], Schedule::NOTHING],
		];
	}

	#[DataProvider('moments')]
	public function testDue(string $now, ?string $success, array $failures, string $expected): void {
		$day = new \DateTimeImmutable('2027-01-15', new \DateTimeZone('Europe/Berlin'));
		$time = static fn (string $text): int => $day->modify($text)->getTimestamp();
		self::assertSame($expected, Schedule::due($day->modify($now), '01:30', '02:30', '02:45',
			$success === null ? null : $time($success), array_map($time, $failures)));
	}

	public function testRetentionOverTwoYears(): void {
		$zone = new \DateTimeZone('Europe/Berlin');
		$day = new \DateTimeImmutable('2025-01-01 01:30', $zone);
		$kept = [];
		// Zwei Jahre lang täglich sichern und jedes Mal aufräumen, wie im Betrieb.
		for ($i = 1; $i <= 730; $i++) {
			$kept[$i] = $day->getTimestamp();
			$kept = array_diff_key($kept, array_flip(Retention::expired($kept, $zone)));
			$day = $day->modify('+1 day');
		}
		$dates = array_map(static fn (int $time): string => (new \DateTimeImmutable('@' . $time))->setTimezone($zone)->format('Y-m-d'), array_values($kept));
		sort($dates);
		self::assertSame([
			'2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31', '2026-06-30',
			'2026-07-31', '2026-08-31', '2026-09-30', '2026-10-31', '2026-11-30',
			'2026-12-13', '2026-12-20', '2026-12-25', '2026-12-26', '2026-12-27', '2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31',
		], $dates);
	}

	public function testOnlyTheNewestOfADayIsKept(): void {
		$time = strtotime('2027-01-15 01:30 UTC');
		self::assertSame([1], Retention::expired([1 => $time, 2 => $time + 3600], new \DateTimeZone('UTC')));
		self::assertSame([], Retention::expired([], new \DateTimeZone('UTC')));
	}
}
