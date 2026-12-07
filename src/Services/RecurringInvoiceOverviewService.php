<?php

namespace Platform\Drip\Services;

use Illuminate\Support\Facades\Log;
use Platform\Core\Models\Team;
use Platform\Core\Models\User;
use Platform\Integrations\Exceptions\EasybillApiException;
use Platform\Integrations\Services\EasybillApiService;
use Platform\Integrations\Services\IntegrationConnectionResolver;

/**
 * Übersicht wiederkehrender easybill-Rechnungen (Dokumenttyp RECURRING).
 *
 * Live aus easybill gelesen, kein Mirror: easybill bleibt die Quelle. Die Person
 * hinter einer Position steht (Start-Konvention, Festlegung PROWL/c.wolf) in der
 * 2. Zeile der Positionsbeschreibung; fehlt sie, wird „nicht zugeordnet"
 * ausgewiesen statt zu raten.
 */
class RecurringInvoiceOverviewService
{
    private const MAX_PAGES = 20;

    public function __construct(
        protected IntegrationConnectionResolver $connectionResolver,
        protected EasybillApiService $api,
    ) {}

    /**
     * @return array{rows:array<int,array<string,mixed>>, months:array<string,array<string,mixed>>, error:?string}
     */
    public function forTeam(Team $team): array
    {
        $connection = $this->connectionResolver->resolveForTeam('easybill', $team);
        $proxyUser = $connection ? User::find($connection->owner_user_id) : null;
        if (!$connection || !$proxyUser) {
            return ['rows' => [], 'months' => [], 'error' => 'Keine easybill-Verbindung für dieses Team.'];
        }

        $api = $this->api->forConnection($connection->id);
        $docs = [];
        $page = 1;

        try {
            do {
                $resp = $api->listDocuments($proxyUser, ['type' => 'RECURRING', 'limit' => 100, 'page' => $page]);
                foreach ($resp['items'] ?? [] as $doc) {
                    $docs[] = $doc;
                }
                $pages = (int) ($resp['pages'] ?? 1);
                $page++;
            } while ($page <= $pages && $page <= self::MAX_PAGES);
        } catch (EasybillApiException $e) {
            Log::error('RecurringInvoiceOverviewService: easybill-Abruf fehlgeschlagen', [
                'team_id' => $team->id,
                'status' => $e->getHttpStatusCode(),
                'error' => $e->getMessage(),
            ]);

            return ['rows' => [], 'months' => [], 'error' => 'easybill-Abruf fehlgeschlagen: ' . $e->getMessage()];
        }

        $rows = $this->buildRows($docs);

        return ['rows' => $rows, 'months' => $this->groupByMonth($rows), 'error' => null];
    }

    /**
     * @param  array<int,array<string,mixed>>  $docs  easybill-Dokumente (RECURRING)
     * @return array<int,array<string,mixed>>
     */
    public function buildRows(array $docs): array
    {
        $rows = [];
        foreach ($docs as $doc) {
            $opts = $doc['recurring_options'] ?? null;
            if (!is_array($opts) || empty($opts['next_date'])) {
                continue;
            }

            $items = [];
            foreach ($doc['items'] ?? [] as $item) {
                if (($item['type'] ?? 'POSITION') !== 'POSITION') {
                    continue;
                }
                $qty = (float) ($item['quantity'] ?? 1);
                $unit = (float) ($item['single_price_net'] ?? 0) / 100;
                $items[] = [
                    'description' => (string) ($item['description'] ?? ''),
                    'person' => $this->personFromDescription((string) ($item['description'] ?? '')),
                    'quantity' => $qty,
                    'unit_price' => $unit,
                    'total' => $qty * $unit,
                ];
            }

            $rows[] = [
                'id' => $doc['id'] ?? null,
                'customer' => $this->customerName($doc),
                'amount' => isset($doc['amount']) ? (float) $doc['amount'] / 100 : array_sum(array_column($items, 'total')),
                'frequency' => (string) ($opts['frequency'] ?? ''),
                'interval' => (int) ($opts['interval'] ?? 1),
                'status' => (string) ($opts['status'] ?? ''),
                'next_date' => (string) $opts['next_date'],
                'items' => $items,
            ];
        }

        usort($rows, fn ($a, $b) => [$a['next_date'], $a['customer']] <=> [$b['next_date'], $b['customer']]);

        return $rows;
    }

    /**
     * Person = 2. Zeile der Positionsbeschreibung. Leer oder ohne Zeile 2 → null.
     */
    public function personFromDescription(string $description): ?string
    {
        $lines = preg_split('/\R/u', trim($description)) ?: [];
        $second = trim($lines[1] ?? '');

        return $second !== '' ? $second : null;
    }

    /**
     * @param  array<int,array<string,mixed>>  $rows
     * @return array<string,array{label:string,total:float,rows:array<int,array<string,mixed>>}>
     */
    public function groupByMonth(array $rows): array
    {
        $months = [];
        foreach ($rows as $row) {
            $key = substr($row['next_date'], 0, 7);
            $months[$key] ??= ['label' => $key, 'total' => 0.0, 'rows' => []];
            $months[$key]['rows'][] = $row;
            $months[$key]['total'] += $row['amount'];
        }
        ksort($months);

        return $months;
    }

    private function customerName(array $doc): string
    {
        $snap = $doc['customer_snapshot'] ?? [];
        $name = trim((string) ($snap['company_name'] ?? ''));
        if ($name === '') {
            $name = trim(($snap['first_name'] ?? '') . ' ' . ($snap['last_name'] ?? ''));
        }

        return $name !== '' ? $name : 'Kunde #' . ($doc['customer_id'] ?? '?');
    }
}
