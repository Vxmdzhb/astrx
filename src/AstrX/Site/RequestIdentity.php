<?php
declare(strict_types=1);

namespace AstrX\Site;

use AstrX\Http\Request;
use AstrX\Injector\Injector;
use AstrX\Result\DiagnosticsCollector;

/**
 * Establishes who is calling, once the session is running.
 *
 *   - A bearer request is authenticated by its token: an API key, or an OAuth
 *     access token an app was granted the "api" scope with (User → Apps).
 *     A valid one for an open, undeleted account logs that account into
 *     this request's (stateless) session.
 *   - A cookie session of a logged-in user is re-validated against the
 *     database on every request: a closed, deleted or banned account is
 *     logged out, a changed role applies immediately, and a bumped session
 *     epoch evicts the session.
 */
final class RequestIdentity
{
    public function __construct(
        private readonly Injector             $injector,
        private readonly DiagnosticsCollector $collector,
    ) {}

    /**
     * @return bool false when the account store could not be consulted; the
     *              caller must refuse the request (503) — the session is kept,
     *              so the request can be retried.
     */
    public function establish(Request $request, bool $bearerPresent): bool
    {
        // ── Bearer / API-key authentication ───────────────────────────────────
        // Must run AFTER session_start so the identity survives, and after
        // regeneration so a stateless API call doesn't rotate a guest session.
        // loginFromApiKey() omits _regen_force, so it triggers no further regen.
        $bearer = $request->bearerToken();
        if ($bearer !== null && $bearer !== '') {
            $apiKeyResult = $this->injector->createClass(\AstrX\Api\ApiKeyService::class)
                ->drainTo($this->collector);
            if ($apiKeyResult->isOk()) {
                /** @var \AstrX\Api\ApiKeyService $apiKeySvc */
                $apiKeySvc = $apiKeyResult->unwrap();
                $authedUserId = $apiKeySvc->validate($bearer) ?? $this->oauthApiUser($bearer);
                if ($authedUserId !== null) {
                    $request->setApiKeyUser($authedUserId);
                    $userRepoResult = $this->injector->createClass(\AstrX\User\UserRepository::class)
                        ->drainTo($this->collector);
                    $userSessResult = $this->injector->createClass(\AstrX\User\UserSession::class)
                        ->drainTo($this->collector);
                    if ($userRepoResult->isOk() && $userSessResult->isOk()) {
                        /** @var \AstrX\User\UserRepository $userRepo */
                        $userRepo = $userRepoResult->unwrap();
                        /** @var \AstrX\User\UserSession $userSess */
                        $userSess = $userSessResult->unwrap();
                        $userRow = $userRepo->findById($authedUserId);
                        $userRow->drainTo($this->collector);
                        if ($userRow->isOk()) {
                            $row = $userRow->unwrap();
                            // A closed account (keep_visible keeps deleted=0 for
                            // content visibility) must not authenticate via its API
                            // key either — password login already blocks non-'none'
                            // deletion_mode; mirror that on the bearer path so a
                            // key can't outlive the account being closed.
                            $delMode = (is_array($row) && is_scalar($row['deletion_mode'] ?? null))
                                ? (string) $row['deletion_mode'] : '';
                            $accountOpen = ($delMode === '' || $delMode === 'none');
                            if (is_array($row) && !empty($row['id']) && empty($row['deleted']) && $accountOpen
                                && !$this->isBanned($authedUserId)) {
                                /** @var array{id:string,username:string,display_name:string,type:int,verified:int|bool,avatar:int|bool,mailbox?:string,theme?:string|null} $row */
                                $userSess->loginFromApiKey($row);
                            }
                        }
                    }
                }
            }
        }

        // ── Re-check cookie sessions against the database ──────────────────────
        // The role is cached in the session at login. Reload the account on every
        // request so that demoting, banning or deleting someone takes effect at once
        // instead of when their session expires: drop the session if the account is
        // closed or gone, otherwise refresh the cached group. (Bearer requests were
        // checked above.) If the database fails, refuse this request but keep the
        // session, so it can be retried.
        if (!$bearerPresent) {
            $revSessRes = $this->injector->createClass(\AstrX\User\UserSession::class)->drainTo($this->collector);
            $revRepoRes = $this->injector->createClass(\AstrX\User\UserRepository::class)->drainTo($this->collector);
            if (!$revSessRes->isOk() || !$revRepoRes->isOk()) {
                return false;
            }

            /** @var \AstrX\User\UserSession $revSess */
            $revSess = $revSessRes->unwrap();
            /** @var \AstrX\User\UserRepository $revRepo */
            $revRepo = $revRepoRes->unwrap();
            if ($revSess->isLoggedIn() && $revSess->userId() !== '') {
                $rowRes = $revRepo->findById($revSess->userId());
                $rowRes->drainTo($this->collector);
                if (!$rowRes->isOk()) {
                    return false;
                }

                $row = $rowRes->unwrap();
                if (!is_array($row)) {
                    $revSess->logout();   // row vanished → session no longer valid
                } else {
                    $delMode     = is_scalar($row['deletion_mode'] ?? null) ? (string) $row['deletion_mode'] : '';
                    $accountOpen = ($delMode === '' || $delMode === 'none');
                    if (!empty($row['deleted']) || !$accountOpen || $this->isBanned($revSess->userId())) {
                        $revSess->logout();
                    } else {
                        if (is_scalar($row['type'] ?? null) && (int) $row['type'] !== $revSess->userType()->value) {
                            $revSess->refreshType((int) $row['type']);
                        }
                        // Forced logout. The first check after login adopts the account's session
                        // epoch; when an admin bumps it ("log out everywhere"), the session no longer
                        // matches and is dropped on its next request. A bump that lands between
                        // login and that first check is absorbed, which is a narrow window: deleting
                        // or banning the account evicts it regardless.
                        $dbEpoch   = is_scalar($row['session_epoch'] ?? null) ? (int) $row['session_epoch'] : 0;
                        $sessEpoch = $revSess->sessionEpoch();
                        if ($sessEpoch === null) {
                            $revSess->setSessionEpoch($dbEpoch);
                        } elseif ($sessEpoch !== $dbEpoch) {
                            $revSess->logout();
                        }
                    }
                }
            }
        }

        return true;
    }

