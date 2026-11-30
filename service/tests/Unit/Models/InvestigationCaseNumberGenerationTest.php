<?php

namespace Tests\Unit\Models;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Investigations\Models\Investigation;
use Tests\TestCase;

/**
 * An investigation created without a case number gets one generated: INV-<year>-<mdHis>-<suffix>.
 * The suffix was the first four hex digits of md5(uniqid()) - uniqid() is the clock, not a random
 * source (semgrep flagged the md5) - and nothing checked the result: two investigations created
 * in the same second in one partition had a 1 in 65,536 chance of the same number, and the
 * (partition_id, case_number) unique index then made the second create a database error. The
 * suffix is now Str::random() (random_bytes) and a number already used in the partition - a
 * soft-deleted investigation's included, the index still holds it - is drawn again.
 */
class InvestigationCaseNumberGenerationTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-11-30 12:34:56';

    private const TAKEN = 'INV-2026-1130123456-AAAAAA';

    private IdentityUser $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::NOW);
        foreach (['icg-partition-a', 'icg-partition-b'] as $partition) {
            IdentityPartition::create(['record_id' => $partition, 'name' => $partition, 'description' => 'x']);
        }
        $this->user = IdentityUser::create([
            'record_id' => 'icg-user', 'username' => 'icguser', 'email' => 'icguser@example.com',
            'password_hash' => 'password', 'partition_id' => 'icg-partition-a', 'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Str::createRandomStringsNormally();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function investigation(string $partition, ?string $caseNumber = null): Investigation
    {
        return Investigation::create(array_filter([
            'title' => 'Harbour fraud', 'case_number' => $caseNumber,
            'partition_id' => $partition, 'created_by' => $this->user->record_id,
        ], fn (mixed $value): bool => $value !== null));
    }

    public function test_a_number_already_used_in_the_partition_is_drawn_again(): void
    {
        $this->investigation('icg-partition-a', self::TAKEN);

        Str::createRandomStringsUsingSequence(['aaaaaa', 'bbbbbb']);
        $this->assertSame('INV-2026-1130123456-BBBBBB', $this->investigation('icg-partition-a')->case_number);
    }

    public function test_a_soft_deleted_investigation_still_holds_its_number(): void
    {
        $this->investigation('icg-partition-a', self::TAKEN)->delete();
        $this->assertSame(0, Investigation::where('case_number', self::TAKEN)->count(), 'the model no longer sees it');
        $this->assertSame(1, Investigation::withDeleted()->where('case_number', self::TAKEN)->count(), 'the table still holds it');

        Str::createRandomStringsUsingSequence(['aaaaaa', 'bbbbbb']);
        $this->assertSame('INV-2026-1130123456-BBBBBB', $this->investigation('icg-partition-a')->case_number);
    }

    public function test_the_same_number_in_another_partition_is_not_a_clash(): void
    {
        $this->investigation('icg-partition-b', self::TAKEN);

        Str::createRandomStringsUsingSequence(['aaaaaa', 'bbbbbb']);
        $this->assertSame(self::TAKEN, $this->investigation('icg-partition-a')->case_number);
    }

    public function test_a_generated_number_has_the_documented_shape(): void
    {
        $numbers = [];
        foreach (range(1, 20) as $_) {
            $number = (string) $this->investigation('icg-partition-a')->case_number;
            $this->assertMatchesRegularExpression('/^INV-2026-1130123456-[A-Z0-9]{6}$/', $number);
            $numbers[] = $number;
        }
        $this->assertCount(20, array_unique($numbers), 'twenty creates in one second, twenty numbers');
    }
}
