<?php

declare(strict_types=1);

namespace Pramnos\Auth;

use Pramnos\Database\Database;

/**
 * The licensing feature's ceiling: what an organisation's licence lets its own roles grant.
 *
 * effective = (RBAC ∩ ABAC) ∩ licence. The ceiling applies to grants that come from an
 * **organisation's role** (`authserver.roles.organization_id` set), always, with that
 * organisation's licence: an application that leaves the organisation out of a request still
 * gets the narrowed answer. System-wide roles and grants made to a user directly have no
 * ceiling, so the operators and the super-administrator are never narrowed. A deny is never
 * narrowed either: it can only take away.
 *
 * For one organisation and one application, the licences that count (active, started, within
 * `ends_at` plus `grace_days`, or the `grace_license_id` in their place during the grace days)
 * give the ceiling as the union of their permission sets. A licence past its grace days counts
 * in `read_only` mode with the set's `is_read` pairs, and in `hard` mode not at all. Where the
 * application has `max_users`, a person counts only with a seat in `authserver.license_seats`.
 *
 * Opt-in: with the feature off its tables do not exist, {@see installed()} says so, and
 * {@see PermissionResolver} skips all of this.
 */
final class Licensing
{
    private const T_LICENSES = 'authserver.licenses';
    private const T_APPS     = 'authserver.license_applications';
    private const T_ITEMS    = 'authserver.permission_set_items';
    private const T_SEATS    = 'authserver.license_seats';

    /** @var array<string, list<array{object_type: string, action: string}>|null> ceilings by "org:app:user" */
    private array $ceilings = [];

    /** @var array<int, list<array<string, mixed>>> licence rows by organisation */
    private array $licenses = [];

    public function __construct(private readonly Database $database, private readonly ?int $now = null)
    {
    }

    /** Whether the licensing feature's tables are there. */
    public static function installed(Database $database): bool
    {
        return $database->schema()->hasTable(self::T_LICENSES);
    }

    /**
     * The permission rows left once each organisation role's allow rows are narrowed to its
     * organisation's licence.
     *
     * An allow row is kept, narrowed or dropped by the ceiling of the application it applies
     * to: its own `app_id`, the requested application for a row with none, and every
     * application the licence covers when neither is known. A wildcard row (`*` for the object
     * type or the action) narrower than the ceiling becomes one row for each pair the ceiling
     * allows, so `invoice:*` under a set of `invoice:view` resolves to `invoice:view`.
     *
     * @param list<array<string, mixed>> $rows             Rows from authserver.permissions
     * @param array<int, int>            $roleOrganizations The organisation of each organisation role
     * @return list<array<string, mixed>>
     */
    public function narrow(array $rows, array $roleOrganizations, int $userId, ?int $appId): array
    {
        $out = [];
        foreach ($rows as $row) {
            $roleId = (int) ($row['subject_id'] ?? 0);
            if (($row['subject_type'] ?? '') !== 'role' || !isset($roleOrganizations[$roleId])
                || strtolower((string) ($row['grant_type'] ?? 'allow')) === 'deny') {
                $out[] = $row;
                continue;
            }

            $organizationId = $roleOrganizations[$roleId];
            $rowApp         = isset($row['app_id']) && $row['app_id'] !== '' ? (int) $row['app_id'] : null;
            $apps           = $rowApp !== null ? [$rowApp] : ($appId !== null ? [$appId] : $this->applicationsOf($organizationId));

            $kept = [];
            foreach ($apps as $app) {
                $ceiling = $this->ceilingFor($organizationId, $app, $userId);
                if ($ceiling === null) {
                    $kept = [$this->key($row) => $row];
                    break;
                }
                foreach ($ceiling as $item) {
                    $type   = self::narrower((string) $row['object_type'], $item['object_type']);
                    $action = self::narrower((string) $row['action'], $item['action']);
                    if ($type !== null && $action !== null) {
                        $narrowed = ['object_type' => $type, 'action' => $action] + $row;
                        $kept[$this->key($narrowed)] = $narrowed;
                    }
                }
            }
            array_push($out, ...array_values($kept));
        }

        return $out;
    }

    /**
     * The ceiling for a person in an organisation's application: null for none (the licence
     * names no permission set), a list of `(object_type, action)` pairs otherwise — empty when
     * no licence covers the application, it has run out in `hard` mode, or the person needs a
     * seat and has none.
     *
     * @return list<array{object_type: string, action: string}>|null
     */
    public function ceilingFor(int $organizationId, int $appId, int $userId): ?array
    {
        $key = $organizationId . ':' . $appId . ':' . $userId;
        if (array_key_exists($key, $this->ceilings)) {
            return $this->ceilings[$key];
        }

        $items    = [];
        $covered  = false;
        $needSeat = false;
        foreach ($this->licensesOf($organizationId) as $license) {
            [$counting, $readOnly] = $this->standing($license, $organizationId);
            if ($counting === null) {
                continue;
            }
            $entry = $this->entry((int) $counting['license_id'], $appId);
            if ($entry === null) {
                continue;
            }
            $covered = true;
            $needSeat = $needSeat || $entry['max_users'] !== null;
            if ($entry['permission_set_id'] === null) {
                if ($readOnly) {
                    // A read-only licence needs a set to say what reading is: without one, nothing.
                    continue;
                }
                $items = null;
                break;
            }
            array_push($items, ...$this->items((int) $entry['permission_set_id'], $readOnly));
        }

        if (!$covered || ($needSeat && !$this->holdsSeat($organizationId, $appId, $userId))) {
            $items = [];
        }

        return $this->ceilings[$key] = $items;
    }

