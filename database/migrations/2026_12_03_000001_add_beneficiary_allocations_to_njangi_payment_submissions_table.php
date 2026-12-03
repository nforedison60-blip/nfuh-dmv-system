<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store an optional itemised split of a member's payment across the
     * session's beneficiaries, e.g. {"12": "500.00", "15": "200.00"}
     * (beneficiary member_id => amount).
     *
     * NULL means "split equally among all beneficiaries" (the original behaviour),
     * so existing submissions are unaffected.
     */
    public function up(): void
    {
        Schema::table('njangi_payment_submissions', function (Blueprint $table) {
            $table->json('beneficiary_allocations')->nullable()->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('njangi_payment_submissions', function (Blueprint $table) {
            $table->dropColumn('beneficiary_allocations');
        });
    }
};
