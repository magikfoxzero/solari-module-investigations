<?php

namespace Tests\Feature\API;

require_once __DIR__.'/../../../vendor/newsolari/core/tests/Support/RefreshDatabaseWithProbeTables.php';
require_once __DIR__.'/../../../vendor/newsolari/core/tests/Support/DeletedCaseScenarios.php';

use Illuminate\Database\Schema\Blueprint;
use NewSolari\Core\Tests\Support\DeletedCaseScenarios;
use NewSolari\Core\Tests\Support\RefreshDatabaseWithProbeTables;
use NewSolari\Tasks\TasksPlugin;
use Tests\TestCase;

/**
 * DeletedCaseScenarios in the investigations service, which loads eight of the modules whose records a
 * case makes: the answers and the records left are the webos app's. The tables of the others are here
 * as in the shared database, for this class only.
 */
class DeletedCaseKeepsItsRecordsTest extends TestCase
{
    use DeletedCaseScenarios;
    use RefreshDatabaseWithProbeTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertFalse(class_exists(TasksPlugin::class), 'the service does not load every module');
        $this->cast();
    }

    /** @return array<string, \Closure(Blueprint): void> */
    protected function probeTables(): array
    {
        $tables = [];
        foreach (self::ALWAYS_KEPT as $table => $columns) {
            $tables[$table] = function (Blueprint $made) use ($columns): void {
                $made->string('record_id', 36)->primary();
                foreach ([...array_keys($columns), 'partition_id', 'created_by', 'updated_by', 'deleted_by', 'source_plugin', 'source_record_id'] as $column) {
                    $made->string($column, 64)->nullable();
                }
                $made->boolean('is_public')->default(false);
                $made->boolean('deleted')->default(false);
                $made->timestamps();
            };
        }

        return $tables;
    }
}
