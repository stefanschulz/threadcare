<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use ThreadCare\Activity\ActivityLog;
use Closure;
use ThreadCare\Auth\Base64Url;
use ThreadCare\Auth\CoseKey;
use ThreadCare\Auth\PasskeyException;
use ThreadCare\Auth\Passkeys;
use ThreadCare\Auth\PasskeyStore;
use ThreadCare\Auth\PasskeyStoreException;
use ThreadCare\Protocol\SecretFile;

/**
 * The login with a passkey (docs/PHASE5.md 3.2), in two requests of a visitor without a session. The device has checked the person, so a
 * good answer is a login with both factors. Nothing here waits or locks anybody out: an answer cannot be guessed, and a wait that a stranger
 * can start would shut the door for the owner.
 */
final class PasskeyLogin
{
    /** @var Closure(): int */
    private readonly Closure $clock;
    private readonly PasskeyStore $store;

    /** @param Closure(): int|null $clock for tests: the time in seconds */
    public function __construct(private readonly string $data, private readonly Request $request, ?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
        $this->store = new PasskeyStore($data . '/passkeys.json', $this->clock);
    }

    /** Whether the login page offers it: there are passkeys, and the page is the one they are used at. */
    public function available(): bool
    {
        return $this->host() !== null;
    }

    /**
     * @return array{Response, string} the answer for the script, and the value of the cookie (empty: none)
     */
    public function options(): array
    {
        $host = $this->host();
        if ($host === null) {
            return [self::json(['error' => 'Passkeys cannot be used here.'], 409), ''];
        }
        $challenge = Passkeys::newChallenge();

        return [
            self::json(['options' => $host->relyingParty()->assertionOptions($challenge)]),
            $this->challenges()->issue(Base64Url::encode($challenge)),
        ];
    }

    /** Whether the answer of the device in the form logs in. */
    public function accepted(): bool
    {
        $host = $this->host();
        $challenges = $this->challenges();
        $challenge = $challenges->read($this->request->cookie(LoginChallenge::COOKIE));
        if ($host === null || $challenge === null) {
            return false;
        }
        $answer = [];
        foreach (['id', 'clientDataJSON', 'authenticatorData', 'signature', 'userHandle'] as $field) {
            $answer[$field] = (string) $this->request->post($field);
        }
        try {
            $after = $host->relyingParty()->verifyAssertion(Base64Url::decode($challenge), $answer, $this->store->credentials(), $this->store->userHandle());
            if (!$challenges->spend($challenge)) {
                return false;
            }
            $this->store->recordLogin($after);
        } catch (PasskeyException|PasskeyStoreException $e) {
            // the reason names the check that failed and holds no data of the answer; a flood of them does not fill the log
            $throttle = new Throttle($this->data . '/attempts-passkey', $this->data . '/auth.log', null, new ActivityLog($this->data . '/activity.log'));
            if ($throttle->begin() === 0) {
                $throttle->failed($this->request->remoteAddress, 'passkey refused (' . $e->getMessage() . ')');
            }

            return false;
        }

        return true;
    }

    private function host(): ?PasskeyHost
    {
        try {
            $host = PasskeyHost::fromRequest($this->request);

            // only at the address the passkeys are used at: the port of the request is what the client says
            return CoseKey::supported() !== [] && $this->store->origin() === $host->origin && $this->store->count() > 0 ? $host : null;
        } catch (PasskeyException|PasskeyStoreException) {
            return null;
        }
    }

    private function challenges(): LoginChallenge
    {
        return new LoginChallenge((new SecretFile($this->data . '/passkey-key.php'))->readOrCreate(), $this->data . '/passkey-spent.json', $this->clock);
    }

    /** @param array<string, mixed> $data */
    private static function json(array $data, int $status = 200): Response
    {
        return new Response($status, ['Content-Type: application/json; charset=utf-8'], json_encode($data, JSON_THROW_ON_ERROR));
    }
}
