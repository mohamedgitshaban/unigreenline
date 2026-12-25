<?php

namespace Modules\Sales\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Models\Tenant;

/**
 * Compares the ledger's Receivables account (1200) with the invoices behind it and says where they part. It only
 * reads — nothing is corrected, because which side is wrong is for a person to say once the source is known.
 *
 * Every posting on 1200 names the document it came from (`ref`): an invoice, a collection or a return. They are grouped
 * under the invoice they belong to, and each invoice's share of the ledger is set against what the invoice itself says
 * is still owed (a void invoice owes nothing). What is left is told apart as:
 *
 *  - invoices whose ledger share and balance differ, with the difference;
 *  - postings on 1200 that no invoice, collection or return explains (a manual entry, a deleted document).
 *
 * The two add up to the gap between the ledger and the invoices. Under each list the postings themselves are shown (date,
 * kind of document, description, debit and credit), so the source of a gap can be read off the entries.
 */
class ReconcileReceivables extends Command
{
    private const ROUNDING = 0.005;

    private const POSTING_COLUMNS = ['Date', 'Ref', 'Kind', 'Description', 'Debit', 'Credit'];

    protected $signature = 'receivables:reconcile
        {--tenant= : Slug of the company (default: every company)}';

    protected $description = 'Compare account 1200 with the invoice balances and list where they differ (read-only)';

    public function handle(): int
    {
        $tenants = Tenant::query()->when($this->option('tenant'), fn ($query, $slug) => $query->where('slug', $slug))->get();

        foreach ($tenants as $tenant) {
            $this->reconcile($tenant);
        }

        return self::SUCCESS;
    }

    private function reconcile(Tenant $tenant): void
    {
        $this->newLine();
        $this->info("Company {$tenant->slug}");

        $ledgerByRef = DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.tenant_id', $tenant->id)
            ->where('e.posted', true)
            ->where('l.account_code', '1200')
            ->groupBy('e.ref')
            ->selectRaw('e.ref, sum(l.debit - l.credit) as net, count(*) as postings')
            ->get()
            ->keyBy('ref');

        $postings = DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.tenant_id', $tenant->id)
            ->where('e.posted', true)
            ->where('l.account_code', '1200')
            ->orderBy('e.entry_date')
            ->orderBy('e.created_at')
            ->get(['e.ref', 'e.ref_type', 'e.entry_date', 'e.description', 'l.debit', 'l.credit'])
            ->groupBy('ref');

        $invoices = DB::table('invoices')->where('tenant_id', $tenant->id)->get(['id', 'number', 'customer_id', 'status', 'balance', 'payment_method_id'])->keyBy('id');
        $invoiceOf = $this->documentsToInvoices($tenant->id, $invoices);

        $ledgerOfInvoice = [];
        $refsOfInvoice = [];
        $unexplained = [];

        foreach ($ledgerByRef as $ref => $row) {
            $invoiceId = $invoiceOf[$ref] ?? null;

            if ($invoiceId === null) {
                $unexplained[] = $row;

                continue;
            }

            $ledgerOfInvoice[$invoiceId] = ($ledgerOfInvoice[$invoiceId] ?? 0.0) + (float) $row->net;
            $refsOfInvoice[$invoiceId][] = $ref;
        }

        $differing = [];
        $owed = 0.0;
        $awaiting = 0.0;

        foreach ($invoices as $invoice) {
            $expected = $invoice->status === 'void' ? 0.0 : round((float) $invoice->balance, 2);
            $inLedger = round($ledgerOfInvoice[$invoice->id] ?? 0.0, 2);

            if (in_array($invoice->status, ['outstanding', 'partial', 'overdue'], true)) {
                $invoice->payment_method_id === null ? $owed += $expected : $awaiting += $expected;
            }

            if (abs($expected - $inLedger) > self::ROUNDING) {
                $differing[] = ['difference' => $inLedger - $expected, 'invoice' => $invoice, 'row' => [$invoice->number, $invoice->status, number_format($expected, 2, '.', ''), number_format($inLedger, 2, '.', ''), number_format($inLedger - $expected, 2, '.', '')]];
            }
        }

        // The biggest gaps first.
        usort($differing, fn (array $a, array $b) => abs($b['difference']) <=> abs($a['difference']));

        $ledger = round((float) $ledgerByRef->sum('net'), 2);
        $this->table(['', 'Amount'], [
            ['Ledger, account 1200', number_format($ledger, 2, '.', '')],
            ['Invoices owed on credit', number_format($owed, 2, '.', '')],
            ['Invoices awaiting collection (cash)', number_format($awaiting, 2, '.', '')],
            ['Ledger minus invoices', number_format($ledger - $owed - $awaiting, 2, '.', '')],
        ]);

        if ($differing !== []) {
            $this->warn('Invoices whose ledger share differs from what they say is owed:');
            $this->table(['Invoice', 'Status', 'Owed', 'In ledger', 'Difference'], array_column($differing, 'row'));

            foreach ($differing as $gap) {
                $this->line("Postings on 1200 for {$gap['invoice']->number}:");
                $this->table(self::POSTING_COLUMNS, $this->postingRows(collect($refsOfInvoice[$gap['invoice']->id] ?? [])->flatMap(fn ($ref) => $postings[$ref] ?? [])->sortBy('entry_date')->values()));
            }
        }

        if ($unexplained !== []) {
            $this->warn('Postings on 1200 that no invoice, collection or return explains:');
            $this->table(self::POSTING_COLUMNS, $this->postingRows(collect($unexplained)->flatMap(fn ($row) => $postings[$row->ref] ?? [])->values()));
        }

        $this->line($differing === [] && $unexplained === []
            ? 'Every posting on 1200 is explained by its invoice.'
            : 'Nothing was changed.');
    }

    /**
     * @param  \Illuminate\Support\Collection<int, object>  $postings  Lines of 1200 with their entry's date, ref, kind and description.
     * @return list<array<int, string>>
     */
    private function postingRows(Collection $postings): array
    {
        return $postings->map(fn ($posting) => [
            $posting->entry_date,
            $posting->ref ?? '(none)',
            $posting->ref_type ?? '',
            Str::limit((string) $posting->description, 60),
            number_format((float) $posting->debit, 2, '.', ''),
            number_format((float) $posting->credit, 2, '.', ''),
        ])->all();
    }

    /**
     * Maps every document that can post to 1200 (the invoice, each of its collections and returns) to its invoice.
     *
     * @param  Collection<string, object>  $invoices
     * @return array<string, string>
     */
    private function documentsToInvoices(string $tenantId, Collection $invoices): array
    {
        $map = $invoices->keys()->mapWithKeys(fn ($id) => [$id => $id])->all();

        foreach (['collections', 'returns'] as $table) {
            foreach (DB::table($table)->where('tenant_id', $tenantId)->whereNotNull('invoice_id')->get(['id', 'invoice_id']) as $document) {
                $map[$document->id] = $document->invoice_id;
            }
        }

        return $map;
    }
}
