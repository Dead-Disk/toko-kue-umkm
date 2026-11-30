<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Kolom waktu lama diisi oleh now() saat APP_TIMEZONE masih UTC, sementara
     * sesi MySQL memakai WIB. Akibatnya setiap waktu tersimpan mundur 7 jam.
     */
    private const TIMESTAMP_COLUMNS = [
        'activity_logs' => ['created_at', 'updated_at'],
        'banners' => ['created_at', 'updated_at'],
        'cake_options' => ['created_at', 'updated_at'],
        'categories' => ['created_at', 'updated_at', 'deleted_at'],
        'chat_messages' => ['created_at', 'updated_at'],
        'chat_threads' => ['last_message_at', 'closed_at', 'created_at', 'updated_at'],
        'customer_chat_grants' => ['verified_at', 'expires_at', 'created_at', 'updated_at'],
        'failed_jobs' => ['failed_at'],
        'orders' => ['expires_at', 'acc_at', 'cancelled_at', 'expired_at', 'created_at', 'updated_at', 'deleted_at'],
        'order_items' => ['created_at', 'updated_at'],
        'password_reset_tokens' => ['created_at'],
        'payments' => ['paid_at', 'created_at', 'updated_at', 'deleted_at'],
        'products' => ['created_at', 'updated_at', 'deleted_at'],
        'store_settings' => ['created_at', 'updated_at'],
        'users' => ['email_verified_at', 'created_at', 'updated_at'],
    ];

    public function up(): void
    {
        $this->shiftTimestamps('DATE_ADD', 7);
    }

    public function down(): void
    {
        $this->shiftTimestamps('DATE_SUB', 7);
    }

    /**
     * Gelar pergeseran waktu hanya untuk koneksi MySQL/MariaDB yang memakai
     * kolom TIMESTAMP. Koneksi SQLite pada test tidak perlu dinormalisasi.
     */
    private function shiftTimestamps(string $function, int $hours): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::transaction(function () use ($function, $hours): void {
            foreach (self::TIMESTAMP_COLUMNS as $table => $columns) {
                if (! Schema::hasTable($table)) {
                    continue;
                }

                foreach ($columns as $column) {
                    if (! Schema::hasColumn($table, $column)) {
                        continue;
                    }

                    DB::table($table)
                        ->whereNotNull($column)
                        ->update([
                            $column => DB::raw("{$function}({$column}, INTERVAL {$hours} HOUR)"),
                        ]);
                }
            }
        });
    }
};
