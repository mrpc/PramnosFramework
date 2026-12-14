<?php

declare(strict_types=1);

namespace Pramnos\Auth\Controllers;

use Pramnos\Application\Controller;
use Pramnos\Auth\CapabilitiesSyncService;
use Pramnos\Http\Response;

/**
 * Capabilities-push endpoint (CI/CD push model).
 *
 * A resource server declares what it exposes by POSTing (or PUTting) a JSON
 * capabilities manifest to `/api/<version>/capabilities/sync[/{client_id}]`,
 * authenticating with its own Client Credentials. The manifest is applied by
 * CapabilitiesSyncService (upsert + soft-delete + MD5 short-circuit).
 *
 * Security: the caller may only push its OWN manifest — the authenticated
 * client must match a {client_id} in the path, when one is given. Credentials are accepted as
 * HTTP Basic (client_id:client_secret) or in the request body.
 *
 * The heavy collaborators (credential source, request body, sync service) are
 * reached through protected methods so the flow is unit-testable without a live
 * HTTP request, mirroring the Oauth controller's testable seams.
 */
class Capabilities extends Controller
{
    use ClientCredentialsAuthTrait;

    public function __construct(?\Pramnos\Application\Application $application = null)
    {
        $this->addaction(['sync']);
        parent::__construct($application);
    }

    /**
     * POST|PUT /api/<version>/capabilities/sync[/{client_id}]
     *
     * @param string|null $clientId client_id from the path (validated against
     *                              the authenticated client when present).
     */
    public function sync(mixed $clientId = null): mixed
    {
        /**
         * Reached two ways, and the declaration has to suit both.
         *
         * An API routing table passes the client id straight in from a route
         * parameter. The classic dispatcher passes the request's arguments
         * **array** to every action, so a `?string` declaration served the first
         * caller and made the second a `TypeError` — `/Capabilities/sync` could
         * not be called at all.
         *
         * Only the classic dispatcher's array means "read the id from the URL":
         * there `_option` is the segment after the action. An API route without
         * the parameter passes nothing, and its `_option` is the action's own
         * name — `/1.0/capabilities/sync` would read `sync` as the client id and
         * refuse every caller.
         */
        if (is_array($clientId)) {
            $fromUrl = \Pramnos\Http\Request::staticGetOption();
            $clientId = is_string($fromUrl) && $fromUrl !== '' ? $fromUrl : null;
        } elseif (!is_string($clientId) || $clientId === '') {
            $clientId = null;
        }

        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($method !== 'PUT' && $method !== 'POST') {
            return Response::json(['error' => 'method_not_allowed'], 405);
        }

        // Authenticate the calling client via its credentials.
        $creds = $this->extractClientCredentials();
        if ($creds === null) {
            return Response::json(
                ['error' => 'invalid_client', 'error_description' => 'Client credentials required'],
                401
            );
        }

        $appId = $this->authenticateClient($creds['client_id'], $creds['client_secret']);
        if ($appId === null) {
            return Response::json(
                ['error' => 'invalid_client', 'error_description' => 'Invalid client credentials'],
                401
            );
        }

        // A client may only push its own manifest.
        if ($clientId !== null && $clientId !== '' && $clientId !== $creds['client_id']) {
            return Response::json(
                ['error' => 'forbidden', 'error_description' => 'Cannot push capabilities for another client'],
                403
            );
        }

        // Parse the manifest body.
        $manifest = $this->readManifest();
        if ($manifest === null) {
            return Response::json(
                ['error' => 'invalid_request', 'error_description' => 'Malformed or missing JSON manifest'],
                400
            );
        }

        // Apply it.
        $result = $this->syncService()->sync($appId, $manifest);

        return Response::json($result, 200);
    }

    // ── Testable seams ─────────────────────────────────────────────────────
    // extractClientCredentials() and authenticateClient() come from
    // ClientCredentialsAuthTrait.

    /**
     * Read and decode the JSON manifest from the request body.
     * Returns an array, or null when the body is absent or not valid JSON.
     */
    protected function readManifest(): ?array
    {
        $raw = $this->rawRequestBody();
        if ($raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    /** The raw request body (seam so tests can supply a body without php://input). */
    protected function rawRequestBody(): string
    {
        return \Pramnos\Http\Request::rawBody();
    }

    /** The sync service (seam so tests can inject a double). */
    protected function syncService(): CapabilitiesSyncService
    {
        return new CapabilitiesSyncService(\Pramnos\Framework\Factory::getDatabase());
    }
}
