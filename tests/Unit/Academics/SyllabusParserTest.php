<?php

namespace Tests\Unit\Academics;

use App\Modules\Academics\Support\SyllabusParser;
use PHPUnit\Framework\TestCase;

/**
 * Pages of the college's MCA II-semester syllabus (scheme page, DBMS, Java lab), as text and positioned items.
 */
class SyllabusParserTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function parsed(): array
    {
        return SyllabusParser::parse(json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/syllabus-mca-sem2-pages.json'), true));
    }

    public function test_a_theory_course_is_read_with_scheme_modules_outcomes_and_co_po(): void
    {
        $result = $this->parsed();
        $dbms = $result['courses'][0];

        $this->assertSame([2, 'Master of Computer Applications'], [$result['semester'], $result['department']]);
        $this->assertSame(['MMC201', 'PCC', 'theory', 'Database Management Systems (DBMS)'], [$dbms['code'], $dbms['source_type'], $dbms['type'], $dbms['title']]);
        $this->assertSame([['l' => 3, 'p' => 0, 'sda' => 0], 50.0, 50.0, 100.0, 3.0, 3.0], [$dbms['ltp'], $dbms['cie'], $dbms['see'], $dbms['total'], $dbms['credits'], $dbms['exam_hours']]);
        $this->assertSame([1, 2, 3, 4, 5], array_column($dbms['units'], 'number'));
        $this->assertSame('Introduction', $dbms['units'][0]['title']);
        $this->assertContains('Three schema architecture and Data independence', $dbms['units'][0]['topics']);
        $this->assertStringContainsString('Elmasri and Navathe', $dbms['textbooks'][0]);
        $this->assertStringContainsString('0136086208', $dbms['textbooks'][0], 'a wrapped ISBN stays with its book');

        $this->assertSame(['CO1', 'CO2', 'CO3', 'CO4', 'CO5'], array_column($dbms['outcomes'], 'code'));
        $this->assertSame(['understand', 'apply'], [$dbms['outcomes'][0]['bloom_level'], $dbms['outcomes'][1]['bloom_level']]);
        $this->assertSame(['PO1', 'PO2', 'PO3', 'PO4', 'PO5', 'PO6', 'PO7', 'PO8'], $dbms['po_codes']);
        $this->assertSame(['CO1' => ['PO1' => 3], 'CO2' => ['PO2' => 3, 'PO3' => 3], 'CO3' => ['PO3' => 3, 'PO4' => 3], 'CO4' => ['PO2' => 3], 'CO5' => ['PO1' => 3]], $dbms['co_po']);
        $this->assertSame([], $dbms['issues']);
    }

    public function test_a_laboratory_course_is_read_with_its_experiments(): void
    {
        $lab = $this->parsed()['courses'][1];

        $this->assertSame(['MMCL207', 'PCCL', 'lab', ['l' => 0, 'p' => 2, 'sda' => 2], 2.0], [$lab['code'], $lab['source_type'], $lab['type'], $lab['ltp'], $lab['credits']]);
        $this->assertCount(8, $lab['experiments']);
        $this->assertSame('Write a JAVA Program to demonstrate Constructor Overloading and Method Overloading.', $lab['experiments'][0]);
        $this->assertStringStartsWith('Simple Program on Java', $lab['experiments'][3], 'a number on its own line starts the experiment');
        $this->assertSame([], $lab['issues']);
    }

    public function test_co_po_values_go_to_the_column_above_them(): void
    {
        [$codes, $table] = SyllabusParser::coPo([
            [115, 710, 'PO1'], [170, 710, 'PO2'], [225, 710, 'PSO1'],
            [59, 696, 'CO1'], [123, 696, '3'], [59, 681, 'CO2'], [178, 681, '2'], [232, 682, '1'],
        ]);

        $this->assertSame(['PO1', 'PO2', 'PSO1'], $codes);
        $this->assertSame(['CO1' => ['PO1' => 3], 'CO2' => ['PO2' => 2, 'PSO1' => 1]], $table);
    }
}
