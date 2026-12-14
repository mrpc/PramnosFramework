<?php
namespace Pramnos\Auth;
/**
 * Store and manage permissions.
 *
 * Storage moved, the API did not. This class historically read
 * `<prefix>permissions`, a table **no migration creates** and which nothing
 * calls `setupDb()` for — so on a stock installation it did not exist, and every
 * lookup failed. Rather than retire a working API, it became the simple face of
 * the one permission store the framework has:
 *
 *   1. `authserver.permissions`, created by the `auth` feature's migrations, so
 *      every installation with users has it. Read through PermissionResolver and
 *      written through this class's allow()/deny().
 *   2. `<prefix>permissions` only where an installation hand-built it and the
 *      new store is absent — an installation predating the move.
 *   3. Neither: the class says so instead of guessing. That distinction is the
 *      one that used to be missing — a failed lookup was reported as `false`,
 *      indistinguishable from a deny, so callers refused everything.
 *
 * When both exist, the new store wins and the fact is logged: rows left in the
 * old table would otherwise stop counting without anybody being told.
 *
 * The new store understands more than this API can express (roles, priorities,
 * expiry, audience scoping, ABAC conditions). Reading it through these methods
 * gives the subset they describe; use PermissionResolver directly for the rest.
 *
 * Moving old rows across: docs/Pramnos_Legacy_Permissions_Migration.md.
 */
class Permissions extends \Pramnos\Framework\Base
{

    protected $_storageMethod = 'database';

    /** @var string|null Resolved store: legacy|authserver|none */
    protected $_store = null;
    protected $_cache = array();

    /**
     * The organisation {@see isAllowedInOrganization()} is asking about, for the length of
     * that call; null means "whatever {@see \Pramnos\Auth\OrganizationScope} says".
     */
    private ?int $organizationOverride = null;
    protected $_defaut = array();

    /**
     * Factory method
     * @staticvar pramnos_permissions $instance
     * @return Permissions
     */
    public static function &getInstance($storageMethod = 'database')
    {
        static $instance=null;
        if (!is_object($instance)) {
            $instance = new Permissions($storageMethod);
        }
        return $instance;
    }

    /**
     * Instance constructor
     * @param string $storageMethod Defaults to database
     */
    public function __construct($storageMethod = 'database')
    {
        $this->_storageMethod = $storageMethod;
        parent::__construct();
    }

    /**
     * The database connection this instance works through.
     *
     * A single seam, so that store selection and the read/write paths can be
     * exercised without a live connection — and so that a test never has to
     * reach into the Factory singleton, which is shared with every other test
     * in the process.
     *
     * @return \Pramnos\Database\Database
     */
    protected function db()
    {
        return \Pramnos\Framework\Factory::getDatabase();
    }

    /**
     * Set a default privilege. For example, view can be always true.
     * @param string $privilege
     * @param boolean $value
     * @return \pramnos_permissions
     */
    public function setDefaultPermission($privilege, $value)
    {
        $this->_defaut[$privilege] = (bool) $value;
        return $this;
    }

    /**
     * Remove a permission
     * @param string $subject
     * @param string $resource
     * @param string $privilege
     * @param string $resourceElement
     * @param string $resourceType
     * @param string $subjectType
     * @return \pramnos_permissions
     */
    public function removePermission($subject, $resource, $privilege,
        $resourceElement = '', $resourceType = 'module', $subjectType = 'user')
    {
        if ($this->activeStore() === 'authserver') {
            return $this->_writeToAuthserver(
                $subject, $resource, $privilege,
                $resourceElement, $subjectType, null
            );
        }

        $database = $this->db();
        if ($subjectType == 'user') {
            $sql = $database->prepareQuery(
                "DELETE FROM `" . DB_PERMISSIONSTABLE . "` "
                . " WHERE `userid` = %d "
                . " AND `resource` = %s AND `resourcetype`= %s "
                . " AND `privilege` = %s AND `resourceelement` = %s "
                . " AND `subjecttype` = 'user'",
                $subject, $resource, $resourceType, $privilege,
                $resourceElement
            );
        } else {
            $sql = $database->prepareQuery(
                "DELETE FROM `" . DB_PERMISSIONSTABLE . "`
                WHERE `subject` = %s
                AND `resource` = %s
                AND `resourcetype`= %s
                AND `privilege` = %s
                AND `subjecttype` = %s
                AND `resourceelement` = %s",
                $subject, $resource, $resourceType, $privilege,
                $subjectType, $resourceElement
            );
        }

        $database->query($sql);
        $database->cacheflush('permissions');
        // The instance cache has to go too. setPermission() clears it and this
        // did not, so within one request a revoked permission kept answering
        // "allowed" from memory — the query cache was flushed, but nothing ever
        // asked the database again.
        $this->_cache = array();
        return $this;
    }

