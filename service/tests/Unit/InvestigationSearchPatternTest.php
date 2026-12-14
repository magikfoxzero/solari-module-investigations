<?php

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Investigations\InvestigationsPlugin;
use NewSolari\Investigations\Models\Investigation;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The list search reaches LIKE as a literal pattern: the escape character first, then % and _, each
 * escaped with a backslash (MySQL, the stack's database, takes \ as LIKE's escape), between the two
 * wildcards that find the term anywhere - in each of the five searched fields alike
 * (InvestigationsPlugin::applySearchFilter(); MUT8-INV, 2026-12-11: mutation testing found the
 * backslash's escape and the priority field's trailing wildcard unchecked, and SQLite, the test
 * database, has no LIKE escape character to show either through a search).
 */
class InvestigationSearchPatternTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function test_the_search_term_reaches_like_escaped_and_between_wildcards_in_every_field(): void
    {
        $query = Investigation::query();
        (new \ReflectionMethod(InvestigationsPlugin::class, 'applySearchFilter'))
            ->invoke(new InvestigationsPlugin, $query, 'C:\\50%_x');

        // the bindings of the search alone (getQuery(): no global scope applied)
        $this->assertSame(array_fill(0, 5, '%C:\\\\50\\%\\_x%'), $query->getQuery()->getBindings());
    }
}
