<?php

namespace Platform\Drip\Organization;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Platform\Core\Models\User;
use Platform\Drip\Models\BankTransaction;
use Platform\Drip\Models\DripInvoice;
use Platform\Organization\Contracts\ProvidesShareFinance;
use Platform\Organization\Models\OrganizationEntityExternalId;
use Symfony\Component\HttpFoundation\Response;

/**
 * Geld im Kunden-Tor: Ausgangsrechnungen (easybill-Mirror) des Kunden, ihr
 * Bezahlstand aus dem Zahlungsabgleich und die Zahlungseingänge — inkl. Beleg-PDF.
 *
 * Welche Rechnungen dazugehören: die easybill-Kunden-ID als Fremd-ID „easybill"
 * an einem Knoten im Ausschnitt. Zahlungen: den Rechnungen zugeordnete Eingänge
 * und Eingänge, die direkt mit einem Knoten verknüpft sind.
 */
class DripShareFinance implements ProvidesShareFinance
{
    public const SYSTEM = 'easybill';

    private const KIND_LABELS = ['INVOICE' => 'Rechnung', 'CREDIT' => 'Gutschrift', 'STORNO' => 'Storno'];

    public function shareFinance(int $teamId, array $entityIds, array $linked): ?array
    {
        $invoices = $this->invoices($teamId, $entityIds);
        $linkedTx = $this->linkedTransactions($teamId, $linked);
        if ($invoices->isEmpty() && $linkedTx->isEmpty()) {
            return null;
        }

        $invoices->load('transactions');
        $payments = [];
        $rows = [];
        $sum = ['invoiced' => 0, 'paid' => 0, 'open' => 0, 'overdue' => 0];

        foreach ($invoices as $inv) {
            $sign = $inv->type === 'INVOICE' ? 1 : -1;
            $gross = abs((int) $inv->amount_gross_cents);
            $tx = $inv->transactions->filter(fn ($t) => $t->direction === 'credit');
            $paid = min($gross, (int) $tx->sum(fn ($t) => (int) $t->pivot->amount_applied_cents));
            // easybill kennt Zahlungen, die die Bank (noch) nicht zeigt
            if ($paid === 0 && ($inv->external_paid_at || (int) $inv->paid_amount_cents > 0)) {
                $paid = min($gross, (int) $inv->paid_amount_cents ?: $gross);
            }
            $open = $sign > 0 ? max(0, $gross - $paid) : 0;
            $overdue = $open > 0 && $inv->due_date && $inv->due_date->lt(now()->startOfDay());
            $paidAt = $tx->max(fn ($t) => $t->booked_at ?? $t->booking_date) ?? $inv->external_paid_at;

            [$status, $label] = match (true) {
                $sign < 0 => ['credit', self::KIND_LABELS[$inv->type] ?? 'Gutschrift'],
                $open === 0 => ['paid', 'Bezahlt'],
                $overdue => ['overdue', 'Überfällig'],
                $paid > 0 => ['partial', 'Teilweise bezahlt'],
                default => ['open', 'Offen'],
            };

            $rows[] = [
                'ref' => 'drip-' . $inv->id,
                'number' => $inv->number,
                'kind' => self::KIND_LABELS[$inv->type] ?? $inv->type,
                'date' => $inv->document_date,
                'due' => $inv->due_date,
                'gross' => $sign * $gross,
                'net' => $inv->amount_net_cents !== null ? $sign * abs((int) $inv->amount_net_cents) : null,
                'paid' => $paid,
                'open' => $open,
                'status' => $status,
                'status_label' => $label,
                'paid_at' => $paidAt ? Carbon::parse($paidAt) : null,
                'has_document' => $inv->provider === 'easybill' && $inv->external_id,
            ];

            $sum['invoiced'] += $sign * $gross;
            $sum['paid'] += $sign > 0 ? $paid : 0;
            $sum['open'] += $open;
            $sum['overdue'] += $overdue ? $open : 0;

            foreach ($tx as $t) {
                $payments[$t->id] ??= ['at' => $this->bookedAt($t), 'amount' => (int) round(abs((float) $t->amount) * 100), 'label' => $this->txLabel($t), 'invoices' => []];
                $payments[$t->id]['invoices'][] = $inv->number;
            }
        }

        foreach ($linkedTx as $t) {
            $payments[$t->id] ??= ['at' => $this->bookedAt($t), 'amount' => (int) round(abs((float) $t->amount) * 100), 'label' => $this->txLabel($t), 'invoices' => []];
        }
        foreach ($payments as &$p) {
            $p['invoices'] = array_values(array_unique(array_filter($p['invoices'])));
            if ($p['invoices']) {
                $p['label'] = 'zu ' . implode(', ', $p['invoices']);
            }
        }
        unset($p);

        // Eingänge ohne Rechnung (nur verknüpft) zählen als bezahlt mit
        $unmatched = collect($payments)->filter(fn ($p) => ! $p['invoices'])->sum('amount');
        if ($invoices->isEmpty()) {
            $sum['paid'] = $unmatched;
        }

        usort($rows, fn ($a, $b) => (optional($b['date'])->timestamp ?? 0) <=> (optional($a['date'])->timestamp ?? 0));
        $payments = collect($payments)->sortByDesc(fn ($p) => optional($p['at'])->timestamp ?? 0)->values()->all();

        return [
            'currency' => $invoices->first()->currency ?? $linkedTx->first()->currency ?? 'EUR',
            'summary' => $sum,
            'invoices' => $rows,
            'payments' => $payments,
            'hint' => null,
        ];
    }

