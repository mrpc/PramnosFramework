<?php

namespace Pramnos\Framework\Migrations\Llm;

use Pramnos\Database\Migration;

/**
 * `ai_routines.needs_rewrite` — a scheduled ask whose prompt still leans on its conversation.
 *
 * A run of an ask is given its prompt alone, not the conversation it is answered into. A task
 * made before that, with a conversation, was corrected there — "add Cyprus", "a table" — and its
 * prompt does not say so. This marks those once: before its next run the prompt is written again,
 * standing on its own, from the conversation ({@see \Pramnos\Llm\Chat\Conversations::standalone()}),
 * and the mark is cleared. A task made since writes its prompt standing on its own, and is never
 * marked.
 *
 * State, not history (rule 14): whether one rewrite is still owed. The old and the new prompt go
 * to `changelog_events` as the rewrite happens.
 */
class AddNeedsRewriteToAiRoutines extends Migration
{
    public string  $feature      = 'llm';
    public string  $scope        = 'framework';
    public int     $priority     = 50;
    public $description = 'Adds ai_routines.needs_rewrite: a scheduled ask whose prompt is written again once, standing on its own';

    public function up(): void
    {
        $schema = $this->application->database->schema();
        if (!$schema->hasTable('pramnos.ai_routines') || $schema->hasColumn('pramnos.ai_routines', 'needs_rewrite')) {
            return;
        }

        $schema->table('pramnos.ai_routines', fn ($table) => $table->boolean('needs_rewrite')->default(false)
            ->comment('An ask whose prompt is written again once, from its conversation, before its next run'));

        // The asks that have a conversation already: their prompt is what was corrected there.
        $this->application->database->queryBuilder()->table('pramnos.ai_routines')
            ->where('kind', 'ask')->whereNotNull('conversation_id')->update(['needs_rewrite' => true]);
    }

    public function down(): void
    {
        $schema = $this->application->database->schema();
        if ($schema->hasTable('pramnos.ai_routines') && $schema->hasColumn('pramnos.ai_routines', 'needs_rewrite')) {
            $schema->table('pramnos.ai_routines', fn ($table) => $table->dropColumn(['needs_rewrite']));
        }
    }
}
