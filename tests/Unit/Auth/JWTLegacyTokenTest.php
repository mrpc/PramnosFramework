<?php

declare(strict_types=1);

namespace Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pramnos\Auth\JWT;

/**
 * Tokens signed before the move from web-token/jwt-framework 3.x to
 * web-token/jwt-library 4.x must still verify.
 *
 * Every sign-in token, API key and OAuth access token an installation has
 * already handed out was signed by 3.x. If 4.x read any of them differently,
 * the upgrade would sign every user out and break every stored API key.
 * The fixture holds tokens produced by `JWT::encode()` on 3.4.13, with the
 * test-only keys that signed them.
 */
#[CoversClass(JWT::class)]
class JWTLegacyTokenTest extends TestCase
{
    /** @var array<string, mixed> The fixture file, decoded */
    private static array $fixture = [];

    /**
     * Loads the fixture once for the class.
     */
    public static function setUpBeforeClass(): void
    {
        self::$fixture = json_decode(
            (string) file_get_contents(__DIR__ . '/../../fixtures/jwt/web-token-3x-tokens.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    /**
     * Each algorithm with the fixture key that verifies it.
     *
     * @return array<string, array{string, string}>
     */
    public static function legacyTokens(): array
    {
        return [
            'HS256' => ['HS256', 'secret'],
            'RS256' => ['RS256', 'rsaPub'],
            'ES256' => ['ES256', 'ecPub'],
            'PS256' => ['PS256', 'rsaPub'],
        ];
    }

    /**
     * A token signed by 3.x decodes with 4.x to the payload it was signed with.
     *
     * Covers one algorithm per family the framework offers: HMAC, RSA PKCS#1,
     * ECDSA and RSA-PSS.
     */
    #[DataProvider('legacyTokens')]
    public function testTokenSignedByWebToken3VerifiesAfterUpgrade(string $alg, string $keyName): void
    {
        // Arrange
        $token = self::$fixture[$alg];
        $key   = self::$fixture[$keyName];

        // Act
        $decoded = JWT::decode($token, $key, [$alg]);

        // Assert
        $this->assertSame(self::$fixture['payload'], (array) $decoded);
    }

    /**
     * HS256 and RS256 are deterministic, so 4.x must produce the very same bytes
     * 3.x did for the same payload and key.
     *
     * Equal bytes prove more than "it verifies": header field order, JSON
     * encoding and the `kid` header are unchanged, so anything that compares
     * or caches whole tokens keeps working.
     */
    public function testDeterministicAlgorithmsProduceTheSameTokenAsWebToken3(): void
    {
        // Arrange
        $payload = self::$fixture['payload'];

        // Act
        $hs256 = JWT::encode($payload, self::$fixture['secret'], 'HS256');
        $rs256 = JWT::encode($payload, self::$fixture['rsaPriv'], 'RS256', 'k1');

        // Assert
        $this->assertSame(self::$fixture['HS256'], $hs256);
        $this->assertSame(self::$fixture['RS256'], $rs256);
    }

    /**
     * A 3.x token whose signature has been altered is refused by 4.x.
     *
     * Guards against a verification that passes the tests above only because it
     * accepts anything.
     */
    public function testTamperedLegacyTokenIsRefused(): void
    {
        // Arrange: flip the last character of the RS256 signature
        $token  = self::$fixture['RS256'];
        $last   = substr($token, -1);
        $broken = substr($token, 0, -1) . ($last === 'A' ? 'B' : 'A');

        // Assert
        $this->expectException(\Exception::class);

        // Act
        JWT::decode($broken, self::$fixture['rsaPub'], ['RS256']);
    }
}