    public function shareDocument(int $teamId, array $entityIds, array $linked, string $ref): ?Response
    {
        if (! preg_match('/^drip-(\d+)$/', $ref, $m)) {
            return null;
        }
        $invoice = $this->invoices($teamId, $entityIds)->firstWhere('id', (int) $m[1]);
        if (! $invoice || $invoice->provider !== 'easybill' || ! $invoice->external_id) {
            return null;
        }

        $file = Cache::remember('drip-share-pdf:' . $invoice->id . ':' . optional($invoice->updated_at)->timestamp, now()->addDay(), function () use ($invoice) {
            $resolver = app(\Platform\Integrations\Services\IntegrationConnectionResolver::class);
            $connection = $resolver->resolveForTeam('easybill', \Platform\Core\Models\Team::find($invoice->team_id));
            $user = $connection ? User::find($connection->owner_user_id) : null;
            if (! $user) {
                return null;
            }

            return app(\Platform\Integrations\Services\EasybillApiService::class)
                ->forConnection($connection->id)
                ->getDocumentPdf($user, (int) $invoice->external_id);
        });
        if (! $file || empty($file['data_base64'])) {
            return null;
        }

        $name = 'Rechnung-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) ($invoice->number ?: $invoice->id)) . '.pdf';

        return response(base64_decode($file['data_base64']), 200, [
            'Content-Type' => $file['mime'] ?: 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $name . '"',
            'Cache-Control' => 'private, max-age=3600',
            'X-Robots-Tag' => 'noindex',
        ]);
    }

    /** Ausgangsbelege der Kunden im Ausschnitt (easybill-Kunden-ID als Fremd-ID). */
    protected function invoices(int $teamId, array $entityIds)
    {
        $customerIds = OrganizationEntityExternalId::whereIn('entity_id', $entityIds)
            ->where('system', self::SYSTEM)
            ->pluck('value')->map(fn ($v) => trim((string) $v))->filter()->unique()->values();
        if ($customerIds->isEmpty()) {
            return collect();
        }

        return DripInvoice::where('team_id', $teamId)
            ->where('direction', 'outgoing')
            ->whereIn('type', array_keys(self::KIND_LABELS))
            ->where('is_draft', false)
            ->whereIn('customer_external_id', $customerIds->all())
            ->orderByDesc('document_date')
            ->get();
    }

    /** Eingänge, die direkt mit einem Knoten im Ausschnitt verknüpft sind. */
    protected function linkedTransactions(int $teamId, array $linked)
    {
        $ids = $linked['drip_bank_transaction'] ?? [];
        if (! $ids) {
            return collect();
        }

        return BankTransaction::where('team_id', $teamId)
            ->whereIn('id', $ids)
            ->where('direction', 'credit')
            ->where('is_disregarded', false)
            ->get();
    }

    protected function bookedAt(BankTransaction $t): ?Carbon
    {
        $at = $t->booked_at ?? $t->booking_date ?? $t->value_date;

        return $at ? Carbon::parse($at) : null;
    }

    protected function txLabel(BankTransaction $t): string
    {
        return trim((string) ($t->remittance_information_unstructured ?: $t->remittance_information ?: $t->reference ?: 'Zahlungseingang'));
    }
}
