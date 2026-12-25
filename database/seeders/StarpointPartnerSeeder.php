<?php

namespace Database\Seeders;

use App\Models\Partner;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Creates SUW's own partner, Starpoint: mode auto, link_code starpoint. The
 * link hub's purchases are routed to this row (Partner::forLinkSource).
 *
 *   php artisan db:seed --class=StarpointPartnerSeeder
 *
 * Idempotent: does nothing if a live partner already has link_code
 * starpoint. commission_pct starts at 0.00 and the wallet at 0.00 — the
 * admin sets the percentage in the Partners screen and recharges the wallet;
 * until both are done, Starpoint purchases record a 0.00 commission or are
 * refused with insufficient_balance.
 *
 * The portal password comes from STARPOINT_PARTNER_PASSWORD, or is generated
 * and printed once. It is never written to the repository.
 */
class StarpointPartnerSeeder extends Seeder
{
    public function run(): void
    {
        $existing = Partner::where('link_code', Partner::LINK_STARPOINT)->where('is_deleted', 0)->first();
        if ($existing) {
            $this->command?->info('Starpoint partner already exists: ' . $existing->partner_code);
            return;
        }

        $password = (string) env('STARPOINT_PARTNER_PASSWORD', '');
        $generated = $password === '';
        if ($generated) {
            $password = Str::password(16, symbols: false);
        }

        $partner = new Partner();
        $partner->company_name = 'Starpoint';
        $partner->mobile = null;
        $partner->commission_pct = '0.00';
        $partner->mode = Partner::MODE_AUTO;
        $partner->link_code = Partner::LINK_STARPOINT;
        $partner->username = 'starpoint';
        $partner->password = Hash::make($password);
        $partner->wallet_balance = '0.00';
        $partner->is_active = 1;
        $partner->is_deleted = 0;
        $partner->save();
        $partner->partner_code = Partner::codeFor($partner->id);
        $partner->save();

        $this->command?->info('Created Starpoint partner ' . $partner->partner_code . ' (username: starpoint).');
        if ($generated) {
            $this->command?->warn('Generated portal password (shown once, store it safely): ' . $password);
        }
    }
}
