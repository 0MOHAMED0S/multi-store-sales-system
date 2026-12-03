<?php

namespace App\Console\Commands;

use App\Enums\TreasuryStatus;
use App\Models\Store;
use Illuminate\Console\Command;

class SetTreasuryStatusCommand extends Command
{
    protected $signature = 'pos:treasury {storeCode : Store code (e.g. a or b)} {status : active or frozen}';

    protected $description = 'Set a store treasury status to active or frozen';

    public function handle(): int
    {
        $storeCode = strtolower((string) $this->argument('storeCode'));
        $statusInput = strtolower((string) $this->argument('status'));

        $status = TreasuryStatus::tryFrom($statusInput);
        if ($status === null) {
            $this->error('Status must be "active" or "frozen".');

            return self::FAILURE;
        }

        $store = Store::query()->where('code', $storeCode)->with('treasury')->first();
        if ($store === null || $store->treasury === null) {
            $this->error("Store or treasury not found for code '{$storeCode}'.");

            return self::FAILURE;
        }

        $store->treasury->update(['status' => $status]);
        $this->info("Treasury for store '{$store->code}' set to '{$status->value}'.");

        return self::SUCCESS;
    }
}
