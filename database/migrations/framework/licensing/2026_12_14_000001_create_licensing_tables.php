<?php

namespace Pramnos\Framework\Migrations\Licensing;

use Pramnos\Database\Migration;

/**
 * Creates the licensing feature's tables: what an organisation has bought, as a ceiling over
 * the permissions its own roles grant.
 *
 * - `authserver.permission_sets` / `permission_set_items` — a named list of
 *   `(object_type, action)` pairs: what a licence lets an application's users do at most.
 *   `is_read` marks the pairs left when a licence runs out in `read_only` mode.
 * - `authserver.licenses` — an organisation's licence: when it runs, and what happens after.
 *   For `grace_days` after `ends_at` it still counts (or the smaller `grace_license_id` counts
 *   in its place); then `expiry_mode` decides: `hard`, nothing, or `read_only`, the set's
 *   `is_read` pairs.
 * - `authserver.license_applications` — the applications a licence covers, each with its
 *   permission set (NULL = no ceiling), `max_users` (NULL = unlimited) and `quotas`, which the
 *   framework stores and serves and the application enforces.
 * - `authserver.license_seats` — who holds one of an application's seats in an organisation.
 *   State, not history: a seat taken back is deleted, and the audit log records who did it.
 *
 * In the `authserver` schema with the rest of permissions (rule 15). No foreign keys, like the
 * other permission tables: `PermissionResolver` and `Licensing` keep the references, and the
 * licence screens remove dependent rows.
 */
class CreateLicensingTables extends Migration
{
    public string  $feature      = 'licensing';
    public string  $scope        = 'framework';
    public int     $priority     = 60;
    public array   $dependencies = ['create_authserver_schema'];
    public $description  = 'Creates the licensing tables: permission sets, licences, their applications and seats';

    public function up(): void
    {
        $schema = $this->application->database->schema();

        if (!$schema->hasTable('authserver.permission_sets')) {
            $schema->createTable('authserver.permission_sets', function ($table) {
                $table->comment('A named ceiling: the most a licence lets an application\'s users do');
                $table->increments('permission_set_id')
                    ->comment('Auto-increment identifier');
                $table->string('name', 100)
                    ->comment('Shown on the licence screens');
                $table->text('description')->nullable()
                    ->comment('What the set is for');
                $table->timestamp('created_at')->useCurrent()
                    ->comment('When it was created');
            });
        }

        if (!$schema->hasTable('authserver.permission_set_items')) {
            $schema->createTable('authserver.permission_set_items', function ($table) {
                $table->comment('The (object_type, action) pairs of a permission set; * matches any');
                $table->integer('permission_set_id')
                    ->comment('authserver.permission_sets.permission_set_id');
                $table->string('object_type', 50)
                    ->comment('The object type, as in authserver.permissions; * for any');
                $table->string('action', 20)
                    ->comment('The action, as in authserver.permissions; * for any');
                $table->boolean('is_read')->default(false)
                    ->comment('Kept when the licence has run out in read_only mode');
                $table->primary(['permission_set_id', 'object_type', 'action']);
            });
        }

        if (!$schema->hasTable('authserver.licenses')) {
            $schema->createTable('authserver.licenses', function ($table) {
                $table->comment('An organisation\'s licence: which applications, until when, and what happens after');
                $table->increments('license_id')
                    ->comment('Auto-increment identifier');
                $table->integer('organization_id')
                    ->comment('organizations.organization_id of the licensee');
                $table->string('name', 100)
                    ->comment('Shown on the licence screens');
                $table->timestamp('starts_at')->nullable()
                    ->comment('When it starts counting; NULL = already');
                $table->timestamp('ends_at')->nullable()
                    ->comment('When it runs out; NULL = never');
                $table->string('expiry_mode', 10)->default('hard')
                    ->comment('After ends_at and the grace days: hard (nothing) or read_only (the is_read pairs)');
                $table->integer('grace_days')->default(0)
                    ->comment('Days after ends_at it still counts, before expiry_mode applies');
                $table->integer('grace_license_id')->nullable()
                    ->comment('A smaller licence that counts instead during the grace days');
                $table->boolean('is_active')->default(true)
                    ->comment('false = withdrawn: counts as no licence');
                $table->timestamp('created_at')->useCurrent()
                    ->comment('When it was created');
                $table->index(['organization_id'], 'idx_authserver_licenses_org');
            });
        }

        if (!$schema->hasTable('authserver.license_applications')) {
            $schema->createTable('authserver.license_applications', function ($table) {
                $table->comment('The applications a licence covers, with their ceiling, seats and quotas');
                $table->integer('license_id')
                    ->comment('authserver.licenses.license_id');
                $table->integer('app_id')
                    ->comment('applications.appid, as authserver.permissions.app_id');
                $table->integer('permission_set_id')->nullable()
                    ->comment('The ceiling; NULL = whatever the roles grant');
                $table->integer('max_users')->nullable()
                    ->comment('Seats; NULL = unlimited');
                $table->text('quotas')->nullable()
                    ->comment('JSON object of limits the application enforces');
                $table->primary(['license_id', 'app_id']);
            });
        }

        if (!$schema->hasTable('authserver.license_seats')) {
            $schema->createTable('authserver.license_seats', function ($table) {
                $table->comment('Who holds a seat of an application in an organisation');
                $table->integer('organization_id')
                    ->comment('organizations.organization_id');
                $table->integer('app_id')
                    ->comment('applications.appid');
                $table->bigInteger('userid')
                    ->comment('users.userid of the seat holder');
                $table->bigInteger('assigned_by')->nullable()
                    ->comment('users.userid of who gave it; NULL = taken on first sign-in');
                $table->timestamp('assigned_at')->useCurrent()
                    ->comment('When it was given');
                $table->primary(['organization_id', 'app_id', 'userid']);
                $table->index(['userid'], 'idx_authserver_license_seats_user');
            });
        }
    }

    public function down(): void
    {
        $schema = $this->application->database->schema();
        foreach (['license_seats', 'license_applications', 'licenses', 'permission_set_items', 'permission_sets'] as $table) {
            $schema->dropTableIfExists('authserver.' . $table);
        }
    }
}
