<?php

namespace Elcreator\aFina\Connections\OAuth;

use Elcreator\aFina\Connections\ConnectionException;

/**
 * Why no access token (or no grant) could be had. The reason is one of the constants; `oauthError` is the provider's
 * OAuth error code when it sent one (`invalid_grant`, `connection_revoked`, ...). Messages are fixed texts: never a
 * token, a code, a secret or the provider's own description.
 *
 * - `refused`: the provider refused the grant or the client; the connection was moved to `needs_reauth`.
 * - `unreachable`, `invalid_response`, `rejected`: the provider could not be asked, answered something unusable or
 *   refused the request for another reason; nothing changed, try again later.
 * - `not_connected`, `inactive`, `configuration`, `not_oauth`, `in_transaction`: nothing was sent.
 */
final class OAuthException extends ConnectionException
{
    public const NOT_CONNECTED = 'not_connected';
    public const INACTIVE = 'inactive';
    public const REFUSED = 'refused';
    public const UNREACHABLE = 'unreachable';
    public const INVALID_RESPONSE = 'invalid_response';
    public const REJECTED = 'rejected';
    public const CONFIGURATION = 'configuration';
    public const NOT_OAUTH = 'not_oauth';
    public const IN_TRANSACTION = 'in_transaction';

    /** OAuth error codes and descriptions that mean "connect again". */
    public const REFUSALS = ['invalid_grant', 'invalid_client', 'unauthorized_client', 'connection_revoked'];

    private const MESSAGES = [
        self::NOT_CONNECTED => 'The connection is not connected with OAuth yet: connect it in the manager.',
        self::INACTIVE => 'The connection is not in use (paused, disabled or not connected): no access token is handed out.',
        self::REFUSED => 'The provider refused the authorization: connect the connection again in the manager.',
        self::UNREACHABLE => 'The provider\'s token endpoint could not be reached or is unavailable; try again later.',
        self::INVALID_RESPONSE => 'The provider answered the token request with nothing usable.',
        self::REJECTED => 'The provider rejected the token request.',
        self::CONFIGURATION => 'The connection has no OAuth client (client id and secret) to authorize with.',
        self::NOT_OAUTH => 'The connection is not authorized with OAuth.',
        self::IN_TRANSACTION => 'A refresh token that rotates is never used inside an open database transaction: get the access token before it.',
    ];

    public function __construct(public readonly string $reason, public readonly ?string $oauthError = null, public readonly ?int $httpStatus = null)
    {
        parent::__construct(self::MESSAGES[$reason] ?? 'OAuth failed.');
    }

    /** A provider error code fit to keep: a short lowercase word, else null. */
    public static function code(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[a-z][a-z0-9_.\-]{0,39}$/D', $value) === 1 ? $value : null;
    }
}
