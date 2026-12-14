<?php

declare(strict_types=1);

namespace Pramnos\Auth\OAuth2;

/**
 * Which scopes a person may grant: a role per scope, checked when they consent and whenever a
 * token is issued for them, a refresh included.
 *
 * ```php
 * // app/app.php
 * 'roles' => ['staff' => 50],
 * 'oauth' => ['scopes' => [
 *     'mcp:*'        => ['min_role' => 'staff'],      // a glob
 *     'mcp:db_write' => ['min_role' => 'admin'],      // an exact name wins over a glob
 *     'reports:read' => ['min_usertype' => 20],
 *     'beta'         => ['min_role' => 'staff', 'refused' => 'This is still in testing, and not open to your account.'],
 * ]],
 * ```
 *
 * A client's Allowed Scopes say what a *client* may ask for; this says what a *person* may hand
 * it. Without it, any signed-in account could approve any scope a client requested, so a site's
 * customer could hand an assistant `mcp:db_read`. A scope with no rule is open to anybody signed
 * in, as before.
 *
 * For a rule a role cannot say, extend this class, override {@see allows()} and name it:
 * `'oauth' => ['scope_policy' => \App\ScopePolicy::class]`. A rule that cannot be read (a role
 * nobody defined, an account that cannot be loaded) refuses: a typo must not open a scope.
 */
class ScopePolicy
{
    /** Why the last {@see refused()} refused everything for the licence: `not_licensed`, `seats_exhausted`, or null */
    protected ?string $licence = null;

    /**
     * The policy app.php names in `oauth.scope_policy`, or this one.
     */
    public static function current(): self
    {
        $class = self::config()['scope_policy'] ?? null;

        return is_string($class) && is_a($class, self::class, true) ? new $class() : new self();
    }

    /**
     * Whether a scope the account may not grant is dropped from the request rather than refusing
     * it: `'oauth' => ['scope_refusal' => 'drop']`.
     *
     * An assistant asks for every scope a resource lists, and one it may not have — `mcp:people`
     * behind Root — refused the whole request, so an administrator below Root could not connect
     * at all. RFC 6749 §3.3 lets a server issue fewer scopes than were asked for; dropped, the
     * request goes on with the rest, and the consent page shows only those. Refusing stays the
     * default: a client that cannot work without a scope is better told so than handed less.
     */
    public function drops(): bool
    {
        return (self::config()['scope_refusal'] ?? 'refuse') === 'drop';
    }

    /**
     * The scopes of `$scopes` this account may not grant, in their order; [] when it may grant
     * them all.
     *
     * @param list<string> $scopes
     * @return list<string>
     */
    public function refused(int $userId, array $scopes, ?string $clientId = null): array
    {
        $scopes = array_values(array_unique(array_filter($scopes, static fn ($scope): bool => is_string($scope) && $scope !== '')));
        // With the licensing feature, somebody without a licence (or a seat) for the client's
        // application may grant it nothing at all: every scope is refused, whatever its rule.
        $this->licence = $clientId !== null && $scopes !== [] ? $this->licenceRefusal($userId, $clientId) : null;
        if ($this->licence !== null) {
            return $scopes;
        }
        $rules  = $this->rules();
        if ($scopes === [] || ($rules === [] && static::class === self::class)) {
            return [];
        }
        $user = $this->user($userId);

        $refused = [];
        foreach ($scopes as $scope) {
            try {
                $rule    = $this->ruleFor($scope, $rules);
                $allowed = $user === null ? $rule === null : $this->allows($user, $scope, $clientId, $rule);
            } catch (\Throwable $e) {
                \Pramnos\Logs\Logger::log('OAuth scope policy refused "' . $scope . '": ' . $e->getMessage(), 'oauth');
                $allowed = false;
            }
            if (!$allowed) {
                $refused[] = $scope;
            }
        }

        return $refused;
    }

