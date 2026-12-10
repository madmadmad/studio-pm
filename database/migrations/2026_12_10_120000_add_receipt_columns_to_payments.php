<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            // The client's receipt for this payment (App\Jobs\SendPaymentReceiptJob):
            // when it went and to whom, or why it didn't. All null: none was sent.
            $table->timestamp('receipt_sent_at')->nullable()->after('paid_at');
            $table->json('receipt_recipients')->nullable()->after('receipt_sent_at');
            $table->string('receipt_error')->nullable()->after('receipt_recipients');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['receipt_sent_at', 'receipt_recipients', 'receipt_error']);
        });
    }
};
