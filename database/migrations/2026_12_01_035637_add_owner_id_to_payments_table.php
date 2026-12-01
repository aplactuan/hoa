<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Record who paid each payment, so receipts keep the payer's name after a property changes hands.
     *
     * Existing payments are credited to whoever owned the property on the payment date, falling back
     * to the property's current owner.
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('owner_id')->nullable()->after('property_id')->constrained()->nullOnDelete();
        });

        DB::table('payments')
            ->join('properties', 'properties.id', '=', 'payments.property_id')
            ->orderBy('payments.id')
            ->select(['payments.id', 'payments.property_id', 'payments.paid_on', 'properties.current_owner_id'])
            ->chunk(500, function ($payments): void {
                foreach ($payments as $payment) {
                    $ownerId = DB::table('owners')
                        ->where('property_id', $payment->property_id)
                        ->whereNull('deleted_at')
                        ->whereDate('started_on', '<=', $payment->paid_on)
                        ->where(fn ($query) => $query->whereNull('ended_on')->orWhereDate('ended_on', '>', $payment->paid_on))
                        ->orderByRaw('id = ? desc', [$payment->current_owner_id ?? 0])
                        ->orderByDesc('started_on')
                        ->value('id') ?? $payment->current_owner_id;

                    DB::table('payments')->where('id', $payment->id)->update(['owner_id' => $ownerId]);
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('owner_id');
        });
    }
};
