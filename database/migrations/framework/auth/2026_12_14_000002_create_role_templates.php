<?php

namespace Pramnos\Framework\Migrations\AuthServer;

use Pramnos\Database\Migration;

/**
 * Creates `authserver.role_templates` and `role_template_items`, and `authserver.roles.template_id`.
 *
 * A role template is a role's grants written once: a role made from it carries exactly its items,
 * and `RoleTemplates::sync()` brings every such role back in line when the template changes. That
 * is the link `roles.template_id` keeps, so an application can ship ready roles that stay right
 * as the template is corrected.
 *
 * Under the `auth` feature with the roles themselves: templates are part of roles and
 * permissions, whether or not the optional licensing feature is on.
 *
 * An installation that ran the authserver feature's old migration has a `role_templates` of a
 * different shape (`role_templateid`, a text list of permission template ids) that no code ever
 * read. Empty, it is replaced. With rows, this stops and says so rather than drop them: the
 * Upgrade Guide row says how to look at them first. The other old template tables and their
 * functions go as well where empty ({@see dropOldTemplateTables()}).
 */
class CreateRoleTemplates extends Migration
{
    public string  $feature      = 'auth';
    public string  $scope        = 'framework';
    public int     $priority     = 21;
    public array   $dependencies = ['create_authserver_roles_table'];
    public $description  = 'Creates authserver.role_templates and role_template_items, and roles.template_id';

    public function up(): void
    {
        $db     = $this->application->database;
        $schema = $db->schema();

        $this->dropOldTemplateTables();

        if ($schema->hasTable('authserver.role_templates') && $schema->hasColumn('authserver.role_templates', 'role_templateid')) {
            $rows = $db->queryBuilder()->table('authserver.role_templates')->count();
            if ($rows > 0) {
                throw new \RuntimeException(
                    'authserver.role_templates has ' . $rows . ' row(s) in the old shape, which no framework code reads. '
                    . 'See the "Old template tables" row of the Upgrade Guide, then drop the table and migrate again.'
                );
            }
            $schema->dropTableIfExists('authserver.role_templates');
        }

        if (!$schema->hasTable('authserver.role_templates')) {
            $schema->createTable('authserver.role_templates', function ($table) {
                $table->comment('A role\'s grants written once: roles made from it carry exactly its items');
                $table->increments('role_template_id')
                    ->comment('Auto-increment identifier');
                $table->string('name', 100)
                    ->comment('Shown when choosing a template');
                $table->text('description')->nullable()
                    ->comment('What a role made from it is for');
                $table->integer('app_id')->nullable()
                    ->comment('The application it is written for; NULL = any');
                $table->timestamp('created_at')->useCurrent()
                    ->comment('When it was created');
            });
        }

        if (!$schema->hasTable('authserver.role_template_items')) {
            $schema->createTable('authserver.role_template_items', function ($table) {
                $table->comment('The grants a role template gives, as authserver.permissions rows would');
                $table->increments('role_template_item_id')
                    ->comment('Auto-increment identifier');
                $table->integer('role_template_id')
                    ->comment('authserver.role_templates.role_template_id');
                $table->string('object_type', 50)
                    ->comment('As authserver.permissions.object_type');
                $table->string('object_id', 100)->nullable()
                    ->comment('As authserver.permissions.object_id; NULL = every object');
                $table->string('action', 20)
                    ->comment('As authserver.permissions.action');
                $table->string('grant_type', 10)->default('allow')
                    ->comment('allow or deny');
                $table->index(['role_template_id'], 'idx_authserver_rti_template');
            });
        }

        if ($schema->hasTable('authserver.roles') && !$schema->hasColumn('authserver.roles', 'template_id')) {
            $schema->table('authserver.roles', function ($table) {
                $table->integer('template_id')->nullable()
                    ->comment('authserver.role_templates.role_template_id it was made from; NULL = its own');
            });
        }
    }

    /**
     * Take away the rest of the 2020 template tables where nothing was ever put in them.
     *
     * `authserver.permission_templates` and `permission_inheritance`, and the PostgreSQL
     * functions that read them, were created by the authserver feature and read by no framework
     * code. An empty one is dropped; one with rows stays, with a warning in the log, and does not
     * stop the migration: nothing depends on it either way. A function goes once the table it
     * reads is gone.
     *
     * An exception to "do not add a migration that undoes another": the owner chose to have
     * installations clean themselves rather than run a statement by hand, and the empty check
     * makes it safe.
     */
    private function dropOldTemplateTables(): void
    {
        $db     = $this->application->database;
        $schema = $db->schema();

        foreach (['authserver.permission_templates', 'authserver.permission_inheritance'] as $table) {
            if (!$schema->hasTable($table)) {
                continue;
            }
            $rows = $db->queryBuilder()->table($table)->count();
            if ($rows > 0) {
                \Pramnos\Logs\Logger::warning($table . ' has ' . $rows . ' row(s) and was kept. No framework code reads it; see the "Old template tables" row of the Upgrade Guide.');
                continue;
            }
            $schema->dropTableIfExists($table);
        }

        if (!$schema->getCapabilities()->isPostgreSQL()) {
            return;
        }
        // DDL, which the query builder does not express.
        if (!$schema->hasTable('authserver.permission_templates')) {
            $db->query('DROP FUNCTION IF EXISTS authserver.apply_role_template(INTEGER, VARCHAR, INTEGER, INTEGER)');
            $db->query('DROP FUNCTION IF EXISTS authserver.apply_permission_template(INTEGER, VARCHAR, INTEGER, INTEGER, INTEGER)');
        }
        if (!$schema->hasTable('authserver.permission_inheritance')) {
            $db->query('DROP FUNCTION IF EXISTS authserver.check_permission_with_inheritance(VARCHAR, INTEGER, VARCHAR, VARCHAR, VARCHAR)');
        }
    }

    public function down(): void
    {
        $schema = $this->application->database->schema();
        if ($schema->hasTable('authserver.roles') && $schema->hasColumn('authserver.roles', 'template_id')) {
            $schema->table('authserver.roles', function ($table) {
                $table->dropColumn('template_id');
            });
        }
        $schema->dropTableIfExists('authserver.role_template_items');
        $schema->dropTableIfExists('authserver.role_templates');
    }
}
