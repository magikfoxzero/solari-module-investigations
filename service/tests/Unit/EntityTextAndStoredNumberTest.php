<?php

namespace Tests\Unit;

use Carbon\Carbon;
use NewSolari\Core\Support\MalformedDataException;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Support\EntityText;
use NewSolari\Investigations\Support\StoredNumber;
use Tests\TestCase;

/**
 * The two readers the canvas and the timeline use on stored data (MUT8-INV, wave 8, 2026-12-12):
 * EntityText::of() gives a record's attribute as text (text as it is, a number as its digits, a date
 * as 'Y-m-d H:i:s', a list as JSON) and null for anything else; StoredNumber::orNull() gives a stored
 * number, or numeric text, as a float, null for null or a missing key, and refuses anything else
 * naming where it was (path.key).
 */
class EntityTextAndStoredNumberTest extends TestCase
{
    public function test_entity_text_gives_text_numbers_dates_and_lists_as_text_and_nothing_else(): void
    {
        $record = new Investigation;
        $record->setRawAttributes([
            'a_text' => 'Text', 'an_int' => 5, 'a_float' => 1.5, 'a_bool' => true,
            'a_list' => ['a' => 1, 'b' => [2, 3]], 'a_bad_list' => ['bad' => "\xB1\x31"],
            'a_date' => Carbon::parse('2026-03-04 05:06:07', 'UTC'), 'a_null' => null,
        ]);

        $this->assertSame('Text', EntityText::of($record, 'a_text'));
        $this->assertSame('5', EntityText::of($record, 'an_int'));
        $this->assertSame('1.5', EntityText::of($record, 'a_float'));
        $this->assertNull(EntityText::of($record, 'a_bool'));
        $this->assertSame('{"a":1,"b":[2,3]}', EntityText::of($record, 'a_list'));
        // a list JSON cannot encode (not UTF-8) is no text
        $this->assertNull(EntityText::of($record, 'a_bad_list'));
        $this->assertSame('2026-03-04 05:06:07', EntityText::of($record, 'a_date'));
        $this->assertNull(EntityText::of($record, 'a_null'));
        $this->assertNull(EntityText::of($record, 'missing'));
    }

    public function test_stored_number_reads_numbers_and_numeric_text_as_floats(): void
    {
        $this->assertNull(StoredNumber::orNull(['x' => null], 'x'));
        $this->assertNull(StoredNumber::orNull([], 'x'));
        $this->assertSame(10.0, StoredNumber::orNull(['x' => 10], 'x'));
        $this->assertSame(2.5, StoredNumber::orNull(['x' => 2.5], 'x'));
        $this->assertSame(20.5, StoredNumber::orNull(['x' => '20.5'], 'x'));
    }

    public function test_stored_number_refuses_anything_else_naming_the_path_and_key(): void
    {
        $cases = [
            ['abc', 'x', '', 'x'],
            [true, 'y', 'nodes.3', 'nodes.3.y'],
            [[1], 3, '', '3'],
            ['12px', 'width', 'nodes.0', 'nodes.0.width'],
        ];
        foreach ($cases as [$value, $key, $path, $named]) {
            try {
                StoredNumber::orNull([$key => $value], $key, $path);
                $this->fail('no refusal for '.var_export($value, true));
            } catch (MalformedDataException $e) {
                $this->assertSame($named, $e->path, var_export($value, true));
            }
        }
    }
}
