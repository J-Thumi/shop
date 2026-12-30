<?php

namespace Database\Seeders;

use App\Models\SupportAgent;
use App\Models\User;
use Illuminate\Database\Seeder;

class SupportAgentSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::where('email', 'thumijosphat47@gmail.com')->first()
            ?? User::where('role', 'admin')->first();
        if (! $admin) {
            return;
        }
        SupportAgent::updateOrCreate(
            ['user_id' => $admin->id],
            ['display_name' => 'Josphat', 'title' => 'Support', 'is_available' => true]
        );
    }
}
