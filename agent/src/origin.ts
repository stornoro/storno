/**
 * Whether a browser Origin may talk to the agent.
 *
 * Both sides are compared as parsed origins, never as string prefixes: a prefix test lets
 * "https://app.storno.ro.example.net" pass for "https://app.storno.ro". An allowlist entry written
 * without a port keeps matching its host on any port, which the prefix test used to allow and
 * self-hosted setups may rely on.
 */
export function isOriginAllowed(origin: string, allowedOrigins: string[]): boolean {
  const requested = parseOrigin(origin);
  if (!requested) return false;

  return allowedOrigins.some((entry) => {
    const allowed = parseOrigin(entry);
    if (!allowed) return false;
    if (allowed.origin === requested.origin) return true;

    return allowed.port === '' && allowed.protocol === requested.protocol && allowed.hostname === requested.hostname;
  });
}

function parseOrigin(value: string): URL | null {
  try {
    const url = new URL(value);
    return url.protocol === 'https:' || url.protocol === 'http:' ? url : null;
  } catch {
    return null;
  }
}
