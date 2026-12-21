<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salary_setup_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('scheme_id')->constrained('schemes')->restrictOnDelete();
            $table->date('effective_from');
            $table->string('reason', 500);
            $table->string('source', 10);                          // screen | import
            $table->string('file_name')->nullable();
            $table->string('status', 12)->index();                 // staged | applied | discarded
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('valid_rows')->default(0);
            $table->unsignedInteger('error_rows')->default(0);
            $table->unsignedInteger('employees_set_up')->default(0);
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('created_by_name')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->string('applied_by_name')->nullable();
            $table->timestamps();
        });

        // One staged employee. `data` holds the amounts, so it is encrypted by the model cast.
        Schema::create('salary_setup_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('salary_setup_batch_id')->constrained('salary_setup_batches')->cascadeOnDelete();
            $table->unsignedInteger('row_no');
            $table->text('data');                                  // ENCRYPTED
            $table->json('errors')->nullable();
            $table->json('warnings')->nullable();
            $table->string('status', 10);                          // valid | error | applied
            $table->unsignedBigInteger('applied_version_id')->nullable()->index(); // the salary version this row created (no FK: versions are immutable history)
            $table->timestamps();
            $table->index(['salary_setup_batch_id', 'status'], 'sal_setup_rows_batch_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('salary_setup_rows');
        Schema::dropIfExists('salary_setup_batches');
    }
};
