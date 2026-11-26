<?php

namespace Tests\Unit\AI;

use App\Modules\AI\Support\AiBudget;
use App\Modules\AI\Support\AiUnavailable;
use PHPUnit\Framework\TestCase;

class AiBudgetTest extends TestCase
{
    protected function tearDown(): void
    {
        AiBudget::clear();
        parent::tearDown();
    }

    public function test_a_call_gets_its_cap_or_what_is_left_and_nothing_once_time_is_up(): void
    {
        $this->assertSame(40, AiBudget::seconds(40), 'no budget started: the provider timeout applies');

        AiBudget::start(10);
        $this->assertLessThanOrEqual(10, AiBudget::seconds(40), 'never more than the budget');
        $this->assertSame(5, AiBudget::seconds(5), 'never more than the provider cap');

        AiBudget::start(2);
        $this->expectException(AiUnavailable::class);
        AiBudget::seconds(20);
    }

    public function test_the_budget_stays_under_php_max_execution_time(): void
    {
        $limit = ini_get('max_execution_time');
        ini_set('max_execution_time', '30');

        try {
            AiBudget::start(80);
            $this->assertLessThanOrEqual(25, AiBudget::seconds(80));
        } finally {
            ini_set('max_execution_time', (string) $limit);
        }
    }
}
