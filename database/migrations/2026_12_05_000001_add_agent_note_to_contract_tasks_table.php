<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contract_tasks', function (Blueprint $table) {
            $table->text('agent_note')->nullable();
            $table->foreignId('agent_note_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('agent_note_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('contract_tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('agent_note_by');
            $table->dropColumn(['agent_note', 'agent_note_at']);
        });
    }
};
