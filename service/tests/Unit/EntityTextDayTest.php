<?php

namespace Tests\Unit;

use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Investigations\Support\EntityText;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * EntityText::day(): a date-only column (a `date` cast, as an event's start_date or a task's due_date) as its day,
 * 'Y-m-d', for what the AI gets (the owner's decision, 2026-12-12); of() gives the same date's midnight. Anything
 * that is not a date reads as of() reads it: text as it is, a number as its digits, nothing as null.
 */
class EntityTextDayTest extends TestCase
{
    private static function record(array $attributes): EntityTextDayRecord
    {
        $record = new EntityTextDayRecord;
        $record->setRawAttributes($attributes);

        return $record;
    }

    #[Test]
    public function test_a_date_column_reads_as_its_day(): void
    {
        $record = self::record(['due_date' => '2026-04-01']);

        $this->assertSame('2026-04-01', EntityText::day($record, 'due_date'));
        $this->assertSame('2026-04-01 00:00:00', EntityText::of($record, 'due_date'));
    }

    #[Test]
    public function test_anything_else_reads_as_of_reads_it(): void
    {
        $record = self::record(['note' => '2026-04-01 10:00:00', 'count' => 7]);

        $this->assertSame('2026-04-01 10:00:00', EntityText::day($record, 'note'));
        $this->assertSame('7', EntityText::day($record, 'count'));
        $this->assertNull(EntityText::day($record, 'missing'));
    }
}

/** A record with a date-only column. */
class EntityTextDayRecord extends BaseEntity
{
    protected $table = 'entity_text_day_records';

    protected $casts = ['due_date' => 'date'];
}