    /**
     * What a person is told for scopes refused them, where every one's rule says it in its own
     * words (`'refused' => 'In testing, and not open to your account yet.'`, through `t()`); null
     * where any says nothing, for the general sentence.
     *
     * @param list<string> $refused
     */
    public function refusalText(array $refused): ?string
    {
        if ($this->licence !== null) {
            $text = $this->licence === 'seats_exhausted'
                ? 'Your organisation has used all of its seats for this application. Ask its administrator for one.'
                : 'Your organisation has no licence for this application.';

            return function_exists('t') ? (string) t($text) : $text;
        }
        $rules = $this->rules();
        $texts = [];
        foreach ($refused as $scope) {
            try {
                $text = trim((string) (($this->ruleFor($scope, $rules) ?? [])['refused'] ?? ''));
            } catch (\Throwable) {
                $text = '';
            }
            if ($text === '') {
                return null;
            }
            $texts[] = function_exists('t') ? (string) t($text) : $text;
        }

        return $texts === [] ? null : implode(' ', array_values(array_unique($texts)));
    }

    /**
     * Whether `$user` may grant `$scope` to the client, given the rule app.php has for it (null:
     * none). Override for a rule a role cannot say; call the parent for the configured one.
     *
     * @param array<string, mixed>|null $rule
     */
    protected function allows(object $user, string $scope, ?string $clientId, ?array $rule): bool
    {
        if ($rule === null) {
            return true;
        }
        if (isset($rule['min_role']) && !\Pramnos\User\Roles::atLeast($user, (string) $rule['min_role'])) {
            return false;
        }
        if (isset($rule['min_usertype']) && (int) ($user->usertype ?? 0) < (int) $rule['min_usertype']) {
            return false;
        }

        return true;
    }

    /**
     * Why the licensing feature keeps this person out of the client's application, or null when
     * it does not (or is not installed). See {@see \Pramnos\Auth\Licensing::admit()}: the first
     * sign-in takes a free seat. Once the feature is known to be there, a failure to read the
     * licences refuses: it must not open access.
     */
    protected function licenceRefusal(int $userId, string $clientId): ?string
    {
        if ($userId <= 1) {
            return null;
        }
        try {
            $db = \Pramnos\Framework\Factory::getDatabase();
            if (!\Pramnos\Auth\Licensing::installed($db)) {
                return null;
            }
        } catch (\Throwable) {
            // No database to ask is no licensing to apply; sign-in fails on its own without one.
            return null;
        }
        try {
            $app = $db->queryBuilder()->table('#PREFIX#applications')->select(['appid'])->where('apikey', $clientId)->first();
            if (!$app || $app->numRows < 1) {
                return null;
            }

            return (new \Pramnos\Auth\Licensing($db))->admit($userId, (int) $app->fields['appid']);
        } catch (\Throwable $e) {
            \Pramnos\Logs\Logger::log('OAuth licence check refused user ' . $userId . ': ' . $e->getMessage(), 'oauth');

            return 'not_licensed';
        }
    }

    /**
     * The account, or null when there is none to judge — which refuses every scope with a rule.
     */
    protected function user(int $userId): ?object
    {
        if ($userId <= 1) {
            return null;
        }
        $user = new \Pramnos\User\User($userId);

        return (int) ($user->userid ?? 0) === $userId ? $user : null;
    }

    /**
     * The rules from app.php, by scope or glob.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function rules(): array
    {
        $rules = self::config()['scopes'] ?? [];

        return is_array($rules) ? array_filter($rules, 'is_array') : [];
    }

    /**
     * The rule for a scope: its exact entry, else the first glob that matches it, else null.
     *
     * @param array<string, array<string, mixed>> $rules
     * @return array<string, mixed>|null
     */
    private function ruleFor(string $scope, array $rules): ?array
    {
        if (isset($rules[$scope])) {
            return $rules[$scope];
        }
        foreach ($rules as $pattern => $rule) {
            if (str_contains((string) $pattern, '*') && fnmatch((string) $pattern, $scope)) {
                return $rule;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private static function config(): array
    {
        $app    = \Pramnos\Application\Application::currentInstance();
        $config = is_object($app) ? ($app->applicationInfo['oauth'] ?? []) : [];

        return is_array($config) ? $config : [];
    }
}