    /**
     * Set a permission
     * @param string $subject
     * @param string $resource
     * @param string $privilege The privilege of the resource
     * that we allow the subject to use
     * @param string $resourceElement If we want to set a
     * permission for a specific element of a resource
     * @param string $resourceType A module, a menu, whatever you want
     * @param string $subjectType Can be a user, a group or whatever
     * else you want
     * @param boolean $value True or false. Otherwise the permission record
     * will be deleted.
     * @return \pramnos_permissions
     */
    protected function setPermission($subject, $resource, $privilege,
            $resourceElement = '', $resourceType = 'module',
            $subjectType = 'user', $value = false)
    {
        if ($value === '' or $value === NULL) {
            return $this->removePermission(
                $subject, $resource, $privilege,
                $resourceElement, $resourceType, $subjectType
            );
        }

        if ($this->activeStore() === 'authserver') {
            return $this->_writeToAuthserver(
                $subject, $resource, $privilege,
                $resourceElement, $subjectType, (bool) $value
            );
        }

        $database = $this->db();
        $database->cacheflush('permissions');
        $this->_cache = array(); // Invalidate local instance cache

        // Delete any existing permission record first (since permissions table lacks a unique index)
        if ($subjectType == 'user') {
            $sql = "DELETE FROM `" . DB_PERMISSIONSTABLE . "` WHERE `userid` = %d AND `resource` = %s AND `resourcetype` = %s AND `privilege` = %s AND `resourceelement` = %s AND `subjecttype` = %s";
            $database->query($database->prepareQuery($sql, $subject, $resource, $resourceType, $privilege, $resourceElement, $subjectType));
        } else {
            $sql = "DELETE FROM `" . DB_PERMISSIONSTABLE . "` WHERE `subject` = %s AND `resource` = %s AND `resourcetype` = %s AND `privilege` = %s AND `resourceelement` = %s AND `subjecttype` = %s";
            $database->query($database->prepareQuery($sql, $subject, $resource, $resourceType, $privilege, $resourceElement, $subjectType));
        }

        $data = [
            ['fieldName' => 'resource', 'value' => $resource, 'type' => 'string'],
            ['fieldName' => 'resourcetype', 'value' => $resourceType, 'type' => 'string'],
            ['fieldName' => 'privilege', 'value' => $privilege, 'type' => 'string'],
            ['fieldName' => 'resourceelement', 'value' => $resourceElement, 'type' => 'string'],
            ['fieldName' => 'subjecttype', 'value' => $subjectType, 'type' => 'string'],
            ['fieldName' => 'value', 'value' => (int) $value, 'type' => 'integer']
        ];
        
        if ($subjectType == 'user') {
            $data[] = ['fieldName' => 'userid', 'value' => (int)$subject, 'type' => 'integer'];
        } else {
            $data[] = ['fieldName' => 'subject', 'value' => $subject, 'type' => 'string'];
        }

        $table = str_replace('#PREFIX#', $database->prefix, DB_PERMISSIONSTABLE);
        $database->insertDataToTable($table, $data);
        $database->cacheflush('permissions');
        
        return $this;
    }

    /**
     * Allow to a subject a privilege on a resource or an element of a resource
     * @param string $subject
     * @param string $resource
     * @param array|string $privilege The privilege of the
     * resource that we allow the subject to use
     * @param string $resourceElement If we want to set a
     * permission for a specific element of a resource
     * @param string $resourceType A module, a menu, whatever you want
     * @param string $subjectType Can be a user, a group or
     * whatever else you want
     * @return \pramnos_permissions
     */
    public function allow($subject, $resource, $privilege,
        $resourceElement = '', $resourceType = 'module', $subjectType = 'user')
    {
        if (is_array($privilege)) { //Quick allow mass privileges
            if ($resourceElement === '') {
                return $this->allowMany($subject, [$resource => $privilege], $resourceType, $subjectType);
            }
            foreach ($privilege as $priv) {
                $this->allow(
                    $subject, $resource, $priv, $resourceElement,
                    $resourceType, $subjectType
                );
            }
            return $this;
        }
        return $this->setPermission(
            $subject, $resource, $privilege,
            $resourceElement, $resourceType, $subjectType, true
        );
    }

