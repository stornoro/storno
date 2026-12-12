<?php

declare(strict_types=1);

namespace App\Service\Declaration;

/**
 * What an upload to the ANAF declarations portal (WAS6DUS) came back with, as the agent reports
 * it: the index ANAF assigned, a server-side failure worth trying again later, or a refusal that
 * a retry cannot fix.
 */
final class AnafFilingOutcome
{
    public const UPLOADED = 'uploaded';
    public const TRANSIENT = 'transient';
    public const PERMANENT = 'permanent';
    /** A 200 answer with neither an index nor a reason: kept as before, the status check settles it. */
    public const UNKNOWN = 'unknown';

    /**
     * ANAF's own wording for an outage ("Eroare tehnica bd01", "serviciul este indisponibil",
     * "incercati mai tarziu"), gateway and timeout pages, and the network errors curl reports.
     */
    private const TECHNICAL = '/eroare\s+tehnic|\bbd0\d\b|indisponibil|unavailable|bad\s+gateway|gateway\s+time|time-?\s?out|timed\s+out|mai\s+t[aâ]rziu|internal\s+server|eroare\s+(?:de|la)\s+(?:sistem|server)|connection\s+(?:reset|refused|closed)|could\s+not\s+resolve|empty\s+reply|ssl_error|econnreset|etimedout|socket\s+hang\s+up/iu';

    /** The agent could not file at all for a reason a later run will not change. */
    private const AGENT_PERMANENT = '/pin\s+verification\s+failed|failed\s+to\s+set\s+pin|pin\s+incorect|wrong\s+pin|certificate\s+not\s+found|host\s+not\s+allowed/iu';

    private function __construct(
        public readonly string $kind,
        public readonly ?string $index = null,
        public readonly ?string $reason = null,
    ) {
    }

    public static function classify(?int $statusCode, ?string $body, ?string $agentError = null): self
    {
        $body ??= '';

        if ($agentError !== null && $agentError !== '') {
            return preg_match(self::AGENT_PERMANENT, $agentError)
                ? new self(self::PERMANENT, reason: 'Agent: ' . mb_substr($agentError, 0, 400))
                : new self(self::TRANSIENT, reason: 'Agent: ' . mb_substr($agentError, 0, 400));
        }

        if ($statusCode === null || $statusCode === 0) {
            return new self(self::TRANSIENT, reason: 'ANAF nu a raspuns.');
        }
        if ($statusCode >= 500 || in_array($statusCode, [408, 429], true)) {
            return new self(self::TRANSIENT, reason: sprintf('ANAF a raspuns cu HTTP %d.', $statusCode));
        }

        if (preg_match('/Indexul\s+este\s*(?:<[^>]+>\s*)*(\d+)/iu', $body, $m)) {
            return new self(self::UPLOADED, index: $m[1]);
        }

        if (stripos($body, 'my.policy') !== false || stripos($body, 'Prezentare certificat') !== false) {
            return new self(self::PERMANENT, reason: 'ANAF nu a acceptat certificatul (pagina de autentificare). Verifica inrolarea certificatului pentru acest CUI.');
        }

        if (preg_match('/Motivul:\s*(?:<[^>]+>\s*)*([^<]+)/iu', $body, $m)) {
            $reason = 'ANAF: ' . trim(html_entity_decode($m[1]));

            return preg_match(self::TECHNICAL, $reason) ? new self(self::TRANSIENT, reason: $reason) : new self(self::PERMANENT, reason: $reason);
        }

        if ($statusCode >= 400) {
            return new self(self::PERMANENT, reason: sprintf('ANAF returned HTTP %d: %s', $statusCode, mb_substr(strip_tags($body), 0, 400)));
        }

        // A maintenance page served with 200.
        if (preg_match(self::TECHNICAL, strip_tags($body))) {
            return new self(self::TRANSIENT, reason: 'ANAF: ' . mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags($body)) ?? ''), 0, 300));
        }

        return new self(self::UNKNOWN);
    }
}
