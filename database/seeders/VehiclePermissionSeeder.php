<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;

class VehiclePermissionSeeder extends Seeder
{
    public function run(): void
    {
        Permission::findOrCreate('add vehicle', 'web');
        Permission::findOrCreate('update vehicle', 'web');
    }
}
