<?php

namespace App\Console\Commands;

use App\Ksef\AvailabilityMonitor;
use App\Models\Company;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ksef:check-availability')]
#[Description('Ask the Ministry\'s availability service whether KSeF is up, and keep the answer for the pages')]
class CheckAvailabilityCommand extends Command
{
    public function handle(AvailabilityMonitor $monitor): int
    {
        // The answer belongs to an environment, not to a company: ask once for each one in use.
        $asked = [];
        foreach (Company::query()->orderBy('id')->get() as $company) {
            if (isset($asked[$company->environment->value])) {
                continue;
            }
            $availability = $monitor->refresh($company);
            $asked[$company->environment->value] = true;
            $this->info("KSeF ({$company->environment->value}): {$availability->state->value}");
        }

        return self::SUCCESS;
    }
}
