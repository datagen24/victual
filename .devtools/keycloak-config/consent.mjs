// The base and keycloak.v2 login-oauth-grant.ftl templates use double-quoted attributes.
const decode = (value) => value.replace(/&#x3D;/gi, "=").replace(/&#39;/g, "'").replace(/&quot;/g, '"').replace(/&amp;/g, "&");

/** Prepare the selected consent button and its own form's hidden field. Never echo either URL or code. */
export function consentForm(html, base, accept = true) {
  const forms = [...html.matchAll(/<form\b([^>]*)>([\s\S]*?)<\/form>/gi)]
    .filter(([, , content]) => /<(?:button|input)\b[^>]*\sname="accept"/i.test(content));
  if (!forms.length) return null;
  const [, attrs, content] = forms[0];
  const target = /\saction="([^"]+)"/i.exec(attrs)?.[1];
  let action;
  try { action = target && new URL(decode(target), base); }
  catch { throw new Error("Invalid Keycloak consent form"); }
  if (forms.length !== 1 || !action || action.origin !== new URL(base).origin || action.username || action.password) {
    throw new Error("Invalid Keycloak consent form");
  }

  // Keycloak 26.8.4 calls the field session_code. The 26.8.1 spike uses code.
  const fields = [...content.matchAll(/<input\b[^>]*\sname="(session_code|code)"[^>]*>/g)];
  const [input, name] = fields[0] ?? [];
  const value = /\svalue="([^"]+)"/.exec(input)?.[1];
  if (fields.length !== 1 || !/\stype="hidden"/.test(input) || !value?.trim()) {
    throw new Error("Invalid Keycloak consent field");
  }
  const body = new URLSearchParams({ [name]: decode(value) });
  if (accept) body.set("accept", "Yes");
  else body.set("cancel", "No");
  return { action: action.href, body };
}
