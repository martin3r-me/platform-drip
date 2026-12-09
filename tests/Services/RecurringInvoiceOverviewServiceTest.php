<?php

namespace Platform\Drip\Tests\Services;

use Platform\Drip\Services\RecurringInvoiceOverviewService;
use Tests\TestCase;

class RecurringInvoiceOverviewServiceTest extends TestCase
{
    private function service(): RecurringInvoiceOverviewService
    {
        return (new \ReflectionClass(RecurringInvoiceOverviewService::class))->newInstanceWithoutConstructor();
    }

    public function test_person_aus_zweiter_zeile(): void
    {
        $this->assertSame('Carolin Jemm', $this->service()->personFromDescription("Claude Team — User-Lizenz\nCarolin Jemm"));
    }

    public function test_ohne_zeile_zwei_keine_person(): void
    {
        $this->assertNull($this->service()->personFromDescription('Claude Team — User-Lizenz'));
        $this->assertNull($this->service()->personFromDescription("Titel\n  \n"));
    }

    public function test_zeilen_und_monatsgruppierung(): void
    {
        $docs = [
            ['id' => 1, 'customer_id' => 9, 'customer_snapshot' => ['company_name' => 'ACME'], 'amount' => 11900,
             'recurring_options' => ['next_date' => '2026-12-15', 'frequency' => 'MONTHLY', 'interval' => 1, 'status' => 'RUNNING'],
             'items' => [['description' => "Lizenz\nMax Muster", 'quantity' => 2, 'single_price_net' => 5000]]],
            ['id' => 2, 'customer_id' => 10, 'customer_snapshot' => ['first_name' => 'Eva', 'last_name' => 'X'],
             'recurring_options' => ['next_date' => '2027-01-01', 'frequency' => 'YEARLY', 'interval' => 1, 'status' => 'RUNNING'],
             'items' => [['description' => 'Hosting', 'quantity' => 1, 'single_price_net' => 10000]]],
            ['id' => 3, 'recurring_options' => null, 'items' => []],
        ];

        $svc = $this->service();
        $rows = $svc->buildRows($docs);

        $this->assertCount(2, $rows);
        $this->assertSame('ACME', $rows[0]['customer']);
        $this->assertEqualsWithDelta(119.0, $rows[0]['amount'], 0.001);
        $this->assertSame('Max Muster', $rows[0]['items'][0]['person']);
        $this->assertEqualsWithDelta(100.0, $rows[0]['items'][0]['total'], 0.001);
        $this->assertSame('Eva X', $rows[1]['customer']);
        $this->assertNull($rows[1]['items'][0]['person']);

        $months = $svc->groupByMonth($rows);
        $this->assertSame(['2026-12', '2027-01'], array_keys($months));
    }
}
