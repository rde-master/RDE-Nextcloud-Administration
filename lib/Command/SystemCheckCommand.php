<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Command;

use OCA\RdeNextcloudAdministration\Service\SystemCheckService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class SystemCheckCommand extends Command {
	public function __construct(
		private readonly SystemCheckService $systemCheck,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('rde:systemcheck')
			->setDescription('Prüft die Voraussetzungen und merkt sich die PHP-Werte der Kommandozeile');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$this->systemCheck->rememberCli();
		$failed = false;
		foreach ($this->systemCheck->run() as $check) {
			// Die Web-Werte stammen hier ebenfalls von der Kommandozeile und wären irreführend.
			if (str_ends_with($check['id'], '_web')) {
				continue;
			}
			$failed = $failed || $check['status'] === SystemCheckService::ERROR;
			$output->writeln(trim(sprintf('[%s] %s: %s %s', strtoupper($check['status']), $check['label'], $check['value'], $check['hint'])));
		}
		return $failed ? self::FAILURE : self::SUCCESS;
	}
}
