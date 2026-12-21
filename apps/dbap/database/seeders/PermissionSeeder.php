<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;

/**
 * 同步權限目錄到 DB(委派給 permissions:sync 指令,單一事實來源)。
 */
class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        Artisan::call('permissions:sync');
        $this->command?->info(trim(Artisan::output()));
    }
}
