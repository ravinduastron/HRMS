<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_account_import_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('scheme_id')->constrained()->restrictOnDelete();
            $table->string('file_name');
            $table->string('status', 12)->index();                       // staged | applied | discarded
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('valid_rows')->default(0);
            $table->unsignedInteger('error_rows')->default(0);
            $table->unsignedInteger('skipped_rows')->default(0);         // no bank details filled in
            $table->unsignedInteger('applied_rows')->default(0);
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->string('uploaded_by_name')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();
        });

        Schema::create('bank_account_import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_account_import_batch_id')->constrained(indexName: 'bank_import_rows_batch_fk')->cascadeOnDelete();
            $table->unsignedInteger('row_no');
            $table->text('data');                                        // ENCRYPTED by the model cast (holds account numbers)
            $table->json('errors')->nullable();
            $table->json('warnings')->nullable();
            $table->string('status', 10);                                // valid | error | applied
            $table->unsignedBigInteger('bank_account_id')->nullable();
            $table->timestamps();
            $table->index(['bank_account_import_batch_id', 'status'], 'bank_import_rows_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_account_import_rows');
        Schema::dropIfExists('bank_account_import_batches');
    }
};