    /**
     * Grant one subject many privileges on many resources, as one write.
     *
     * ```php
     * $permissions->allowMany($roleId, [
     *     'posts'    => ['read', 'create', 'update'],
     *     'channels' => ['read'],
     * ], 'module', 'group');
     * ```
     *
     * The same grants as an `allow()` per privilege, on the whole of each resource,
     * without paying per privilege for what only needs doing once: the rows are written
     * in one transaction, the permission cache is flushed once, and `permissions_changed`
     * is queued once for the subject — whose holder lookup used to run for every
     * privilege, even for a role created a moment ago that nobody holds yet. Setting up a
     * new organisation's roles is the case this exists for.
     *
     * Either every grant is written or none is: a failure rolls the transaction back and
     * is raised.
     *
     * @param  string|int                  $subject      User id, or role id for a group
     * @param  array<string, list<string>> $grants       resource => privileges
     * @param  string                      $resourceType A module, a menu, whatever you want
     * @param  string                      $subjectType  user|group
     * @return $this
     */
    public function allowMany($subject, array $grants, string $resourceType = 'module', string $subjectType = 'user'): static
    {
        if ($this->activeStore() !== 'authserver') {
            // The legacy table has no webhook and is on its way out: one at a time is enough there.
            foreach ($grants as $resource => $privileges) {
                foreach ((array) $privileges as $privilege) {
                    $this->setPermission($subject, (string) $resource, $privilege, '', $resourceType, $subjectType, true);
                }
            }

            return $this;
        }

        $mapped = match ($subjectType) {
            'user'  => 'user',
            'group' => 'role',
            default => null,
        };
        if ($mapped === null) {
            \Pramnos\Logs\Logger::logError(
                'Cannot store permissions for subject type "' . $subjectType
                . '" in authserver.permissions: the model knows users and roles only. '
                . 'The grants were not written.'
            );

            return $this;
        }

        $database = $this->db();
        $database->startTransaction();
        try {
            $byResource = [];
            $rows       = [];
            foreach ($grants as $resource => $privileges) {
                $actions = array_values(array_unique(array_map(
                    static fn ($privilege): string => $privilege === 'admin' ? '*' : (string) $privilege,
                    (array) $privileges
                )));
                if ($actions === []) {
                    continue;
                }
                $byResource[(string) $resource] = $actions;
                foreach ($actions as $action) {
                    $rows[] = [
                        'subject_type' => $mapped,
                        'subject_id'   => (int) $subject,
                        'object_type'  => (string) $resource,
                        'object_id'    => null,
                        'action'       => $action,
                        'grant_type'   => 'allow',
                        'priority'     => 100,
                        'is_active'    => true,
                    ];
                }
            }

            if ($rows !== []) {
                // Replaces rather than accumulates, as allow() does: one DELETE for every
                // resource it touches, and one INSERT for every row — a role of a dozen
                // modules was two dozen statements each way.
                $database->queryBuilder()->table('authserver.permissions')
                    ->where('subject_type', $mapped)
                    ->where('subject_id', (int) $subject)
                    ->whereNull('object_id')
                    ->where(function ($any) use ($byResource) {
                        foreach ($byResource as $resource => $actions) {
                            $any->orWhere(function ($one) use ($resource, $actions) {
                                $one->where('object_type', $resource)->whereIn('action', $actions);
                            });
                        }
                    })
                    ->delete();
                $database->queryBuilder()->table('authserver.permissions')->insertMany($rows);
            }
            $database->commitTransaction();
        } catch (\Throwable $exception) {
            $database->rollbackTransaction();
            throw $exception;
        }

        $this->_cache = array();
        $database->cacheflush('permissions');
        WebhookService::permissionsChanged($mapped, (int) $subject, ['operation' => 'update']);

        return $this;
    }

    /**
     * Deny to a subject a privilege on a resource or an element of a resource
     * @param string $subject
     * @param string $resource
     * @param array|string $privilege The privilege of the resource that
     * we allow the subject to use
     * @param string $resourceElement If we want to set a permission for
     * a specific element of a resource
     * @param string $resourceType A module, a menu, whatever you want
     * @param string $subjectType Can be a user, a group or whatever
     * else you want
     * @return \pramnos_permissions
     */
    public function deny($subject, $resource, $privilege,
        $resourceElement = '', $resourceType = 'module', $subjectType = 'user')
    {
        if (is_array($privilege)) { //Quick allow mass privileges
            foreach ($privilege as $priv) {
                $this->deny(
                    $subject, $resource, $priv, $resourceElement,
                    $resourceType, $subjectType
                );
            }
            return $this;
        }
        return $this->setPermission(
            $subject, $resource, $privilege,
            $resourceElement, $resourceType, $subjectType, false
        );
    }

