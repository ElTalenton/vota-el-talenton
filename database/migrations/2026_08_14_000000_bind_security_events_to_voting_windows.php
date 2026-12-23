<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('security_events', function (Blueprint $table): void {
            $table->unsignedBigInteger('voting_window_id')->nullable();
            $table->unsignedBigInteger('actor_user_id')->nullable();

            $table->foreign('voting_window_id', 'security_events_window_foreign')
                ->references('id')
                ->on('voting_windows')
                ->restrictOnDelete();
            $table->foreign('actor_user_id', 'security_events_actor_foreign')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
            $table->index('voting_window_id', 'security_events_window_index');
            $table->index('actor_user_id', 'security_events_actor_index');
        });
    }

    public function down(): void
    {
        $dropsForeignKeysByColumns = Schema::getConnection()->getDriverName() === 'sqlite';

        Schema::table('security_events', function (Blueprint $table) use ($dropsForeignKeysByColumns): void {
            $table->dropForeign($dropsForeignKeysByColumns
                ? ['voting_window_id']
                : 'security_events_window_foreign');
            $table->dropForeign($dropsForeignKeysByColumns
                ? ['actor_user_id']
                : 'security_events_actor_foreign');
            $table->dropIndex('security_events_window_index');
            $table->dropIndex('security_events_actor_index');
            $table->dropColumn(['voting_window_id', 'actor_user_id']);
        });
    }
};
