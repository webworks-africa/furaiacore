<?php

declare(strict_types=1);

namespace Domain\Governance\Contracts;

use Domain\Governance\DTO\AppConfigValue;
use Domain\Governance\Exceptions\MoneyWritesGateUnavailableException;

/**
 * Read-only client for a single configuration value in an AWS AppConfig
 * configuration profile, via the AppConfig Data API.
 *
 * This interface exists so that AppConfigFlagSource can be tested
 * without contacting AWS, and so that the domain layer never imports
 * anything from the AWS SDK. The only class in this repository that
 * may reference the SDK is the implementation bound to this interface
 * in the service provider, which lives under Infrastructure\.
 *
 * Error contract: any failure to obtain a value from the upstream
 * source — transport error, authentication or authorization failure,
 * malformed response, expired configuration session that could not be
 * re-established, decode failure — must be surfaced as
 * MoneyWritesGateUnavailableException. Implementations must not throw
 * other exception types. Callers rely on this to fail closed.
 *
 * Empty-configuration contract: the AppConfig Data API returns a
 * successful response with an empty Configuration payload when the
 * previously fetched configuration has not changed since the token
 * was issued. That is not an error and must not be reported as one.
 * The implementation must distinguish "no new payload" from "failure"
 * and surface it to the caller as an AppConfigValue with
 * `changed = false`. It must still record the current configuration
 * session token and the next-poll interval, so the caller can keep
 * the session alive on the next call.
 *
 * Session-token contract: the token is opaque to this interface. The
 * caller passes back the value it received from the previous call, or
 * null to start a new session. Implementations must treat an expired
 * or invalid token by starting a new session once and retrying, not
 * by failing. A failure to re-establish a session is a failure and
 * must be surfaced as MoneyWritesGateUnavailableException.
 *
 * The interface is stateful about the session token because the
 * AppConfig Data API is stateful about it. The token is held by the
 * implementation, not passed through AppConfigValue, so that
 * AppConfigFlagSource never has to understand an opaque string.
 */
interface AppConfigClient
{
    /**
     * Fetch the current value of $key from the configuration profile
     * identified by ($application, $environment, $profile).
     *
     * @param  string|null  $sessionToken  The token returned by the
     *                                     previous call, or null to start a new configuration session.
     *
     * @throws MoneyWritesGateUnavailableException On any failure to
     *                                             obtain a response from the upstream source, including failure
     *                                             to start a new session after a token was rejected.
     */
    public function fetch(
        string $application,
        string $environment,
        string $profile,
        string $key,
        ?string $sessionToken,
    ): AppConfigValue;

    /**
     * Return the session token that the caller should pass to the next
     * fetch() call, or null if no session is established yet.
     */
    public function sessionToken(): ?string;

    /**
     * Return the next-poll interval in seconds that the AppConfig Data
     * API advised on the most recent response, or the implementation's
     * configured default when no response has been received.
     *
     * The adapter does not sleep on this value; it is informational
     * for the caller. Background polling belongs to C3.1/C4.
     */
    public function nextPollSeconds(): int;
}
