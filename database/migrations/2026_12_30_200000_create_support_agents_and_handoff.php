<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_agents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('display_name');
            $table->string('title')->default('Support');
            $table->string('avatar_path')->nullable();
            $table->boolean('is_available')->default(true);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->string('state', 24)->default('ai')->index(); // ai|waiting_human|human|resolved
            $table->foreignId('assigned_agent_id')->nullable()->constrained('support_agents')->nullOnDelete();
            $table->timestamp('handoff_requested_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
        });

        Schema::table('chat_messages', function (Blueprint $table) {
            // Who actually wrote it, so the widget can show "Josphat".
            $table->foreignId('support_agent_id')->nullable()->constrained('support_agents')->nullOnDelete();
            $table->string('kind', 16)->default('message'); // message|system
        });
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('support_agent_id');
            $table->dropColumn('kind');
        });
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assigned_agent_id');
            $table->dropColumn(['state', 'handoff_requested_at', 'resolved_at']);
        });
        Schema::dropIfExists('support_agents');
    }
};
