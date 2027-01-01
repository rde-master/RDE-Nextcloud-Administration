<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Migration;

use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

final class Version000200Date20270101000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, \Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('rde_nca_sort')) {
			return null;
		}
		$table = $schema->createTable('rde_nca_sort');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('user_id', Types::STRING, ['length' => 64, 'notnull' => true]);
		$table->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('old_folder_id', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('old_path', Types::TEXT, ['notnull' => true]);
		$table->addColumn('new_path', Types::TEXT, ['notnull' => true]);
		// Je eine JSON-Liste aus {id, name}.
		$table->addColumn('tags_added', Types::TEXT, ['notnull' => true]);
		$table->addColumn('tags_removed', Types::TEXT, ['notnull' => true]);
		$table->addColumn('tags_failed', Types::TEXT, ['notnull' => true]);
		$table->addColumn('created_folder_id', Types::BIGINT, ['notnull' => false]);
		$table->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('undone_at', Types::BIGINT, ['notnull' => false]);
		$table->setPrimaryKey(['id']);
		$table->addIndex(['user_id', 'id'], 'rde_nca_sort_user');
		return $schema;
	}
}
