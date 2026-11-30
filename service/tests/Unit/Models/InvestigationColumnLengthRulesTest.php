<?php

namespace Tests\Unit\Models;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Investigations\Models\Investigation;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * related_cases and location are varchar(255) columns, but the model rule allowed 500 characters
 * (as tags did until 2026-11-29): createWithValidation()/updateWithValidation() passed 256-500
 * characters and MySQL refused them at the INSERT/UPDATE ("Data too long", a 500); SQLite, which
 * has no length limits, stored them. The rules now say 255. Neither field is in the SPA's form
 * or the API rules (InvestigationsPlugin::getValidationRules()), so the API never reaches them;
 * every other writer goes through these rules.
 */
class InvestigationColumnLengthRulesTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'icl-partition', 'name' => 'ICL', 'description' => 'x']);
        $this->user = IdentityUser::create([
            'record_id' => 'icl-user', 'username' => 'icluser', 'email' => 'icluser@example.com',
            'password_hash' => 'password', 'partition_id' => $this->partition->record_id, 'is_active' => true,
        ]);
    }

    /** @return array<string, mixed> */
    private function attributes(string $suffix): array
    {
        return [
            'title' => 'Harbour fraud', 'case_number' => 'CASE-ICL-'.$suffix,
            'partition_id' => $this->partition->record_id, 'created_by' => $this->user->record_id,
        ];
    }

    /** @return array<string, array{string}> */
    public static function varchar255Fields(): array
    {
        return ['related_cases' => ['related_cases'], 'location' => ['location']];
    }

    #[DataProvider('varchar255Fields')]
    public function test_a_value_longer_than_the_column_is_refused_by_the_model_rules(string $field): void
    {
        try {
            Investigation::createWithValidation($this->attributes('long') + [$field => str_repeat('c', 256)]);
            $this->fail("{$field}: 256 characters passed the model rules (the column holds 255)");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }

        $investigation = Investigation::createWithValidation($this->attributes('ok') + [$field => str_repeat('c', 255)]);
        $this->assertSame(255, strlen($investigation->fresh()->{$field}));

        try {
            $investigation->updateWithValidation([$field => str_repeat('d', 256)]);
            $this->fail("{$field}: 256 characters passed the model rules on update");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
        $this->assertSame(str_repeat('c', 255), $investigation->fresh()->{$field});
    }
}
