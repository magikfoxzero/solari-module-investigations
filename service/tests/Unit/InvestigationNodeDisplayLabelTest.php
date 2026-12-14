<?php

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use NewSolari\People\Models\Person;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A node's label when the user set none: a person's full name, else the record's title (or name,
 * file name, subject, description), trimmed and cut to 50 characters (47 and "..."); the record's
 * id when it has none of them; "Unknown Entity" when the record is gone or its type unknown.
 */
class InvestigationNodeDisplayLabelTest extends TestCase
{
    use RefreshDatabase;

    private Investigation $case;

    protected function setUp(): void
    {
        parent::setUp();
        $partition = IdentityPartition::create(['record_id' => 'inv-label-p1', 'name' => 'P1', 'description' => 't']);
        $this->case = Investigation::create([
            'record_id' => 'inv-label-case', 'title' => 'Case', 'case_number' => 'CASE-LABEL-001',
            'partition_id' => $partition->record_id, 'created_by' => 'inv-label-user', 'is_public' => false,
        ]);
    }

    private function node(string $type, string $entityId): InvestigationNode
    {
        return InvestigationNode::create([
            'investigation_id' => $this->case->record_id, 'entity_type' => $type, 'entity_id' => $entityId,
            'x' => 0, 'y' => 0, 'partition_id' => $this->case->partition_id,
        ]);
    }

    private function event(string $title): Event
    {
        return Event::create([
            'title' => $title, 'description' => null, 'start_date' => '2026-03-14', 'end_date' => '2026-03-14',
            'partition_id' => $this->case->partition_id, 'created_by' => 'inv-label-user', 'is_public' => false,
        ]);
    }

    #[Test]
    public function test_a_person_is_labelled_by_full_name(): void
    {
        DB::table('people')->insert([
            'record_id' => 'person-label-1', 'prefix' => 'Dr', 'first_name' => 'Ada', 'middle_name' => 'M', 'last_name' => 'Lovelace',
            'title' => 'Analyst', 'partition_id' => $this->case->partition_id, 'created_by' => 'inv-label-user', 'is_public' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $fullName = Person::query()->whereKey('person-label-1')->firstOrFail()->full_name;
        $this->assertStringContainsString('Lovelace', $fullName);

        $this->assertSame($fullName, $this->node('person', 'person-label-1')->display_label);
    }

    #[Test]
    public function test_a_record_is_labelled_by_its_title_trimmed_and_cut_to_fifty(): void
    {
        $this->assertSame('Board meeting', $this->node('event', $this->event('  Board meeting  ')->record_id)->display_label);

        $fifty = str_repeat('a', 50);
        $this->assertSame($fifty, $this->node('event', $this->event($fifty)->record_id)->display_label);

        $long = str_repeat('b', 47).'cdefghij';
        $this->assertSame(str_repeat('b', 47).'...', $this->node('event', $this->event($long)->record_id)->display_label);
    }

    #[Test]
    public function test_without_any_label_field_the_records_id_and_without_a_record_unknown(): void
    {
        $untitled = $this->event('0'); // "0" is no label (the old ! empty() checks)
        $this->assertSame($untitled->record_id, $this->node('event', $untitled->record_id)->display_label);

        $this->assertSame('Unknown Entity', $this->node('event', 'event-that-is-not-there')->display_label);
        $this->assertSame('Unknown Entity', $this->node('spaceship', 'spaceship-1')->display_label);
    }
}