    /**
     * Forget every answer this instance and the query cache hold.
     *
     * For code that writes `authserver.permissions` itself rather than through
     * {@see allow()} / {@see deny()}, which already do this — without it, the request that
     * changed a grant keeps reading the old one from memory.
     */
    public function clearCache(): void
    {
        $this->_cache = array();
        $this->db()->cacheflush('permissions');
    }

    /**
     * Check if a subject has access to a privilege of an element
     * of a resource.
     * @param string $subject A user id, a group id, or whatever
     * we want to check for access on something
     * @param string $resource
     * @param string $privilege The privilege of the resource that
     * we check if the subject can use
     * @param string $resourceElement If we want to get a permission
     * for a specific element of a resource
     * @param string $resourceType defaults to module
     * @param string $subjectType defaults to user
     * @param bool $nonExistEqualsFalse If set to true, if a permission
     * doesn't exist, we return false.
     *
     * With {@see OrganizationScope::resolveWith()} set, a user's roles are read for the
     * request's organisation only; {@see isAllowedInOrganization()} names one explicitly.
     * A resolver that fails refuses.
     *
     * @return  boolean|NULL
     */
    public function isAllowed($subject, $resource, $privilege,
            $resourceElement = '', $resourceType = 'module',
            $subjectType = 'user', $nonExistEqualsFalse = true)
    {
        // A failure to find the organisation refuses: falling back to the unscoped answer
        // would hand out the union of the user's roles in every organisation.
        try {
            $organizationId = $this->organizationId();
        } catch (\Throwable $ex) {
            \Pramnos\Logs\Logger::logError(
                'Refused ' . $resource . '.' . $privilege . ': the organisation could not be resolved: ' . $ex->getMessage(),
                $ex
            );
            return false;
        }
        // One answer per organisation: a decision about one must never be served for another.
        $cacheSubject = $organizationId === null ? $subject : $subject . '@org' . $organizationId;

        if ($nonExistEqualsFalse == false) {
            return $this->_isAllowed(
                $subject, $resource, $privilege,
                $resourceElement, $resourceType, $subjectType, false
            );
        }

        if (isset($this->_cache[$cacheSubject][$resource][$privilege]
            [$resourceElement][$resourceType][$subjectType])) {
            return $this->_cache[$cacheSubject][$resource][$privilege]
                [$resourceElement][$resourceType][$subjectType];
        }
        $this->_cache[$cacheSubject][$resource]
            [$privilege][$resourceElement][$resourceType]
            [$subjectType] = (bool) $this->_isAllowed(
                $subject,
                $resource, $privilege, $resourceElement, $resourceType,
                $subjectType
            );
        return $this->_cache[$cacheSubject][$resource][$privilege]
            [$resourceElement][$resourceType][$subjectType];
    }

    /**
     * {@see isAllowed()}, about one organisation named here rather than the request's.
     *
     * For a check made outside the request the organisation resolver describes — an
     * administration screen listing what a member may do in each of their organisations, a
     * worker acting for one tenant. The user's system-wide roles count, and the roles of
     * `$organizationId` if they are a member of it; roles in other organisations do not.
     *
     * Its own method rather than a parameter on `isAllowed()`, because a new parameter there
     * would stop every subclass that overrides it from loading.
     *
     * @param mixed  $subject        The user id
     * @param int    $organizationId The organisation the question is about
     * @param string $resource
     * @param string $privilege
     * @param string $resourceElement
     * @param string $resourceType
     * @param string $subjectType
     * @param bool   $nonExistEqualsFalse
     * @return bool|null
     */
    public function isAllowedInOrganization($subject, int $organizationId, $resource, $privilege,
            $resourceElement = '', $resourceType = 'module',
            $subjectType = 'user', $nonExistEqualsFalse = true)
    {
        $previous = $this->organizationOverride;
        $this->organizationOverride = $organizationId;

        try {
            return $this->isAllowed(
                $subject, $resource, $privilege, $resourceElement,
                $resourceType, $subjectType, $nonExistEqualsFalse
            );
        } finally {
            $this->organizationOverride = $previous;
        }
    }

    /**
     * The organisation the current check is about: the one named by
     * {@see isAllowedInOrganization()}, or the request's.
     *
     * @throws \Throwable Whatever the application's resolver threw; callers refuse.
     */
    private function organizationId(): ?int
    {
        return $this->organizationOverride ?? \Pramnos\Auth\OrganizationScope::current();
    }

