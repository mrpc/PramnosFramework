<?php

namespace Pramnos\Framework\Migrations\Conversations;

use Pramnos\Database\Migration;

/**
 * `conversation_members.muted_until` — a temporary mute (FW-610): a conversation (or a person in
 * it) muted for a while, not for good, with nothing to remember to undo. Independent of `muted`
 * itself, which stays whatever it already was — once this passes, the permanent setting is exactly
 * what it was before the snooze, not "unmuted" by having been muted temporarily.
 */
class AddMutedUntilToConversationMembers extends Migration
{
    public string $feature     = 'conversations';
    public string $scope       = 'framework';
    public int    $priority    = 20;
    public $description = 'Adds conversation_members.muted_until, a temporary mute independent of the permanent one';

    public function up(): void
    {
        $schema = $this->application->database->schema();

        if (!$schema->hasTable('chat.conversation_members') || $schema->hasColumn('chat.conversation_members', 'muted_until')) {
            return;
        }

        $schema->table('chat.conversation_members', function ($table) {
            $table->unsignedInteger('muted_until')->nullable()->comment('Muted until this Unix timestamp, regardless of the permanent muted column; null when not snoozed');
        });
    }

    public function down(): void
    {
        $schema = $this->application->database->schema();

        if (!$schema->hasTable('chat.conversation_members') || !$schema->hasColumn('chat.conversation_members', 'muted_until')) {
            return;
        }

        $schema->table('chat.conversation_members', function ($table) {
            $table->dropColumn('muted_until');
        });
    }
}
