// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

// Validate the real document without putting keys or tokens in diagnostics.
export function hasEnvironment(html, authenticated) {
  const matches = [...html.matchAll(/<script type="application\/json" id="sp-environment">([\s\S]*?)<\/script>/g)];
  if (matches.length !== 1) return false;
  try {
    const data = JSON.parse(matches[0][1]);
    return data.loggedin === authenticated
      && (authenticated ? typeof data.csrf === 'string' && data.csrf.length > 0 : data.csrf === null)
      && typeof data.pki_key === 'string' && data.pki_key.length > 0
      && typeof data.locale === 'string' && data.locale.length > 0
      && typeof data.lang?.[0] === 'string' && Array.isArray(data.plugins);
  } catch {
    return false;
  }
}
