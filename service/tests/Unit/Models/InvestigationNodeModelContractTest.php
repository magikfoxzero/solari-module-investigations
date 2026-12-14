<?php

namespace Tests\Unit\Models;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use NewSolari\People\Models\Person;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * InvestigationNode's own rules:
 * - a node created with a size on one axis only keeps it, and takes its type's default
 *   (DEFAULT_DIMENSIONS) on the other;
 * - its bounds are numbers (array{left: float, ...}): a node created without a position is at
 *   (0, 0), as the columns' defaults store it, and one without a size is 0 x 0;
 * - every type's effective style has its three colours (getEntityTypeVisuals(): "always has all
 *   three colours", a default set for other types);
 * - a person whose record has no full name is labelled by first and last name, either alone, and by
 *   the record's other label fields without both (checked with a model for 'person' whose full name
 *   is empty: Person's own accessor always gives one, so only another model registered for the
 *   type reaches this rule).
 */
class InvestigationNodeModelContractTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $user;

    private Investigation $investigation;

    /** @var array<string, class-string>|null */
    private ?array $morphMap = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-nmc-p1', 'name' => 'P1', 'description' => 't']);
        $this->user = IdentityUser::create([
            'record_id' => 'inv-nmc-user', 'username' => 'invnmcuser', 'email' => 'invnmc@example.com',
            'password_hash' => 'password', 'partition_id' => $this->partition->record_id, 'is_active' => true,
        ]);
        $this->investigation = Investigation::create([
            'record_id' => (string) Str::uuid(), 'title' => 'Case', 'case_number' => 'CASE-NMC-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->user->record_id,
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->morphMap !== null) {
            Relation::morphMap($this->morphMap, false);
        }
        parent::tearDown();
    }

    #[Test]
    public function a_size_on_one_axis_only_is_kept_and_the_other_is_the_types_default(): void
    {
        // person: 180 x 80
        $wide = $this->node(['width' => 300])->fresh();
        $tall = $this->node(['height' => 250])->fresh();

        $this->assertSame([300.0, 80.0], [$wide?->width, $wide?->height]);
        $this->assertSame([180.0, 250.0], [$tall?->width, $tall?->height]);
    }

    #[Test]
    public function bounds_are_numbers_from_zero_without_a_position_or_size(): void
    {
        $this->assertSame(['left' => 0.0, 'top' => 0.0, 'right' => 180.0, 'bottom' => 80.0, 'width' => 180.0, 'height' => 80.0],
            $this->node([])->bounds, 'created without a position');
        $this->assertSame(['left' => 0.0, 'top' => 0.0, 'right' => 0.0, 'bottom' => 0.0, 'width' => 0.0, 'height' => 0.0],
            (new InvestigationNode(['entity_type' => 'person']))->bounds, 'neither position nor size');
    }

    #[Test]
    public function every_types_effective_style_has_its_three_colours(): void
    {
        $types = ['person', 'entity', 'place', 'event', 'note', 'task', 'file', 'hypothesis', 'motive', 'blocknote', 'inventory_object', 'another_type'];
        foreach ($types as $type) {
            $style = (new InvestigationNode(['entity_type' => $type]))->effective_style;
            $this->assertSame(['backgroundColor', 'borderColor', 'textColor'], array_keys($style), $type);
            foreach ($style as $colour) {
                $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $colour, $type);
            }
        }
    }

    #[Test]
    public function a_person_without_a_full_name_is_labelled_by_first_and_last_name(): void
    {
        $this->morphMap = Relation::morphMap();
        Relation::morphMap(['person' => PersonWithoutFullName::class]);

        $cases = [
            'both' => ['Ada', 'Lovelace', 'Ada Lovelace'],
            'first only' => ['Ada', '', 'Ada'],
            'last only' => ['', 'Lovelace', 'Lovelace'],
            'neither: the title' => ['', '', 'Countess'],
        ];
        foreach ($cases as $case => [$first, $last, $label]) {
            $person = Person::create([
                'first_name' => $first, 'last_name' => $last, 'title' => 'Countess', 'partition_id' => $this->partition->record_id,
                'created_by' => $this->user->record_id, 'is_public' => false,
            ]);
            $node = $this->node(['entity_id' => $person->record_id]);
            $this->assertInstanceOf(PersonWithoutFullName::class, $node->resolveEntity(), "{$case}: the model registered for 'person'");
            $this->assertSame($label, $node->display_label, $case);
        }
    }

    /** @param array<string, mixed> $attributes a person node of the case, with these attributes */
    private function node(array $attributes): InvestigationNode
    {
        return InvestigationNode::create([
            'investigation_id' => $this->investigation->record_id, 'entity_type' => 'person', 'entity_id' => (string) Str::uuid(),
            'partition_id' => $this->partition->record_id, ...$attributes,
        ]);
    }
}

/** A model for 'person' without a full name (Person's accessor always builds one). */
class PersonWithoutFullName extends Person
{
    public function getFullNameAttribute(): string
    {
        return '';
    }
}