    /**
     *
     * @param type $subject
     * @param type $resource
     * @param type $privilege
     * @param type $resourceElement
     * @param type $resourceType
     * @param type $subjectType
     * @param bool $nonExistEqualsFalse If set to true,
     * if a permission doesn't exist, we return false.
     */

    /**
     * Which permission store this installation actually has.
     *
     * A found store is cached: it will not disappear underneath a running
     * process, and every permission question would otherwise repeat the same
     * two catalogue lookups.
     *
     * **"none" is deliberately not cached.** This class is reached through a
     * process-wide singleton, and "no store" is the one answer that stops being
     * true: migrations create the tables, and anything holding an instance from
     * before — a queue worker, a daemon, the auto-migration path itself — would
     * go on refusing every permission for the life of the process. Re-asking
     * costs two catalogue lookups on an installation that has no permissions to
     * answer with anyway.
     *
     * @return string legacy|authserver|none
     */
    protected function activeStore()
    {
        if ($this->_store !== null) {
            return $this->_store;
        }

        $database = $this->db();

        // `authserver.permissions` is the framework's permission store. It ships
        // with the `auth` feature, so any installation that has users has it,
        // and it is what the rest of the framework reads and writes.
        // Asked through the schema builder rather than by running a SELECT: a
        // failed SELECT does not reliably raise here (it can simply return
        // false), and the builder also resolves `authserver.permissions` to
        // whatever the driver actually calls it — a schema on PostgreSQL, a
        // prefixed table name on MySQL.
        $hasNew    = $this->tableExists($database, 'authserver.permissions');
        $hasLegacy = $this->tableExists(
            $database,
            str_replace('#PREFIX#', $database->prefix, DB_PERMISSIONSTABLE)
        );

        if ($hasNew) {
            // Both present means an installation hand-built the old table before
            // the new one existed. Reading the new one is correct — it is what
            // everything else uses — but rows left behind in the old one would
            // silently stop counting, so say so rather than let it be discovered
            // as a permission that "stopped working".
            if ($hasLegacy) {
                \Pramnos\Logs\Logger::log(
                    'A legacy ' . DB_PERMISSIONSTABLE . ' table exists alongside '
                    . 'authserver.permissions. Permissions are read from and '
                    . 'written to authserver.permissions; any rows still in the '
                    . 'legacy table are ignored. See the Legacy Permissions '
                    . 'Migration guide for the SQL that moves them.',
                    'permissions'
                );
            }

            return $this->_store = 'authserver';
        }

        if ($hasLegacy) {
            return $this->_store = 'legacy';
        }

        // Not cached — see the note above.
        return 'none';
    }

