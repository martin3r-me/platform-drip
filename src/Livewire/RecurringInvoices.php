<?php

namespace Platform\Drip\Livewire;

use Livewire\Component;
use Platform\Core\Models\Team;
use Platform\Drip\Services\RecurringInvoiceOverviewService;

/** Wiederkehrende easybill-Rechnungen: pro Monat Kunde, Betrag, Intervall, Positionen, Person. */
class RecurringInvoices extends Component
{
    /** RUNNING | PAUSE | STOP | WAITING | all */
    public string $status = 'RUNNING';

    public function render(RecurringInvoiceOverviewService $service)
    {
        $team = Team::find((int) auth()->user()?->current_team_id);
        $data = $team ? $service->forTeam($team) : ['rows' => [], 'months' => [], 'error' => 'Kein Team.'];

        if ($this->status !== 'all') {
            $rows = array_values(array_filter($data['rows'], fn ($r) => $r['status'] === $this->status));
            $data['months'] = $service->groupByMonth($rows);
        }

        return view('drip::livewire.recurring-invoices', $data)->layout('platform::layouts.app');
    }
}