    /** Whether a person holds one of an application's seats in an organisation. */
    public function holdsSeat(int $organizationId, int $appId, int $userId): bool
    {
        return $this->database->queryBuilder()->table(self::T_SEATS)
            ->where('organization_id', $organizationId)->where('app_id', $appId)->where('userid', $userId)
            ->exists();
    }

    /**
     * The applications an organisation's counting licences cover.
     *
     * @return list<int>
     */
    public function applicationsOf(int $organizationId): array
    {
        $apps = [];
        foreach ($this->licensesOf($organizationId) as $license) {
            [$counting] = $this->standing($license, $organizationId);
            if ($counting === null) {
                continue;
            }
            $result = $this->database->queryBuilder()->table(self::T_APPS)
                ->select(['app_id'])->where('license_id', (int) $counting['license_id'])->get();
            while ($result && $result->fetch()) {
                $apps[(int) $result->fields['app_id']] = true;
            }
        }

        return array_keys($apps);
    }

    /**
     * Which licence counts for this one now, and whether read-only: itself while it runs and
     * through its grace days (or its grace licence during them), itself read-only after that in
     * `read_only` mode, none in `hard` mode or before it starts.
     *
     * @param array<string, mixed> $license
     * @return array{0: array<string, mixed>|null, 1: bool}
     */
    private function standing(array $license, int $organizationId): array
    {
        $now    = $this->now ?? time();
        $starts = self::time($license['starts_at'] ?? null);
        $ends   = self::time($license['ends_at'] ?? null);
        if ($starts !== null && $starts > $now) {
            return [null, false];
        }
        if ($ends === null || $now < $ends) {
            return [$license, false];
        }

        if ($now < $ends + 86400 * max(0, (int) ($license['grace_days'] ?? 0))) {
            $graceId = (int) ($license['grace_license_id'] ?? 0);
            if ($graceId < 1) {
                return [$license, false];
            }
            foreach ($this->licensesOf($organizationId, true) as $candidate) {
                if ((int) $candidate['license_id'] === $graceId) {
                    return [$candidate, false];
                }
            }

            return [null, false];
        }

        return ($license['expiry_mode'] ?? 'hard') === 'read_only' ? [$license, true] : [null, false];
    }

    /**
     * An organisation's active licences. A grace licence is reached through the licence that
     * names it, so the plain list leaves out every licence another one names as its grace.
     *
     * @return list<array<string, mixed>>
     */
    private function licensesOf(int $organizationId, bool $withGrace = false): array
    {
        if (!isset($this->licenses[$organizationId])) {
            $rows   = [];
            $result = $this->database->queryBuilder()->table(self::T_LICENSES)
                ->where('organization_id', $organizationId)->where('is_active', true)->get();
            while ($result && $result->fetch()) {
                $rows[] = $result->fields;
            }
            $this->licenses[$organizationId] = $rows;
        }
        if ($withGrace) {
            return $this->licenses[$organizationId];
        }

        $graces = array_filter(array_map(static fn (array $l): int => (int) ($l['grace_license_id'] ?? 0), $this->licenses[$organizationId]));

        return array_values(array_filter($this->licenses[$organizationId], static fn (array $l): bool => !in_array((int) $l['license_id'], $graces, true)));
    }

    /** @return array{permission_set_id: int|null, max_users: int|null}|null A licence's entry for an application */
    private function entry(int $licenseId, int $appId): ?array
    {
        $row = $this->database->queryBuilder()->table(self::T_APPS)
            ->where('license_id', $licenseId)->where('app_id', $appId)->first();
        if (!$row || $row->numRows < 1) {
            return null;
        }

        return [
            'permission_set_id' => ($row->fields['permission_set_id'] ?? null) !== null ? (int) $row->fields['permission_set_id'] : null,
            'max_users'         => ($row->fields['max_users'] ?? null) !== null ? (int) $row->fields['max_users'] : null,
        ];
    }

    /** @return list<array{object_type: string, action: string}> A set's pairs, only the read ones if asked */
    private function items(int $setId, bool $readOnly): array
    {
        $query = $this->database->queryBuilder()->table(self::T_ITEMS)->where('permission_set_id', $setId);
        if ($readOnly) {
            $query->where('is_read', true);
        }
        $items  = [];
        $result = $query->get();
        while ($result && $result->fetch()) {
            $items[] = ['object_type' => (string) $result->fields['object_type'], 'action' => (string) $result->fields['action']];
        }

        return $items;
    }

    /** The narrower of a grant's value and a ceiling's, `*` matching anything; null if they differ. */
    private static function narrower(string $grant, string $ceiling): ?string
    {
        if ($grant === '*') {
            return $ceiling;
        }

        return $ceiling === '*' || $ceiling === $grant ? $grant : null;
    }

    /** @param array<string, mixed> $row */
    private function key(array $row): string
    {
        return ($row['permissionid'] ?? '') . '|' . $row['object_type'] . '|' . $row['action'];
    }

    private static function time(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $ts = strtotime((string) $value);

        return $ts === false ? null : $ts;
    }
}
