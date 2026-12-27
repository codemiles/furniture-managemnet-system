<?php

namespace App\Console\Commands;

use App\Services\ActivityLogger;
use App\Services\SequenceService;
use Illuminate\Console\Command;
use InvalidArgumentException;

class SetInvoiceStartCommand extends Command
{
    protected $signature = 'erp:set-invoice-start
                            {start : Next invoice number to issue (e.g. 5214 for INV-5214)}
                            {--dry-run : Show current counter, highest used number, and what would happen without changing anything}
                            {--confirm : Required to apply the increase to id_sequences}';

    protected $description = 'Safely increase the invoice sequence counter so the next new order starts at the given number (increase-only)';

    public function handle(SequenceService $sequences, ActivityLogger $activityLogger): int
    {
        $rawStart = trim((string) $this->argument('start'));
        if (! ctype_digit($rawStart) || (int) $rawStart < 1) {
            $this->error('Start number must be a positive integer (e.g. 5214).');

            return self::FAILURE;
        }

        $start = (int) $rawStart;
        $dryRun = (bool) $this->option('dry-run');
        $confirmed = (bool) $this->option('confirm');

        if (! $dryRun && ! $confirmed) {
            try {
                $preview = $sequences->setInvoiceStart($start, dryRun: true);
                $this->line("Current counter : {$preview['current_counter']}");
                $this->line("Highest used    : {$preview['highest_used']}");
                $this->line("Would set to    : {$preview['new_counter']} (next invoice: {$preview['next_invoice']})");
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->warn('No changes made. Pass --confirm to apply, or --dry-run to preview.');

            return self::FAILURE;
        }

        try {
            $result = $sequences->setInvoiceStart($start, dryRun: $dryRun);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line("Current counter : {$result['current_counter']}");
        $this->line("Highest used    : {$result['highest_used']}");

        if ($dryRun) {
            $this->info("[DRY RUN] Would set invoice_no counter to {$result['new_counter']}. Next invoice would be: {$result['next_invoice']}");

            return self::SUCCESS;
        }

        $activityLogger->log(
            'INVOICE_SEQUENCE_UPDATED',
            "Invoice sequence counter increased from {$result['current_counter']} to {$result['new_counter']} (next invoice: {$result['next_invoice']}).",
            null,
            'id_sequence',
            null
        );

        $this->info("Invoice sequence updated! Next invoice number that will be issued: {$result['next_invoice']}");

        return self::SUCCESS;
    }
}