    /**
     * Does a table exist, without letting the question itself become an error?
     *
     * Store selection runs before every permission question, including on
     * installations where neither table is there. A driver-level failure while
     * *looking* is not an answer about permissions, so it resolves to "absent"
     * rather than propagating out of an isAllowed() call.
     *
     * @param  \Pramnos\Database\Database $database
     * @param  string                     $table Resolved or schema-qualified name
     * @return bool
     */
    protected function tableExists($database, $table)
    {
        try {
            return $database->schema()->hasTable($table);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Answer from `authserver.permissions` in the terms this API speaks.
     *
     * The mapping is the same one the migration guide documents: resource is
     * object_type, resourceElement is object_id (empty meaning "any"), privilege
     * is action (with `admin` matching the `*` wildcard), and grant_type gives
     * the boolean. Deny-over-allow is already applied by the resolver.
     *
     * Grants carrying ABAC conditions are skipped: the resolver hands conditions
     * to the application to evaluate against its own request context, and this
     * API has no way to express or receive one — treating a conditional grant as
     * unconditional would hand out access the rule did not give.
     *
     * @return bool|null true allow, false deny, null no matching grant
     */
    protected function _isAllowedFromAuthserver($subject, $resource, $privilege,
        $resourceElement = '', $subjectType = 'user')
    {
        // Reached directly through the public _isAllowed() as well as through isAllowed(), so
        // the refusal for an organisation that cannot be found is made here too.
        try {
            $organizationId = $subjectType === 'user' ? $this->organizationId() : null;
        } catch (\Throwable $ex) {
            \Pramnos\Logs\Logger::logError($ex->getMessage(), $ex);
            return false;
        }

        try {
            $resolver = \Pramnos\Auth\PermissionResolver::make($this->db());
            // A replacement that does not resolve groups leaves them to the framework's own:
            // a group holds no seat and sits in no organisation a ceiling could narrow.
            if ($subjectType === 'group' && !method_exists($resolver, 'resolveForGroup')) {
                $resolver = new \Pramnos\Auth\PermissionResolver($this->db());
            }
            // A group is resolved as a group. `resolve()` takes a user id, so a group check
            // used to answer with the grants of the user whose id the group happened to have.
            // A user is resolved in the request's organisation when there is one: their
            // system-wide roles and that organisation's, not every organisation's at once.
            $result = $subjectType === 'group'
                ? $resolver->resolveForGroup((int) $subject, null)
                : ($organizationId === null
                    ? $resolver->resolve((int) $subject, null)
                    : $resolver->resolveForOrganization((int) $subject, null, $organizationId));
        } catch (\Throwable $ex) {
            \Pramnos\Logs\Logger::logError($ex->getMessage(), $ex);
            return null;
        }

        // Users and groups. A user's answer includes the roles of the groups they are in;
        // a group's is the roles it holds.
        if ($subjectType !== 'user' && $subjectType !== 'group') {
            return null;
        }

        $verdict = null;
        foreach ($result['permissions'] ?? [] as $grant) {
            // (string), not strict ===: $resource/$resourceElement are untyped on isAllowed()'s
            // own public signature, so a caller naming a numeric resource as an int is as valid
            // as one naming it as a string -- but a row's object_type/object_id always arrives a
            // string, straight from the driver, so an int resource never matched anything here
            // (FW-285).
            if ((string) ($grant['object_type'] ?? '') !== (string) $resource) {
                continue;
            }

            $objectId = $grant['object_id'] ?? null;
            if ($resourceElement !== '' && $objectId !== null && (string) $objectId !== (string) $resourceElement) {
                continue;
            }
            if ($resourceElement === '' && $objectId !== null) {
                continue;
            }

            $action = (string) ($grant['action'] ?? '');
            if ($action !== $privilege && $action !== '*'
                && !($privilege === 'admin' && $action === '*')) {
                continue;
            }
            if (($grant['conditions'] ?? null) !== null) {
                continue;
            }

            if (($grant['grant'] ?? '') === 'deny') {
                return false;
            }
            $verdict = true;
        }

        return $verdict;
    }

    /**
     * Write one grant to `authserver.permissions`, or remove it.
     *
     * The read path moved to the new store first; leaving the write path behind
     * meant `allow()` and `deny()` still targeted a table that does not exist,
     * so a grant could be neither made nor revoked on any installation that had
     * not hand-built the legacy table. Both sides now use the same store.
     *
     * The mapping is the one the migration guide documents: resource becomes
     * object_type, resourceElement becomes object_id (empty meaning "all objects
     * of this type"), `admin` becomes the `*` action, and a deny is stored above
     * allow so it dominates — the same tie-break the resolver applies.
     *
     * `resourceType` has no equivalent in the new model and is not stored. The
     * legacy table used it to separate modules from other kinds of resource;
     * object_type already carries that distinction.
     *
     * Existing matching rows are deleted first, so a second call with a
     * different verdict replaces rather than accumulates — which is what the
     * legacy implementation did, and what a caller flipping allow to deny
     * expects.
     *
     * @param  string    $subject         User id, or role id for a group
     * @param  string    $resource        Becomes object_type
     * @param  string    $privilege       Becomes action
     * @param  string    $resourceElement Becomes object_id; empty means all
     * @param  string    $subjectType     user|group — anything else cannot be
     *                                    represented and is refused loudly
     * @param  bool|null $value           true allow, false deny, null remove
     * @return $this
     */
    protected function _writeToAuthserver($subject, $resource, $privilege,
        $resourceElement = '', $subjectType = 'user', $value = null)
    {
        // The new model names subjects: a user, or a role (what this API calls a
        // group). Anything else was free-form in the legacy table and has no
        // home here — writing it under a wrong subject_type would create a grant
        // nothing can ever match.
        $mapped = match ($subjectType) {
            'user'  => 'user',
            'group' => 'role',
            default => null,
        };

        if ($mapped === null) {
            \Pramnos\Logs\Logger::logError(
                'Cannot store a permission for subject type "' . $subjectType
                . '" in authserver.permissions: the model knows users and roles '
                . 'only. The grant was not written.'
            );

            return $this;
        }

        $database = $this->db();
        $action   = $privilege === 'admin' ? '*' : $privilege;
        $objectId = $resourceElement === '' ? null : (string) $resourceElement;

        $match = static function ($builder) use (
            $mapped, $subject, $resource, $action, $objectId
        ) {
            $builder->table('authserver.permissions')
                ->where('subject_type', $mapped)
                ->where('subject_id', (int) $subject)
                ->where('object_type', $resource)
                ->where('action', $action);

            // NULL is not comparable with `=`, and object_id NULL is a
            // meaningful value here: "all objects of this type".
            return $objectId === null
                ? $builder->whereNull('object_id')
                : $builder->where('object_id', $objectId);
        };

        $match($database->queryBuilder())->delete();

        if ($value !== null) {
            $database->queryBuilder()
                ->table('authserver.permissions')
                ->insert([
                    'subject_type' => $mapped,
                    'subject_id'   => (int) $subject,
                    'object_type'  => $resource,
                    'object_id'    => $objectId,
                    'action'       => $action,
                    'grant_type'   => $value ? 'allow' : 'deny',
                    // Deny rules are stored above allow so they win a tie, which
                    // is how the rest of the system reads this table.
                    'priority'     => $value ? 100 : 1100,
                    'is_active'    => true,
                ]);
        }

        $this->_cache = array();
        $database->cacheflush('permissions');
        WebhookService::permissionsChanged($mapped, (int) $subject, [
            'object_type' => $resource,
            'action'      => $action,
            'operation'   => $value === null ? 'delete' : 'update',
        ]);

        return $this;
    }

    public function _isAllowed($subject, $resource, $privilege,
            $resourceElement = '', $resourceType = 'module',
            $subjectType = 'user', $nonExistEqualsFalse = true)
    {
        // The connection is fetched where it is needed — below, on the legacy
        // path. Asking for it up front made every permission question open a
        // database handle even when the answer never required one.
        $store = $this->activeStore();

        if ($store === 'authserver') {
            $verdict = $this->_isAllowedFromAuthserver(
                $subject, $resource, $privilege, $resourceElement, $subjectType
            );
            if ($verdict !== null) {
                return $verdict;
            }
            // No matching grant. With the tri-state flag that is "no opinion";
            // otherwise the documented contract is still "unknown means no".
            return $nonExistEqualsFalse == false
                ? null
                : ($this->_defaut[$privilege] ?? false);
        }

        if ($store === 'none') {
            // Nothing to consult. Saying "denied" here is what made a stock
            // installation refuse everything: the caller cannot tell a real deny
            // from a store that was never provisioned.
            return $nonExistEqualsFalse == false
                ? null
                : ($this->_defaut[$privilege] ?? false);
        }

        $database = $this->db();

        //If we are dealing with a module and subject is admin of this module,
        // then we can grand access to everything
        if ($resourceType == 'module'
            && ($resourceElement != '' || $privilege != 'admin')) {
            if ($this->_isAllowed(
                $subject, $resource, 'admin', '', 'module', $subjectType
            )) {
                return true;
            }
        }
        $permission = NULL;
        if ($subjectType == 'user' && $subject != "1"
            && $nonExistEqualsFalse == true) {
            //If we check for a user, first check the annonymous user
            $permission = $this->_isAllowed(
                '1', $resource, $privilege,
                $resourceElement, $resourceType, $subjectType
            );
        }
        if ($permission == NULL && $nonExistEqualsFalse == true) {
            //Check for default permissions
            if (isset($this->_defaut[$privilege])) {
                $permission = $this->_defaut[$privilege];
            }
        }

        if ($subjectType == 'user') {
            // First, we have to check if this user has a defined permission

            try {
                $sql = $database->prepareQuery(
                    "select `value` from `" . DB_PERMISSIONSTABLE . "`
                    WHERE `userid` = %d
                    AND `resource` = %s
                    AND `resourcetype`= %s
                    AND `privilege` = %s
                    AND `subjecttype` = %s
                    AND `resourceelement` = %s", $subject, $resource, $resourceType, $privilege,
                    $subjectType, $resourceElement
                );
                $result = $database->query($sql, true, 600, 'permissions');
            }
            catch (\Exception $exc) {
                return false;
            }

            if ($result->numRows != 0) {
                return (bool) $result->fields['value'];
            }
            if ($nonExistEqualsFalse == false) {
                return $permission;
            }
            $user = new \Pramnos\User\User($subject);
            if ($user->userid != 0) {
                $groups = $user->getGroups();

                $deny = false;
                foreach ($groups as $group) {
                    $temp = $this->_isAllowed(
                        $group->group_id, $resource,
                        $privilege, $resourceElement, $resourceType,
                        'group', false
                    );
                    if ($temp === false) {
                        $deny = true;
                    }
                    if ($temp === true) {
                        $permission = true;
                    }
                }
                if ($deny == true) {
                    $permission = false;
                }
            }
            return $permission;
        } else {
            // We are not looking for a user. Just run the check.
            try {
                $sql = $database->prepareQuery(
                    "select `value` from `" . DB_PERMISSIONSTABLE . "`
                    WHERE `subject` = %s
                    AND `resource` = %s
                    AND `resourcetype`= %s
                    AND `privilege` = %s
                    AND `subjecttype` = %s
                    AND `resourceelement` = %s", $subject, $resource, $resourceType, $privilege,
                    $subjectType, $resourceElement
                );
                $result = $database->query($sql, true, 600, 'permissions');
            }
            catch (Exception $exc) {
                return false;
            }

            if ($result->numRows == 0) {
                if ($permission == NULL && $nonExistEqualsFalse == true)
                    return false;
                elseif ($nonExistEqualsFalse == true)
                    return (bool) $permission;
                else
                    return $permission;
            } else {
                return (bool) $result->fields['value'];
            }
        }
    }

    /**
     * Setups the needed database table in case of db storage
     * @param boolean $foreignKeys Setup a foreign key for userid
     */
    public static function setupDb($foreignKeys = true)
    {
        // Static: no instance, so no db() seam here.
        $database = \Pramnos\Framework\Factory::getDatabase();
        if ($database->type == 'postgresql') {
            $statements = [
                "CREATE TABLE IF NOT EXISTS " . DB_PERMISSIONSTABLE . " (
                    userid bigint DEFAULT NULL,
                    subject varchar(80) DEFAULT NULL,
                    resource varchar(255) NOT NULL DEFAULT '',
                    resourceelement varchar(255) NOT NULL DEFAULT '',
                    value smallint NOT NULL DEFAULT 0,
                    privilege varchar(80) NOT NULL DEFAULT '',
                    resourcetype varchar(80) NOT NULL DEFAULT 'module',
                    subjecttype varchar(80) NOT NULL DEFAULT 'user'
                );",
                "CREATE INDEX IF NOT EXISTS idx_permissions_userid ON " . DB_PERMISSIONSTABLE . " (userid);",
                "CREATE INDEX IF NOT EXISTS idx_permissions_resource ON " . DB_PERMISSIONSTABLE . " (resource);",
                "CREATE INDEX IF NOT EXISTS idx_permissions_resourcetype ON " . DB_PERMISSIONSTABLE . " (resourcetype);"
            ];
            foreach ($statements as $sql) {
                $database->query($database->prepareQuery($sql));
            }
        } else {
            $statements = [
                "CREATE TABLE IF NOT EXISTS `" . DB_PERMISSIONSTABLE . "` (
                `userid` bigint(20) DEFAULT NULL,
                `subject` varchar(80) DEFAULT NULL,
                `resource` varchar(255) NOT NULL DEFAULT '',
                `resourceelement` varchar(255) NOT NULL DEFAULT '',
                `value` TINYINT(1) NOT NULL DEFAULT '0',
                `privilege` varchar(80) NOT NULL DEFAULT '',
                `resourcetype` varchar(80) NOT NULL DEFAULT 'module',
                `subjecttype` varchar(80) NOT NULL DEFAULT 'user',
                KEY `userid` (`userid`),
                KEY `resource` (`resource`),
                KEY `resourcetype` (`resourcetype`)
              ) ENGINE=InnoDB DEFAULT CHARSET=utf8; "
            ];
            foreach ($statements as $sql) {
                $database->query($database->prepareQuery($sql));
            }
        }

        if ($foreignKeys == true) {
            try {
                if ($database->type == 'postgresql') {
                    $fkSql = "ALTER TABLE " . DB_PERMISSIONSTABLE
                        . " ADD CONSTRAINT permissions_ibfk_1 "
                        . "FOREIGN KEY (userid) REFERENCES #PREFIX#users (userid)  "
                        . "ON DELETE CASCADE ON UPDATE CASCADE;";
                } else {
                    $fkSql = "ALTER TABLE `" . DB_PERMISSIONSTABLE
                            . "` ADD CONSTRAINT `permissions_ibfk_1` "
                            . "FOREIGN KEY (`userid`) REFERENCES `#PREFIX#users` (`userid`)  "
                            . "ON DELETE CASCADE ON UPDATE CASCADE;";
                }
                $database->query($database->prepareQuery($fkSql));
            }
            catch (\Exception $exc) {
                 // Handle or log trace
            }
        }
    }

}
