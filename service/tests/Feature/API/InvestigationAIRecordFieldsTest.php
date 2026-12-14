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
use NewSolari\Places\Models\Place;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A node's summary sends the AI the linked record's own details, read from the record's real columns
 * (owner, 2026-12-12; found by MUT8-INVW): extractEntityContent() asked for `address`, `event_date` and
 * `original_name`, which no record has (places: street_address and its parts; events: start_date /
 * end_date; files: original_filename), so a place's address, an event's dates and a file's name never
 * reached the AI. Fields that exist on no record (occupation, bio, body, hypothesis, evidence, motive)
 * were dropped: a person's title and notes, a note's content and a hypothesis's or motive's name and
 * description already go as the common fields. A file's name: InvestigationAINodeRecordTextTest (the
 * files module is not installed in this service; that test's stand-in table has a file's columns).
 * The AI provider is faked: no real call is made.
 */
class InvestigationAIRecordFieldsTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> what summarizeText was given, call by call */
    private array $sent = [];

    #[Test]
    public function test_a_places_address_and_an_events_dates_reach_the_ai(): void
    {
        Http::preventStrayRequests();
        $partition = IdentityPartition::create(['record_id' => 'inv-aif-p1', 'name' => 'P1', 'description' => 't']);
        $owner = IdentityUser::create([
            'record_id' => 'inv-aif-owner', 'partition_id' => $partition->record_id, 'username' => 'invaifowner',
            'email' => 'invaifowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $investigation = Investigation::create([
            'record_id' => 'inv-aif-case', 'title' => 'Case', 'case_number' => 'CASE-AIF-001',
            'partition_id' => $partition->record_id, 'created_by' => $owner->record_id, 'is_public' => false,
        ]);
        $ai = \Mockery::mock(AIServiceInterface::class);
        $ai->shouldReceive('summarizeText')->andReturnUsing(function (string $text): array {
            $this->sent[] = $text;

            return ['summary' => 's', 'keyPoints' => []];
        });
        $this->app->instance(AIServiceInterface::class, $ai);
        $owned = ['partition_id' => $partition->record_id, 'created_by' => $owner->record_id, 'is_public' => false];
        $records = [
            'place' => [Place::create($owned + [
                'name' => 'Old Mill', 'street_address' => '12 Quay Road', 'street_address_2' => 'Unit 4', 'city' => 'Millbrook',
                'state' => 'Kent', 'postal_code' => 'ME1 1AA', 'country' => 'United Kingdom',
            ]), ['Name: Old Mill', 'Address: 12 Quay Road', 'Address line 2: Unit 4', 'City: Millbrook', 'State: Kent', 'Postal code: ME1 1AA', 'Country: United Kingdom']],
            'event' => [Event::create($owned + ['title' => 'Harbour meeting', 'start_date' => '2026-03-14', 'end_date' => '2026-03-15']),
                ['Title: Harbour meeting', 'Start date: 2026-03-14', 'End date: 2026-03-15']],
        ];
        $x = 0;
        foreach ($records as $type => [$record, $expected]) {
            $node = InvestigationNode::create([
                'investigation_id' => $investigation->record_id, 'entity_type' => $type, 'entity_id' => $record->getKey(),
                'x' => $x += 300, 'y' => 0, 'partition_id' => $partition->record_id,
            ]);
            $this->sent = [];
            $this->authenticateAs($owner, $partition->record_id)
                ->postJson("/api/investigations/{$investigation->record_id}/ai/summarize-node", ['node_id' => $node->record_id])
                ->assertStatus(200);
            $this->assertCount(1, $this->sent, $type);
            foreach ($expected as $line) {
                if (! str_contains($this->sent[0], $line)) {
                    $missing[$type][] = "'{$line}' not in: ".str_replace("\n", ' | ', $this->sent[0]);
                }
            }
        }
        $this->assertSame([], $missing ?? []);
    }
}
