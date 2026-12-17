<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        try {
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::unprepared(<<<'SQL'
                    CREATE TRIGGER activity_logs_no_update
                    BEFORE UPDATE ON activity_logs
                    FOR EACH ROW
                    BEGIN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'activity_logs is append-only: UPDATE is forbidden.';
                    END
                SQL);

                DB::unprepared(<<<'SQL'
                    CREATE TRIGGER activity_logs_no_delete
                    BEFORE DELETE ON activity_logs
                    FOR EACH ROW
                    BEGIN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'activity_logs is append-only: DELETE is forbidden.';
                    END
                SQL);

                DB::unprepared(<<<'SQL'
                    CREATE TRIGGER order_status_history_no_update
                    BEFORE UPDATE ON order_status_history
                    FOR EACH ROW
                    BEGIN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'order_status_history is append-only: UPDATE is forbidden.';
                    END
                SQL);

                DB::unprepared(<<<'SQL'
                    CREATE TRIGGER order_status_history_no_delete
                    BEFORE DELETE ON order_status_history
                    FOR EACH ROW
                    BEGIN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'order_status_history is append-only: DELETE is forbidden.';
                    END
                SQL);
            } elseif ($driver === 'sqlite') {
                DB::unprepared(<<<'SQL'
                    CREATE TRIGGER activity_logs_no_update
                    BEFORE UPDATE ON activity_logs
                    BEGIN
                        SELECT RAISE(ABORT, 'activity_logs is append-only: UPDATE is forbidden.');
                    END;
                    CREATE TRIGGER activity_logs_no_delete
                    BEFORE DELETE ON activity_logs
                    BEGIN
                        SELECT RAISE(ABORT, 'activity_logs is append-only: DELETE is forbidden.');
                    END;
                    CREATE TRIGGER order_status_history_no_update
                    BEFORE UPDATE ON order_status_history
                    BEGIN
                        SELECT RAISE(ABORT, 'order_status_history is append-only: UPDATE is forbidden.');
                    END;
                    CREATE TRIGGER order_status_history_no_delete
                    BEFORE DELETE ON order_status_history
                    BEGIN
                        SELECT RAISE(ABORT, 'order_status_history is append-only: DELETE is forbidden.');
                    END;
                SQL);
            }
        } catch (Throwable $e) {
            Log::warning('Append-only DB triggers could not be created (likely missing TRIGGER privilege). Continuing with app-level model protection.', [
                'driver' => $driver,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function down(): void
    {
        try {
            DB::unprepared('DROP TRIGGER IF EXISTS activity_logs_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS activity_logs_no_delete');
            DB::unprepared('DROP TRIGGER IF EXISTS order_status_history_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS order_status_history_no_delete');
        } catch (Throwable $e) {
            Log::warning('Append-only DB triggers could not be dropped.', [
                'error' => $e->getMessage(),
            ]);
        }
    }
};
