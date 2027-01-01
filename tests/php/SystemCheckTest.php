<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Tests;

use OCA\RdeNextcloudAdministration\Service\SystemCheckService;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class SystemCheckTest extends TestCase {
	#[TestWith(['512M', 536870912])]
	#[TestWith(['2G', 2147483648])]
	#[TestWith(['64k', 65536])]
	#[TestWith(['1024', 1024])]
	#[TestWith(['-1', -1])]
	#[TestWith(['', -1])]
	public function testBytes(string $value, int $expected): void {
		self::assertSame($expected, SystemCheckService::bytes($value));
	}
}
