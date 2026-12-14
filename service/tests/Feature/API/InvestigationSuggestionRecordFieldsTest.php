<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use NewSolari\AIService\Contracts\AIServiceInterface;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use NewSolari\People\Models\Person;
use NewSolari\Places\Models\Place;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The suggestion analysis sends the AI each readable node's record from the record's real columns, as a node's summary
 * does (the owner's decision, 2026-12-12: addresses, dates and similar details reach the provider). It asked for a
 * place's `address` and a person's `occupation` and `organization`, which no record has: a place's street address and
 * its parts now go, and nothing for the two person fields (no column). An event's dates go as their day (a date
 * column: 2026-03-14, not 2026-03-14 00:00:00), with its start and end times. The AI is a Mockery double: no provider.
 */
class InvestigationSuggestionRecordFieldsTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, array<int|string, mixed>> what each AI method was given */
    private array $sent = [];

    #[Test]
    public function test_the_analysis_sends_each_records_real_columns(): void
    {
        Http::preventStrayRequests();
        $partition = IdentityPartition::create(['record_id' => 'inv-srf-p1', 'name' => 'P1', 'description' => 't']);
        $owner = IdentityUser::create([
            'record_id' => 'inv-srf-owner', 'partition_id' => $partition->record_id, 'username' => 'invsrfowner',
            'email' => 'invsrfowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $investigation = Investigation::create([
            'record_id' => 'inv-srf-case', 'title' => 'Case', 'case_number' => 'CASE-SRF-001',
            'partition_id' => $partition->record_id, 'created_by' => $owner->record_id, 'is_public' => false,
        ]);
        $ai = \Mockery::mock(AIServiceInterface::class);
        $keep = function (string $method, array $result) {
            return function (array $given) use ($method, $result): array {
                $this->sent[$method] = $given;

                return $result;
            };
        };
        $ai->shouldReceive('detectSemanticDuplicates')->andReturnUsing($keep('detectSemanticDuplicates', ['duplicates' => []]));
        $ai->shouldReceive('suggestMissingConnections')->andReturnUsing($keep('suggestMissingConnections', ['suggestions' => []]));
        $this->app->instance(AIServiceInterface::class, $ai);

        $owned = ['partition_id' => $partition->record_id, 'created_by' => $owner->record_id, 'is_public' => false];
        $records = [
            'place' => [Place::create($owned + [
                'name' => 'Old Mill', 'street_address' => '12 Quay Road', 'street_address_2' => 'Unit 4', 'city' => 'Millbrook',
                'state' => 'Kent', 'postal_code' => 'ME1 1AA', 'country' => 'United Kingdom',
            ]), "Old Mill\nAddress: 12 Quay Road\nAddress line 2: Unit 4\nCity: Millbrook\nState: Kent\nPostal code: ME1 1AA\nCountry: United Kingdom"],
            'event' => [Event::create($owned + [
                'title' => 'Harbour meeting', 'location' => 'Pier 4',
                'start_date' => '2026-03-14', 'start_time' => '09:30:00', 'end_date' => '2026-03-15', 'end_time' => '17:00:00',
            ]), "Harbour meeting\nStart date: 2026-03-14\nStart time: 09:30:00\nEnd date: 2026-03-15\nEnd time: 17:00:00\nLocation: Pier 4"],
            'person' => [Person::create($owned + ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'title' => 'Countess', 'notes' => 'mathematician']),
                "Countess\nmathematician\nAda Lovelace"],
        ];
        $expected = [];
        $x = 0;
        foreach ($records as $type => [$record, $text]) {
            $node = InvestigationNode::create([
                'investigation_id' => $investigation->record_id, 'entity_type' => $type, 'entity_id' => $record->getKey(),
                'x' => $x += 300, 'y' => 0, 'partition_id' => $partition->record_id,
            ]);
            $expected[$node->record_id] = $text;
        }

        $this->authenticateAs($owner, $partition->record_id)
            ->postJson("/api/investigations/{$investigation->record_id}/ai/analyze-suggestions")
            ->assertStatus(200)
            ->assertJsonPath('value', true);

        foreach (['detectSemanticDuplicates', 'suggestMissingConnections'] as $method) {
            $sent = [];
            foreach ($this->sent[$method] ?? [] as $entity) {
                $sent[(string) $entity['id']] = (string) $entity['content'];
            }
            ksort($sent);
            ksort($expected);
            $this->assertSame($expected, $sent, $method);
        }
    }
}