    /**
     * The member an OAuth access token acts for, when the app was granted the
     * site's API ("api"): such a token works as an API key would. Any other
     * token — a sign-in, mail, the chat — gives no session here; the chat's
     * API checks its own scope.
     */
    private function oauthApiUser(string $bearer): ?string
    {
        if (str_starts_with($bearer, \AstrX\Api\ApiKeyService::KEY_PREFIX)) {
            return null;
        }
        $svc = $this->injector->createClass(\AstrX\OAuth\OAuthService::class)->drainTo($this->collector);
        if (!$svc->isOk()) {
            return null;
        }
        /** @var \AstrX\OAuth\OAuthService $oauth */
        $oauth = $svc->unwrap();
        return $oauth->bearer($bearer, \AstrX\OAuth\OAuthScopes::API);
    }

    /**
     * Whether the account is banned (Admin > Banlist); the refusal goes to the
     * diagnostics, so the page that logs the account out says why. A failed
     * lookup bans nobody.
     */
    private function isBanned(string $hexUserId): bool
    {
        $bans = $this->injector->createClass(\AstrX\User\Ban\SiteBans::class)->drainTo($this->collector);
        if (!$bans->isOk()) {
            return false;
        }
        /** @var \AstrX\User\Ban\SiteBans $siteBans */
        $siteBans = $bans->unwrap();
        return $siteBans->report($siteBans->forUser($hexUserId), $this->collector);
    }
}
