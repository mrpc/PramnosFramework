<?php

declare(strict_types=1);

namespace Pramnos\Auth;

use Pramnos\Database\Database;

/**
 * Roles made from a template, kept in line with it — the licensing feature's role templates.
 *
 * A template (`authserver.role_templates`) lists grants once (`role_template_items`). A role made
 * from it is linked by `authserver.roles.template_id` and carries exactly those grants: editing
 * the template and calling {@see sync()} rewrites every linked role's `authserver.permissions`
 * rows. A role that needs grants of its own is unlinked first ({@see unlink()}), and from then on
 * is an ordinary role that keeps what it has.
 *
 * Each change goes out as `permissions_changed` for the role, so the applications that cache a
 * holder's permissions hear about it.
 */
final class RoleTemplates
{
    private const T_TEMPLATES = 'authserver.role_templates';
    private const T_ITEMS     = 'authserver.role_template_items';
    private const T_ROLES     = 'authserver.roles';
    private const T_PERMS     = 'authserver.permissions';

    public function __construct(private readonly Database $database)
    {
    }

    /**
     * Make a role from a template, with its grants.
     *
     * @param int|null $organizationId The owning organisation; NULL for a system-wide role
     * @return int The new role's id
     * @throws \InvalidArgumentException When there is no such template
     */
    public function createRole(int $templateId, string $name, ?int $organizationId = null): int
    {
        $template = $this->database->queryBuilder()->table(self::T_TEMPLATES)->where('role_template_id', $templateId)->first();
        if (!$template || $template->numRows < 1) {
            throw new \InvalidArgumentException('No role template ' . $templateId);
        }

        $this->database->queryBuilder()->table(self::T_ROLES)->insert([
            'role_name'       => $name,
            'description'     => $template->fields['description'] ?? null,
            Role::organizationColumn() => $organizationId,
            'is_active'       => true,
            'template_id'     => $templateId,
        ]);
        $roleId = (int) $this->database->queryBuilder()->table(self::T_ROLES)
            ->where('template_id', $templateId)->orderBy('roleid', 'desc')->first()->fields['roleid'];

        $this->write($roleId, $this->items($templateId));

        return $roleId;
    }

    /**
     * Bring every role made from a template back in line with its items.
     *
     * @return int How many roles were rewritten
     */
    public function sync(int $templateId): int
    {
        $items = $this->items($templateId);
        $roles = $this->database->queryBuilder()->table(self::T_ROLES)->select(['roleid'])->where('template_id', $templateId)->get();
        $count = 0;
        while ($roles && $roles->fetch()) {
            $this->write((int) $roles->fields['roleid'], $items);
            $count++;
        }

        return $count;
    }

    /** Detach a role from its template: it keeps its grants and stops following the template. */
    public function unlink(int $roleId): void
    {
        $this->database->queryBuilder()->table(self::T_ROLES)->where('roleid', $roleId)->update(['template_id' => null]);
    }

    /**
     * Replace a role's grants with these.
     *
     * @param list<array<string, mixed>> $items
     */
    private function write(int $roleId, array $items): void
    {
        $this->database->queryBuilder()->table(self::T_PERMS)
            ->where('subject_type', 'role')->where('subject_id', $roleId)->delete();
        foreach ($items as $item) {
            $this->database->queryBuilder()->table(self::T_PERMS)->insert([
                'subject_type' => 'role',
                'subject_id'   => $roleId,
                'object_type'  => $item['object_type'],
                'object_id'    => $item['object_id'] ?? null,
                'action'       => $item['action'],
                'grant_type'   => $item['grant_type'] ?? 'allow',
                'app_id'       => $item['app_id'],
                'is_active'    => true,
            ]);
        }
        WebhookService::permissionsChanged('role', $roleId, ['operation' => 'template']);
    }

    /** @return list<array<string, mixed>> A template's items, with its application */
    private function items(int $templateId): array
    {
        $template = $this->database->queryBuilder()->table(self::T_TEMPLATES)->where('role_template_id', $templateId)->first();
        $appId    = $template && $template->numRows > 0 && ($template->fields['app_id'] ?? null) !== null ? (int) $template->fields['app_id'] : null;

        $items  = [];
        $result = $this->database->queryBuilder()->table(self::T_ITEMS)->where('role_template_id', $templateId)->get();
        while ($result && $result->fetch()) {
            $items[] = $result->fields + ['app_id' => $appId];
        }

        return $items;
    }
}
